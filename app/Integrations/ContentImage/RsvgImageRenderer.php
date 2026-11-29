<?php

declare(strict_types=1);

namespace App\Integrations\ContentImage;

use App\Domain\Content\Contracts\ImageRenderer;
use App\Domain\Content\Images\Svg;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * librsvg's `rsvg-convert` (ADR-0022 §3): small, no browser, fits the 2 GB VPS. Fontconfig is pointed at the brand's
 * own font folder only, so the Mac, CI, and the server draw the same glyphs and no system font can stand in.
 */
final class RsvgImageRenderer implements ImageRenderer
{
    public function render(string $svg, string $fontDirectory): string
    {
        $work = storage_path('app/private/content-render/'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($work);
        try {
            $cache = storage_path('framework/cache/fontconfig');
            File::ensureDirectoryExists($cache);
            File::put("{$work}/fonts.conf", '<?xml version="1.0"?><!DOCTYPE fontconfig SYSTEM "fonts.dtd"><fontconfig><dir>'.Svg::escape($fontDirectory)
                .'</dir><cachedir>'.Svg::escape($cache).'</cachedir></fontconfig>');
            File::put("{$work}/post.svg", $svg);

            $result = Process::timeout(60)
                ->env(['FONTCONFIG_FILE' => "{$work}/fonts.conf"])
                ->run([(string) config('content.images.rsvg_convert'), '--width', (string) Svg::WIDTH, '--height', (string) Svg::HEIGHT, '--format', 'png',
                    '--output', "{$work}/post.png", "{$work}/post.svg"]);
            if (! $result->successful() || ! is_file("{$work}/post.png")) {
                throw new RuntimeException('rsvg-convert failed: '.mb_substr(trim($result->errorOutput()), 0, 300));
            }

            return (string) file_get_contents("{$work}/post.png");
        } finally {
            File::deleteDirectory($work);
        }
    }
}
