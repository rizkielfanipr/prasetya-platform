<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Enums\ContentFactCategory;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentFact;

/**
 * `get_approved_product_facts` (ADR-0019 §4): the facts content may state on a business day, by the same scope the
 * rule check uses. A campaign-bound fact names its campaign: it may only be stated in that campaign's posts.
 */
final class ReadProductFacts
{
    public const int LIMIT = 100;

    /** @return array{on: string, facts: list<array<string, mixed>>, truncated: bool} */
    public function __invoke(ContentBrand $brand, string $on, ?ContentFactCategory $category): array
    {
        $facts = ContentFact::query()
            ->with('campaign')
            ->where('content_brand_id', $brand->id)
            ->usableOn($on)
            ->when($category !== null, static fn ($q) => $q->where('category', $category))
            ->orderBy('category')->orderBy('id')
            ->limit(self::LIMIT + 1)
            ->get();

        return [
            'on' => $on,
            'facts' => $facts->take(self::LIMIT)->map(static fn (ContentFact $fact): array => [
                'category' => $fact->category->value,
                'statement' => $fact->statement,
                'source' => $fact->source,
                'campaign' => $fact->campaign?->name,
                'valid_until' => $fact->valid_until?->toDateString(),
            ])->values()->all(),
            'truncated' => $facts->count() > self::LIMIT,
        ];
    }
}
