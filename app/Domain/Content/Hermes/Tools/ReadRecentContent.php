<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Content\Enums\ContentStatus;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use App\Domain\Content\Hermes\Support\HermesDraftPolicy;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentItem;
use Illuminate\Support\Str;

/**
 * `get_recent_content` (ADR-0019 §4): the brand's posts planned in the last `days` and everything planned after, newest
 * first, at most 50. A caption is an excerpt, never the whole text, and no person is named.
 */
final class ReadRecentContent
{
    /** @return array{items: list<array<string, mixed>>} */
    public function __invoke(ContentBrand $brand, int $days, bool $includeArchived): array
    {
        $items = ContentItem::query()
            ->with(['theme', 'campaign', 'publication', 'activeRevision'])
            ->where('content_brand_id', $brand->id)
            ->where('planned_at', '>=', now()->subDays($days))
            ->when(! $includeArchived, static fn ($q) => $q->where('status', '!=', ContentStatus::Archived))
            ->orderByDesc('planned_at')
            ->limit(50)
            ->get();
        // The same rules as HermesDraftPolicy, in two queries for the whole list instead of two per item.
        $fromHermes = array_flip(ContentWeeklyPlanEntry::query()->whereIn('content_item_id', $items->pluck('id'))->where('decision', ContentWeeklyPlanEntry::ACCEPTED)->pluck('content_item_id')->all());
        $takenOver = array_flip(AuditLog::query()->where('entity_type', 'content_item')->whereIn('entity_id', $items->pluck('public_id'))->whereIn('action', HermesDraftPolicy::PERSON_WRITES)->distinct()->pluck('entity_id')->all());

        return ['items' => $items->map(static fn (ContentItem $item): array => [
            'id' => $item->public_id,
            'title' => $item->title,
            'topic' => $item->topic,
            'theme' => $item->theme?->name,
            'campaign' => $item->campaign?->name,
            'status' => $item->status->value,
            'planned_at' => $item->planned_at->toIso8601ZuluString(),
            'published_at' => $item->publication?->published_at->toIso8601ZuluString(),
            'caption_excerpt' => $item->activeRevision?->caption === null ? null : Str::limit($item->activeRevision->caption, 300),
            'from_hermes' => isset($fromHermes[$item->id]),
            'writable_by_hermes' => isset($fromHermes[$item->id]) && $item->status === ContentStatus::Draft && ! isset($takenOver[$item->public_id]),
        ])->values()->all()];
    }
}
