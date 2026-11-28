<?php

declare(strict_types=1);

namespace App\Domain\Content\Hermes\Tools;

use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Support\PerformanceSummary;

/** `get_content_performance` (ADR-0019 §4): the Insight page's summary for one brand, unchanged. It names no person. */
final class ReadContentPerformance
{
    public function __construct(private readonly PerformanceSummary $summary) {}

    /** @return array<string, mixed> */
    public function __invoke(ContentBrand $brand, int $days): array
    {
        return $this->summary->forBrand($brand->id, $days);
    }
}
