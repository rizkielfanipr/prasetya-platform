<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Domain\Content\Hermes\Models\ContentWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use App\Domain\Content\Models\ContentResearchRun;
use App\Domain\Content\Models\ContentResearchSource;
use App\Domain\Content\Support\IdeaPlan;
use App\Support\BusinessTime;

/**
 * Hermes weekly plan proposals for the Kalender (ADR-0019 §5); resources/js/types/content.ts mirrors it. Every string
 * from Hermes is untrusted and must be rendered as plain text.
 */
final class ContentProposalPresenter
{
    /** @return array<string, mixed> Needs `brand` and `entries` loaded. */
    public static function summary(ContentWeeklyPlan $plan): array
    {
        return [
            'id' => $plan->public_id,
            'brand' => $plan->brand->name,
            'weekStart' => $plan->week_start->toDateString(),
            'weekEnd' => $plan->week_start->copy()->addDays(6)->toDateString(),
            'objective' => $plan->objective,
            'pending' => $plan->entries->where('decision', ContentWeeklyPlanEntry::PENDING)->count(),
            'total' => $plan->entries->count(),
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(ContentWeeklyPlan $plan): array
    {
        $plan->load(['brand', 'entries.theme', 'entries.campaign', 'entries.item']);
        $sources = ContentResearchSource::query()->whereIn('id', $plan->entries->pluck('source_ids')->flatten()->filter()->unique()->all())->get()->keyBy('id');
        $research = ContentResearchRun::query()->whereIn('id', $plan->research_run_ids ?? [])->orderBy('id')->get();

        return [
            ...self::summary($plan),
            'strategy' => $plan->strategy,
            'status' => $plan->status,
            'research' => $research->map(static fn (ContentResearchRun $run): array => ['id' => $run->public_id, 'query' => $run->query, 'summary' => $run->summary])->values()->all(),
            'entries' => $plan->entries->map(static fn (ContentWeeklyPlanEntry $entry): array => [
                'id' => $entry->public_id,
                'plannedAt' => $entry->planned_at->toIso8601ZuluString(),
                'day' => $entry->planned_at->setTimezone(BusinessTime::zone())->toDateString(),
                'title' => IdeaPlan::title($entry->idea),
                'idea' => $entry->idea,
                'theme' => $entry->theme?->name,
                'campaign' => $entry->campaign?->name,
                'topic' => $entry->topic,
                'rationale' => $entry->rationale,
                'warnings' => $entry->warnings ?? [],
                'decision' => $entry->decision,
                'item' => $entry->item === null ? null : ['id' => $entry->item->public_id, 'title' => $entry->item->title],
                'sources' => collect($entry->source_ids ?? [])->map(static fn (int $id): ?ContentResearchSource => $sources->get($id))->filter()
                    ->map(static fn (ContentResearchSource $source): array => ['id' => $source->public_id, 'title' => $source->title, 'url' => $source->url, 'domain' => $source->domain])
                    ->values()->all(),
            ])->values()->all(),
        ];
    }
}
