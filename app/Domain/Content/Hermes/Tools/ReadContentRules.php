<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentBrandProfile;

/**
 * `get_content_rules` (ADR-0019): the current rule version a draft is checked against. A brand without rules yet
 * returns `version: null` and empty rules.
 */
final class ReadContentRules
{
    /** @return array<string, mixed> */
    public function __invoke(ContentBrand $brand): array
    {
        $profile = $brand->currentProfile;
        $rules = $profile?->only([...ContentBrandProfile::LISTS, ...ContentBrandProfile::NUMBERS])
            ?? array_fill_keys(ContentBrandProfile::LISTS, []) + array_fill_keys(ContentBrandProfile::NUMBERS, null);

        return ['brand_code' => $brand->code, 'version' => $profile?->version, ...$rules];
    }
}
