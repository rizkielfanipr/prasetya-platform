<?php

declare(strict_types=1);

namespace App\Domain\Content\Images\Templates;

use App\Domain\Content\Images\BackgroundUse;
use App\Domain\Content\Images\BrandKit;
use App\Domain\Content\Images\Svg;
use App\Domain\Content\Images\TemplateText;

/** Key message or education: cream page, the picture in a rounded card, headline and subline under it. */
final class Sorotan extends BrandTemplate
{
    public function code(): string
    {
        return 'sorotan';
    }

    public function label(): string
    {
        return 'Sorotan';
    }

    public function description(): string
    {
        return 'Pesan utama atau edukasi. Gambar di kartu, judul di bawahnya.';
    }

    public function background(): BackgroundUse
    {
        return BackgroundUse::Required;
    }

    public function slots(): array
    {
        return [
            'eyebrow' => ['label' => 'Label atas', 'kind' => 'text', 'max' => 24, 'required' => true],
            'headline' => ['label' => 'Judul', 'kind' => 'text', 'max' => 60, 'required' => true],
            'subline' => ['label' => 'Subjudul', 'kind' => 'text', 'max' => 120, 'required' => false],
        ];
    }

    public function compose(BrandKit $kit, TemplateText $text, ?string $background): string
    {
        $m = Svg::MARGIN;
        $headline = $this->fitter->wrap($text->headline, $kit->fontFile('heading'), 64, self::CONTENT_WIDTH, 3, 'Judul');
        $subline = $text->subline === null ? [] : $this->fitter->wrap($text->subline, $kit->fontFile('body'), 30, self::CONTENT_WIDTH, 2, 'Subjudul');
        $last = 884 + (count($headline) - 1) * 74;

        return Svg::document(
            '<rect width="'.Svg::WIDTH.'" height="'.Svg::HEIGHT.'" fill="'.$kit->color('background').'"/>'
            .($background === null
                ? '<rect x="'.$m.'" y="'.$m.'" width="'.self::CONTENT_WIDTH.'" height="620" rx="40" fill="'.$kit->color('secondary').'"/>'
                : Svg::image($background, $m, $m, self::CONTENT_WIDTH, 620, 40, 'card'))
            .'<rect x="'.$m.'" y="'.$m.'" width="'.self::CONTENT_WIDTH.'" height="620" rx="40" fill="none" stroke="'.$kit->color('border').'" stroke-width="2"/>'
            .$this->accentBar($kit, 744)
            .$this->eyebrow($kit, (string) $text->eyebrow, 802, $kit->color('primary'))
            .Svg::lines($headline, $m, 884, 64, 74, $kit->fontAttributes('heading'), $kit->color('foreground'))
            .Svg::lines($subline, $m, $last + 64, 30, 42, $kit->fontAttributes('body'), $kit->color('muted'))
            .$this->footer($kit, 'light', $kit->color('muted'))
        );
    }
}
