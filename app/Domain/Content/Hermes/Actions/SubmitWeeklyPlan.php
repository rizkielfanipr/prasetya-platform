<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Auth\Models\User;
use App\Domain\Content\Enums\ContentStatus;
use App\Domain\Content\Hermes\Models\ContentAgentRun;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentCampaign;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentResearchRun;
use App\Domain\Content\Models\ContentResearchSource;
use App\Domain\Content\Models\ContentTheme;
use App\Domain\Content\Research\UrlPolicy;
use App\Support\Api\ApiErrorCode;
use App\Support\Api\ApiException;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `submit_weekly_plan_draft` (ADR-0019 §5): a proposal for one business-time week, never content. Entries are checked as
 * a person's would be: a theme must be active, a campaign must run on the entry's day, and sources must already be the
 * brand's. A repeated topic is a warning, as in the rule check. One open proposal per brand and week, so a half-reviewed
 * plan is never replaced.
 */
final class SubmitWeeklyPlan
{
    public function __construct(private readonly RecordAudit $audit, private readonly UrlPolicy $policy) {}

    /**
     * @param  list<string>  $researchRunIds  public ids
     * @param  list<array{planned_at: string, idea: string, theme?: string|null, campaign?: string|null, topic?: string|null, rationale?: string|null, source_urls?: list<string>|null}>  $entries
     */
    public function __invoke(ContentAgentRun $agentRun, ContentBrand $brand, User $actor, CarbonImmutable $weekStart, string $objective, string $strategy, array $researchRunIds, array $entries): ContentWeeklyPlan
    {
        $zone = BusinessTime::zone();
        $start = $weekStart->setTimezone($zone)->startOfDay();
        $end = $start->addDays(6)->endOfDay();
        $errors = [];

        $research = ContentResearchRun::query()->where('content_brand_id', $brand->id)->whereIn('public_id', $researchRunIds)->pluck('id')->all();
        if (count($research) !== count(array_unique($researchRunIds))) {
            $errors['research_run_ids'] = 'Ada research run yang tidak dikenal untuk brand ini.';
        }
        $themes = ContentTheme::query()->where('content_brand_id', $brand->id)->where('is_active', true)->get()->keyBy(static fn (ContentTheme $t): string => mb_strtolower($t->name));
        $campaigns = ContentCampaign::query()->where('content_brand_id', $brand->id)->where('is_active', true)->get()->keyBy(static fn (ContentCampaign $c): string => mb_strtolower($c->name));
        $repeatDays = $brand->currentProfile?->topic_repeat_days;

        $rows = [];
        foreach ($entries as $i => $entry) {
            $at = CarbonImmutable::parse($entry['planned_at'])->setTimezone($zone);
            if ($at->lt($start) || $at->gt($end)) {
                $errors["entries.{$i}.planned_at"] = "Jadwal harus di minggu {$start->toDateString()} sampai {$end->toDateString()}.";
            }
            $theme = null;
            if (($entry['theme'] ?? null) !== null) {
                $theme = $themes->get(mb_strtolower(trim($entry['theme'])));
                if ($theme === null) {
                    $errors["entries.{$i}.theme"] = "Tema \"{$entry['theme']}\" tidak aktif atau tidak ada untuk brand ini.";
                }
            }
            $campaign = null;
            if (($entry['campaign'] ?? null) !== null) {
                $campaign = $campaigns->get(mb_strtolower(trim($entry['campaign'])));
                if ($campaign === null || ! $campaign->covers($at)) {
                    $errors["entries.{$i}.campaign"] = "Campaign \"{$entry['campaign']}\" tidak berjalan pada tanggal ini.";
                }
            }
            $hashes = array_map(fn (string $url): string => $this->policy->identity($this->policy->canonical($url)), $entry['source_urls'] ?? []);
            $sourceIds = $hashes === [] ? [] : ContentResearchSource::query()->where('content_brand_id', $brand->id)->whereIn('url_hash', $hashes)->pluck('id')->all();
            if (count($sourceIds) !== count(array_unique($hashes))) {
                $errors["entries.{$i}.source_urls"] = 'Sumber harus dikirim dulu lewat submit_research.';
            }
            $topic = isset($entry['topic']) && trim($entry['topic']) !== '' ? trim($entry['topic']) : null;

            $rows[] = [
                'position' => $i + 1,
                'planned_at' => $at->utc(),
                'idea' => trim(str_replace("\r\n", "\n", $entry['idea'])),
                'content_theme_id' => $theme?->id,
                'content_campaign_id' => $campaign?->id,
                'topic' => $topic,
                'rationale' => isset($entry['rationale']) ? trim($entry['rationale']) : null,
                'source_ids' => $sourceIds === [] ? null : $sourceIds,
                'warnings' => $this->topicWarnings($brand, $topic, $at, $repeatDays) ?: null,
                'decision' => ContentWeeklyPlanEntry::PENDING,
            ];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($agentRun, $brand, $actor, $start, $objective, $strategy, $research, $rows): ContentWeeklyPlan {
            ContentBrand::query()->whereKey($brand->id)->lockForUpdate()->first(); // Serialises proposals per brand.
            $open = ContentWeeklyPlan::query()->where('content_brand_id', $brand->id)->whereDate('week_start', $start->toDateString())->where('status', ContentWeeklyPlan::PROPOSED)->exists();
            if ($open) {
                throw new ApiException(ApiErrorCode::PlanAlreadyProposed, 'Minggu ini sudah punya usulan Hermes yang belum selesai ditinjau.', 409);
            }

            $plan = ContentWeeklyPlan::query()->create([
                'content_brand_id' => $brand->id,
                'content_agent_run_id' => $agentRun->id,
                'week_start' => $start->toDateString(),
                'objective' => trim($objective),
                'strategy' => trim(str_replace("\r\n", "\n", $strategy)),
                'research_run_ids' => $research === [] ? null : $research,
                'status' => ContentWeeklyPlan::PROPOSED,
                'created_by_user_id' => $actor->id,
            ]);
            $plan->entries()->createMany($rows);

            ($this->audit)('hermes_plan.submitted', 'content_weekly_plan', $plan->public_id, $actor, null, [
                'brand' => $brand->code,
                'agent_run' => $agentRun->public_id,
                'week_start' => $start->toDateString(),
                'entries' => count($rows),
            ]);

            return $plan;
        });
    }

    /**
     * The rule check's topic spacing, as a warning: the same topic within the brand's repeat window.
     *
     * @return list<string>
     */
    private function topicWarnings(ContentBrand $brand, ?string $topic, CarbonImmutable $at, ?int $repeatDays): array
    {
        if ($topic === null || $repeatDays === null) {
            return [];
        }
        $nearby = ContentItem::query()
            ->where('content_brand_id', $brand->id)
            ->where('status', '!=', ContentStatus::Archived)
            ->whereRaw('lower(topic) = ?', [mb_strtolower($topic)])
            ->whereBetween('planned_at', [$at->subDays($repeatDays)->utc(), $at->addDays($repeatDays)->utc()])
            ->orderBy('planned_at')
            ->first();

        return $nearby === null ? [] : ["Topik \"{$topic}\" juga dipakai \"{$nearby->title}\" ({$nearby->planned_at->setTimezone(BusinessTime::zone())->format('d/m/Y')}); brand meminta jarak minimal {$repeatDays} hari."];
    }
}
