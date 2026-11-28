<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Hermes\Support\HermesDraftPolicy;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Models\ContentRevision;
use App\Domain\Content\Support\ContentRuleValidator;
use App\Domain\Content\Support\RuleFinding;
use App\Support\Api\ApiErrorCode;
use App\Support\Api\ApiException;

/**
 * `get_item_draft` (ADR-0019 §4, phase 3b): one item that came from an accepted Hermes entry, with its active revision,
 * the version to send back, the brand-rule findings, and whether Hermes may write on it now.
 */
final class ReadItemDraft
{
    public function __construct(private readonly HermesDraftPolicy $policy, private readonly ContentRuleValidator $rules) {}

    /** @return array<string, mixed> */
    public function __invoke(ContentBrand $brand, string $itemId): array
    {
        $item = ContentItem::query()->with(['activeRevision.asset', 'theme', 'campaign'])->where('content_brand_id', $brand->id)->where('public_id', $itemId)->firstOrFail();
        if (! $this->policy->fromHermes($item)) {
            throw new ApiException(ApiErrorCode::ItemNotFromHermes, HermesDraftPolicy::MESSAGES[HermesDraftPolicy::NOT_FROM_HERMES], 409);
        }
        $revision = $item->activeRevision;
        $refusal = $this->policy->refusal($item);

        return [
            'id' => $item->public_id,
            'title' => $item->title,
            'status' => $item->status->value,
            'planned_at' => $item->planned_at->toIso8601ZuluString(),
            'theme' => $item->theme?->name,
            'campaign' => $item->campaign?->name,
            'topic' => $item->topic,
            'revision' => $revision === null ? null : [
                'number' => $revision->number,
                'version' => HermesDraftPolicy::version($revision),
                'written_by_hermes' => $revision->writtenByHermes(),
                'has_image' => $revision->asset !== null,
                ...$revision->only(ContentRevision::FIELDS),
            ],
            'findings' => $revision === null ? [] : array_map(static fn (RuleFinding $finding): array => $finding->toArray(), $this->rules->check($item, $revision)),
            'writable' => $refusal === null,
            'refusal' => $refusal,
        ];
    }
}
