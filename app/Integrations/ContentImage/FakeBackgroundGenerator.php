<?php

declare(strict_types=1);

namespace App\Integrations\ContentImage;

use App\Domain\Content\Contracts\BackgroundGenerator;
use App\Domain\Content\Images\GeneratedBackground;

/** A flat brand-coloured JPEG at no cost, for local work and tests. Never calls a network. */
final class FakeBackgroundGenerator implements BackgroundGenerator
{
    public function provider(): string
    {
        return 'fake';
    }

    public function model(): string
    {
        return 'fake-background';
    }

    public function unavailableReason(): ?string
    {
        return null;
    }

    public function generate(string $prompt, string $idempotencyKey): GeneratedBackground
    {
        $image = imagecreatetruecolor(1024, 1536);
        // A different shade per key, so two candidates are told apart in tests and on screen.
        $shade = hexdec(substr(hash('sha256', $idempotencyKey), 0, 2));
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 120 + intdiv($shade, 4), 60));
        ob_start();
        imagejpeg($image, null, 80);

        return new GeneratedBackground((string) ob_get_clean(), 'fake-'.substr(hash('sha256', $idempotencyKey), 0, 12), 1.0);
    }
}
