<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Enums\ContentStatus;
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
        ])->values()->all()];
    }
}
