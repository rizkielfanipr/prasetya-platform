<?php

declare(strict_types=1);

namespace App\Domain\Content\Contracts;

/** Turns a template's SVG into a 1080×1350 PNG with the brand's own fonts and nothing else. */
interface ImageRenderer
{
    /** @return string PNG bytes */
    public function render(string $svg, string $fontDirectory): string;
}
