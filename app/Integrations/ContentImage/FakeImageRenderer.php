<?php

declare(strict_types=1);

namespace App\Integrations\ContentImage;

use App\Domain\Content\Contracts\ImageRenderer;
use App\Domain\Content\Images\Svg;

/** CONTENT_IMAGE_RENDERER=fake: a plain 1080×1350 PNG whose colour depends on the SVG, for tests and Macs without librsvg. */
final class FakeImageRenderer implements ImageRenderer
{
    public function render(string $svg, string $fontDirectory): string
    {
        $image = imagecreatetruecolor(Svg::WIDTH, Svg::HEIGHT);
        $hash = hash('sha256', $svg);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, (int) hexdec(substr($hash, 0, 2)), (int) hexdec(substr($hash, 2, 2)), (int) hexdec(substr($hash, 4, 2))));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
