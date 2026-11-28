<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentTheme;

/**
 * `get_brand_profile` (ADR-0019): who the brand is and how it speaks. Only what the operator already sees on Brand
 * Knowledge. The brand is resolved (active, by code) by AgentRunGuard.
 */
final class ReadBrandProfile
{
    /** @return array<string, mixed> */
    public function __invoke(ContentBrand $brand): array
    {
        $brand->load(['currentProfile', 'currentKnowledge', 'themes' => static fn ($q) => $q->where('is_active', true)]);
        $profile = $brand->currentProfile;

        return [
            'brand' => ['code' => $brand->code, 'name' => $brand->name],
            'profile_version' => $profile?->version,
            'audience' => $profile?->audience,
            'voice' => $profile?->voice,
            'visual_guidance' => $profile?->visual_guidance,
            'knowledge' => $brand->currentKnowledge === null ? null : [
                'version' => $brand->currentKnowledge->version,
                'text' => $brand->currentKnowledge->source_text,
            ],
            'themes' => $brand->themes->map(static fn (ContentTheme $theme): array => ['name' => $theme->name, 'description' => $theme->description])->values()->all(),
        ];
    }
}
