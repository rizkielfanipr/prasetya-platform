<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentPillar;

/**
 * `get_brand_profile` (ADR-0019): who the brand is and how it speaks, for one active brand. Only what the operator
 * already sees on Brand Knowledge; an unknown or inactive code is a 404.
 */
final class ReadBrandProfile
{
    /** @return array<string, mixed> */
    public function __invoke(string $brandCode): array
    {
        $brand = ContentBrand::query()
            ->with(['currentProfile', 'currentKnowledge', 'pillars' => static fn ($q) => $q->where('is_active', true)])
            ->where('code', $brandCode)
            ->where('is_active', true)
            ->firstOrFail();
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
            // Keyed `themes` already: pillars become themes under ADR-0018, and the Hermes contract stays the same.
            'themes' => $brand->pillars->map(static fn (ContentPillar $pillar): array => ['name' => $pillar->name, 'description' => $pillar->description])->values()->all(),
        ];
    }
}
