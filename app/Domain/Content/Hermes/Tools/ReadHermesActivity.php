<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Enums\RuleSeverity;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use App\Domain\Content\Hermes\Support\HermesDraftPolicy;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentRevision;
use App\Domain\Content\Support\ContentRuleValidator;
use App\Domain\Content\Support\IdeaPlan;
use App\Domain\Content\Support\RuleFinding;
use Carbon\CarbonImmutable;

/**
 * `get_hermes_activity` (ADR-0021 §5): what happened with Hermes' work for one brand in the last `hours`, as facts for a
 * report: proposals submitted, entries a person decided, and drafts Hermes wrote, each with its back-office link.
 * Like every read tool it names no person.
 */
final readonly class ReadHermesActivity
{
    public function __construct(private HermesDraftPolicy $policy, private ContentRuleValidator $rules) {}

    /**
     * Hermes calls in through the private route (hermes-api), so a link built from the request would point there.
     * The owner opens links in the back office, so they always start from APP_URL.
     */
    private static function link(string $name, mixed $parameter): string
    {
        return rtrim((string) config('app.url'), '/').route($name, $parameter, false);
    }

    /** @return array<string, mixed> */
    public function __invoke(ContentBrand $brand, int $hours): array
    {
        $since = CarbonImmutable::now()->subHours($hours);

        $proposals = ContentWeeklyPlan::query()->withCount('entries')
            ->where('content_brand_id', $brand->id)->where('created_at', '>=', $since)->orderBy('created_at')->get()
            ->map(static fn (ContentWeeklyPlan $plan): array => [
                'plan_id' => $plan->public_id,
                'week_start' => $plan->week_start->toDateString(),
                'status' => $plan->status,
                'entries' => $plan->entries_count,
                'submitted_at' => $plan->created_at->toIso8601ZuluString(),
                'url' => self::link('content.proposals.show', $plan),
            ])->values()->all();

        $decisions = ContentWeeklyPlanEntry::query()->with(['plan', 'item'])
            ->whereHas('plan', static fn ($q) => $q->where('content_brand_id', $brand->id))
            ->where('decision', '!=', ContentWeeklyPlanEntry::PENDING)->where('decided_at', '>=', $since)->orderBy('decided_at')->get()
            ->map(static fn (ContentWeeklyPlanEntry $entry): array => [
                'plan_id' => $entry->plan->public_id,
                'entry_id' => $entry->public_id,
                'title' => IdeaPlan::title($entry->idea),
                'planned_at' => $entry->planned_at->toIso8601ZuluString(),
                'decision' => $entry->decision,
                'decided_at' => $entry->decided_at?->toIso8601ZuluString(),
                'item_id' => $entry->item?->public_id,
                'url' => $entry->item === null ? self::link('content.proposals.show', $entry->plan) : self::link('content.items.show', $entry->item),
            ])->values()->all();

        $drafts = ContentRevision::query()->with('item')
            ->whereNotNull('content_agent_run_id')->where('created_at', '>=', $since)
            ->whereHas('item', static fn ($q) => $q->where('content_brand_id', $brand->id))->orderBy('created_at')->get()
            ->map(function (ContentRevision $revision): array {
                $item = $revision->item;
                $findings = $item->active_revision_id === $revision->id ? $this->rules->check($item, $revision) : null;

                return [
                    'item_id' => $item->public_id,
                    'title' => $item->title,
                    'revision' => $revision->number,
                    'written_at' => $revision->created_at->toIso8601ZuluString(),
                    'item_status' => $item->status->value,
                    'is_active_revision' => $item->active_revision_id === $revision->id,
                    // Null when a newer revision replaced it: its findings no longer describe the item.
                    'rule_errors' => $findings === null ? null : count(array_filter($findings, static fn (RuleFinding $f): bool => $f->severity === RuleSeverity::Error)),
                    'rule_warnings' => $findings === null ? null : count(array_filter($findings, static fn (RuleFinding $f): bool => $f->severity !== RuleSeverity::Error)),
                    'taken_over_by_person' => $this->policy->takenOver($item),
                    'url' => self::link('content.items.show', $item),
                ];
            })->values()->all();

        return [
            'brand' => $brand->code,
            'since' => $since->toIso8601ZuluString(),
            'proposals' => $proposals,
            'decisions' => $decisions,
            'drafts' => $drafts,
            'empty' => $proposals === [] && $decisions === [] && $drafts === [],
        ];
    }
}
