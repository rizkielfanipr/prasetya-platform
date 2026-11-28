<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentCampaign;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;

/** `get_active_campaigns` (ADR-0019 §4): campaigns running now or starting within `aheadDays`, in business time. */
final class ReadActiveCampaigns
{
    /** @return array{campaigns: list<array<string, mixed>>} */
    public function __invoke(ContentBrand $brand, int $aheadDays): array
    {
        $today = BusinessTime::today();
        $until = CarbonImmutable::parse($today)->addDays($aheadDays)->toDateString();

        $campaigns = ContentCampaign::query()
            ->where('content_brand_id', $brand->id)
            ->where('is_active', true)
            ->where('ends_on', '>=', $today)
            ->where('starts_on', '<=', $until)
            ->orderBy('starts_on')
            ->limit(50)
            ->get();

        return ['campaigns' => $campaigns->map(static fn (ContentCampaign $campaign): array => [
            'name' => $campaign->name,
            'objective' => $campaign->objective,
            'starts_on' => $campaign->starts_on->toDateString(),
            'ends_on' => $campaign->ends_on->toDateString(),
            'period' => $campaign->period(),
        ])->values()->all()];
    }
}
