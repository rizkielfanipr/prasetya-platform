<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

use App\Domain\Content\Models\ContentImageGeneration;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;

/** The monthly Rupiah cap on AI backgrounds (ADR-0022 §5), counted from what the provider actually billed. */
final class ImageBudget
{
    public function spentThisMonth(): int
    {
        $start = CarbonImmutable::now(BusinessTime::zone())->startOfMonth()->utc();

        return (int) ContentImageGeneration::query()->where('created_at', '>=', $start)->sum('cost_rupiah');
    }

    public function limit(): int
    {
        return (int) config('content.images.monthly_budget_rupiah');
    }

    /** What a request with this many backgrounds is expected to cost before it is made. */
    public function estimate(int $backgrounds): int
    {
        return (int) ceil($backgrounds * (float) config('content.images.coins_per_image') * (int) config('content.images.rupiah_per_coin'));
    }

    public function cost(float $billedCoins): int
    {
        return (int) round($billedCoins * (int) config('content.images.rupiah_per_coin'));
    }

    public function refusal(int $backgrounds): ?string
    {
        if ($backgrounds === 0 || $this->spentThisMonth() + $this->estimate($backgrounds) <= $this->limit()) {
            return null;
        }

        return 'Anggaran gambar AI bulan ini (Rp '.number_format($this->limit(), 0, ',', '.').') sudah habis. Template tanpa gambar AI tetap bisa dipakai.';
    }
}
