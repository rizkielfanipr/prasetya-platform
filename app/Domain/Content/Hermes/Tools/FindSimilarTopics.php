<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Enums\ContentStatus;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentItem;

/**
 * `find_similar_topics` (ADR-0019 §4): posts within `days` before or after now whose topic equals or contains the
 * topic, or whose title contains it, case-insensitively. Deterministic, like the rule check's topic spacing; an
 * embedding can replace the match later without changing the contract.
 */
final class FindSimilarTopics
{
    /** @return array{topic: string, days: int, items: list<array<string, mixed>>} */
    public function __invoke(ContentBrand $brand, string $topic, ?int $days): array
    {
        $days ??= $brand->currentProfile->topic_repeat_days ?? 60;
        $needle = mb_strtolower(trim($topic));
        $like = '%'.addcslashes($needle, '%_\\').'%';

        $items = ContentItem::query()
            ->where('content_brand_id', $brand->id)
            ->where('status', '!=', ContentStatus::Archived)
            ->whereBetween('planned_at', [now()->subDays($days), now()->addDays($days)])
            ->where(static fn ($q) => $q->whereRaw('lower(topic) like ?', [$like])->orWhereRaw('lower(title) like ?', [$like]))
            ->orderByDesc('planned_at')
            ->limit(20)
            ->get();

        return [
            'topic' => trim($topic),
            'days' => $days,
            'items' => $items->map(static fn (ContentItem $item): array => [
                'id' => $item->public_id,
                'title' => $item->title,
                'topic' => $item->topic,
                'planned_at' => $item->planned_at->toIso8601ZuluString(),
                'status' => $item->status->value,
                'match' => str_contains(mb_strtolower((string) $item->topic), $needle) ? 'topic' : 'title',
            ])->values()->all(),
        ];
    }
}
