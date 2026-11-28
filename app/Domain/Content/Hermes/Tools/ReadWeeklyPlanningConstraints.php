<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Enums\ContentStatus;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentCampaign;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentTheme;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;

/**
 * `get_weekly_planning_constraints` (ADR-0019 §4): what a plan for one business-time week (Monday to Sunday) must
 * respect. Facts only: there is no post quota, because the calendar does not force a count.
 */
final class ReadWeeklyPlanningConstraints
{
    /** @return array<string, mixed> */
    public function __invoke(ContentBrand $brand, CarbonImmutable $weekStart): array
    {
        $zone = BusinessTime::zone();
        $start = $weekStart->setTimezone($zone)->startOfDay();
        $end = $start->addDays(6)->endOfDay();
        $repeatDays = $brand->currentProfile?->topic_repeat_days;

        $planned = ContentItem::query()
            ->with('theme')
            ->where('content_brand_id', $brand->id)
            ->where('status', '!=', ContentStatus::Archived)
            ->whereBetween('planned_at', [$start->utc(), $end->utc()])
            ->orderBy('planned_at')
            ->limit(50)
            ->get();

        $campaigns = ContentCampaign::query()
            ->where('content_brand_id', $brand->id)
            ->where('is_active', true)
            ->where('starts_on', '<=', $end->toDateString())
            ->where('ends_on', '>=', $start->toDateString())
            ->orderBy('starts_on')
            ->limit(50)
            ->get();

        $recentTopics = $repeatDays === null ? [] : ContentItem::query()
            ->where('content_brand_id', $brand->id)
            ->where('status', '!=', ContentStatus::Archived)
            ->whereNotNull('topic')
            ->whereBetween('planned_at', [$start->subDays($repeatDays)->utc(), $start->utc()])
            ->orderByDesc('planned_at')
            ->limit(50)
            ->pluck('topic')
            ->unique()
            ->values()
            ->all();

        return [
            'week' => ['start' => $start->toDateString(), 'end' => $end->toDateString()],
            'planned' => $planned->map(static fn (ContentItem $item): array => [
                'day' => $item->planned_at->setTimezone($zone)->toDateString(),
                'title' => $item->title,
                'theme' => $item->theme?->name,
                'status' => $item->status->value,
            ])->values()->all(),
            'campaigns_running' => $campaigns->map(static fn (ContentCampaign $campaign): array => [
                'name' => $campaign->name,
                'starts_on' => $campaign->starts_on->toDateString(),
                'ends_on' => $campaign->ends_on->toDateString(),
            ])->values()->all(),
            'themes' => $brand->themes()->where('is_active', true)->get()->map(static fn (ContentTheme $theme): string => $theme->name)->values()->all(),
            'topic_repeat_days' => $repeatDays,
            'recent_topics' => $recentTopics,
        ];
    }
}
