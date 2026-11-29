<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

use App\Domain\Content\Exceptions\ContentActionRefused;

/**
 * Breaks text into lines that fit a width, measured with the same TTF the renderer uses (GD + FreeType). SVG has no
 * text wrapping, so this is where layout happens; text that cannot fit is refused in words a person can act on.
 */
final class TextFitter
{
    /**
     * @return list<string>
     *
     * @throws ContentActionRefused
     */
    public function wrap(string $text, string $fontFile, int $size, int $maxWidth, int $maxLines, string $label, int $letterSpacing = 0): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $current = '';
        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            if ($this->width($word, $fontFile, $size, $letterSpacing) > $maxWidth) {
                throw ContentActionRefused::because("{$label}: kata \"".mb_substr($word, 0, 30).'" terlalu panjang untuk satu baris.');
            }
            $candidate = $current === '' ? $word : "{$current} {$word}";
            if ($this->width($candidate, $fontFile, $size, $letterSpacing) <= $maxWidth) {
                $current = $candidate;

                continue;
            }
            $lines[] = $current;
            $current = $word;
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        if (count($lines) > $maxLines) {
            throw ContentActionRefused::because("{$label} terlalu panjang: maksimal {$maxLines} baris di template ini. Perpendek teksnya.");
        }

        return $lines;
    }

    /** Width in px of one line at `size` px. GD takes points at 96 dpi, so px × 0.75. */
    public function width(string $text, string $fontFile, int $size, int $letterSpacing = 0): int
    {
        $box = imagettfbbox($size * 0.75, 0, $fontFile, $text);
        if ($box === false) {
            throw new \RuntimeException("Cannot measure text with {$fontFile}.");
        }

        return (int) ceil(max($box[2], $box[4]) - min($box[0], $box[6])) + max(0, mb_strlen($text) - 1) * $letterSpacing;
    }
}
