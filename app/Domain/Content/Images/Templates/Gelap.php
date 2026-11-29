<?php

declare(strict_types=1);

namespace App\Domain\Content\Images\Templates;

use App\Domain\Content\Images\BackgroundUse;
use App\Domain\Content\Images\BrandKit;
use App\Domain\Content\Images\Svg;
use App\Domain\Content\Images\TemplateText;

/** Problem and solution, statements: full-bleed picture under a navy shade, white headline, one orange italic line. */
final class Gelap extends BrandTemplate
{
    public function code(): string
    {
        return 'gelap';
    }

    public function label(): string
    {
        return 'Gelap';
    }

    public function description(): string
    {
        return 'Pernyataan kuat. Gambar penuh dengan lapisan navy dan judul putih.';
    }

    public function background(): BackgroundUse
    {
        return BackgroundUse::Required;
    }

    public function slots(): array
    {
        return [
            'eyebrow' => ['label' => 'Label atas', 'kind' => 'text', 'max' => 24, 'required' => true],
            'headline' => ['label' => 'Judul', 'kind' => 'text', 'max' => 48, 'required' => true],
            'emphasis' => ['label' => 'Penegasan (miring, oranye)', 'kind' => 'text', 'max' => 30, 'required' => false],
            'subline' => ['label' => 'Subjudul', 'kind' => 'text', 'max' => 90, 'required' => false],
        ];
    }

    public function compose(BrandKit $kit, TemplateText $text, ?string $background): string
    {
        $m = Svg::MARGIN;
        $navy = $kit->color('foreground');
        $headline = $this->fitter->wrap($text->headline, $kit->fontFile('heading'), 76, self::CONTENT_WIDTH, 2, 'Judul');
        $emphasis = $text->emphasis === null ? [] : $this->fitter->wrap($text->emphasis, $kit->fontFile('emphasis'), 76, self::CONTENT_WIDTH, 1, 'Penegasan');
        $subline = $text->subline === null ? [] : $this->fitter->wrap($text->subline, $kit->fontFile('body'), 32, self::CONTENT_WIDTH, 2, 'Subjudul');
        $emphasisY = 852 + count($headline) * 88;
        $sublineY = 852 + (count($headline) + count($emphasis) - 1) * 88 + 84;

        return Svg::document(
            '<rect width="'.Svg::WIDTH.'" height="'.Svg::HEIGHT.'" fill="'.$navy.'"/>'
            .($background === null ? '' : Svg::image($background, 0, 0, Svg::WIDTH, Svg::HEIGHT, 0, 'full'))
            .'<defs><linearGradient id="shade" x1="0" y1="0" x2="0" y2="1">'
            .'<stop offset="0" stop-color="'.$navy.'" stop-opacity="0.35"/><stop offset="0.45" stop-color="'.$navy.'" stop-opacity="0.55"/>'
            .'<stop offset="1" stop-color="'.$navy.'" stop-opacity="0.94"/></linearGradient></defs>'
            .'<rect width="'.Svg::WIDTH.'" height="'.Svg::HEIGHT.'" fill="url(#shade)"/>'
            .$this->eyebrow($kit, (string) $text->eyebrow, 760, $kit->color('primary'))
            .Svg::lines($headline, $m, 852, 76, 88, $kit->fontAttributes('heading'), '#FFFFFF')
            .Svg::lines($emphasis, $m, $emphasisY, 76, 88, $kit->fontAttributes('emphasis'), $kit->color('primary'))
            .Svg::lines($subline, $m, $sublineY, 32, 44, $kit->fontAttributes('body'), '#E2E8F0')
            .$this->footer($kit, 'dark', '#CBD5E1')
        );
    }
}
