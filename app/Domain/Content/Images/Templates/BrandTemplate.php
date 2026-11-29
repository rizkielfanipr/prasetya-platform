<?php

declare(strict_types=1);

namespace App\Domain\Content\Images\Templates;

use App\Domain\Content\Images\BrandKit;
use App\Domain\Content\Images\PostTemplate;
use App\Domain\Content\Images\Svg;
use App\Domain\Content\Images\TextFitter;

/** Pieces every WEBWORKS layout shares: the eyebrow, the accent bar, and the logo-and-domain footer. */
abstract class BrandTemplate implements PostTemplate
{
    protected const int CONTENT_WIDTH = Svg::WIDTH - 2 * Svg::MARGIN;

    public function __construct(protected readonly TextFitter $fitter) {}

    protected function eyebrow(BrandKit $kit, string $text, int $y, string $fill): string
    {
        $upper = mb_strtoupper($text);
        $this->fitter->wrap($upper, $kit->fontFile('strong'), 26, self::CONTENT_WIDTH, 1, 'Label atas', 4);

        return '<text x="'.Svg::MARGIN.'" y="'.$y.'" font-size="26" '.$kit->fontAttributes('strong').' letter-spacing="4" fill="'.$fill.'">'.Svg::escape($upper).'</text>';
    }

    protected function accentBar(BrandKit $kit, int $y): string
    {
        return '<rect x="'.Svg::MARGIN.'" y="'.$y.'" width="56" height="8" rx="4" fill="'.$kit->color('primary').'"/>';
    }

    /** The brand's logo bottom-left and its domain bottom-right. On orange the logo sits on a white chip, never recoloured. */
    protected function footer(BrandKit $kit, string $surface, string $domainFill): string
    {
        $bottom = Svg::HEIGHT - Svg::MARGIN;
        $logo = match ($surface) {
            'dark' => $kit->logo(true, Svg::MARGIN, $bottom - 72, 232),
            'primary' => '<rect x="'.Svg::MARGIN.'" y="'.($bottom - 100).'" width="292" height="100" rx="24" fill="#FFFFFF"/>'.$kit->logo(false, Svg::MARGIN + 30, $bottom - 86, 232),
            default => $kit->logo(false, Svg::MARGIN, $bottom - 72, 232),
        };

        return $logo.'<text x="'.(Svg::WIDTH - Svg::MARGIN).'" y="'.($bottom - 22).'" text-anchor="end" font-size="26" '.$kit->fontAttributes('label')
            .' fill="'.$domainFill.'">'.Svg::escape($kit->domain).'</text>';
    }
}
