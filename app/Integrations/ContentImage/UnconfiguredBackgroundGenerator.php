<?php

declare(strict_types=1);

namespace App\Integrations\ContentImage;

use App\Domain\Content\Contracts\BackgroundGenerator;
use App\Domain\Content\Images\BackgroundFailed;
use App\Domain\Content\Images\GeneratedBackground;

/** CONTENT_IMAGE_PROVIDER=none: template-only images still work; AI backgrounds are unavailable. */
final class UnconfiguredBackgroundGenerator implements BackgroundGenerator
{
    public function provider(): string
    {
        return 'none';
    }

    public function model(): ?string
    {
        return null;
    }

    public function unavailableReason(): string
    {
        return 'Gambar AI belum diaktifkan (CONTENT_IMAGE_PROVIDER). Template tanpa gambar AI tetap bisa dipakai.';
    }

    public function generate(string $prompt, string $idempotencyKey): GeneratedBackground
    {
        throw BackgroundFailed::because('unconfigured', $this->unavailableReason());
    }
}
