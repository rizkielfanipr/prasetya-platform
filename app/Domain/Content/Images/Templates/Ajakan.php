<?php

declare(strict_types=1);

namespace App\Domain\Content\Images\Templates;

use App\Domain\Content\Images\BackgroundUse;
use App\Domain\Content\Images\BrandKit;
use App\Domain\Content\Images\Svg;
use App\Domain\Content\Images\TemplateText;

/** Promotion or call to action: orange page, an optional picture card, white headline, a CTA pill from the brand list. */
final class Ajakan extends BrandTemplate
{
    public function code(): string
    {
        return 'ajakan';
    }

    public function label(): string
    {
        return 'Ajakan';
    }

    public function description(): string
    {
        return 'Promo atau ajakan. Latar oranye dengan tombol CTA brand.';
    }

    public function background(): BackgroundUse
    {
        return BackgroundUse::Optional;
    }

    public function slots(): array
    {
        return [
            'eyebrow' => ['label' => 'Label atas', 'kind' => 'text', 'max' => 24, 'required' => true],
            'headline' => ['label' => 'Judul', 'kind' => 'text', 'max' => 60, 'required' => true],
            'subline' => ['label' => 'Subjudul', 'kind' => 'text', 'max' => 60, 'required' => false],
            'cta' => ['label' => 'Tombol CTA', 'kind' => 'cta', 'max' => 28, 'required' => true],
        ];
    }

    public function compose(BrandKit $kit, TemplateText $text, ?string $background): string
    {
        $m = Svg::MARGIN;
        $headline = $this->fitter->wrap($text->headline, $kit->fontFile('heading'), 68, self::CONTENT_WIDTH, 3, 'Judul');
        $subline = $text->subline === null ? [] : $this->fitter->wrap($text->subline, $kit->fontFile('body'), 30, self::CONTENT_WIDTH, 1, 'Subjudul');
        $cta = (string) $text->cta;
        $ctaWidth = max(360, $this->fitter->width($cta, $kit->fontFile('strong'), 32) + 120);
        if ($ctaWidth > self::CONTENT_WIDTH) {
            $this->fitter->wrap($cta, $kit->fontFile('strong'), 32, self::CONTENT_WIDTH - 120, 1, 'Tombol CTA');
        }
        $last = 748 + (count($headline) - 1) * 80;
        $pillTop = $subline === [] ? $last + 58 : $last + 138;
        $white = '#FFFFFF';

        $picture = $background === null
            ? '<rect x="'.$m.'" y="'.$m.'" width="'.self::CONTENT_WIDTH.'" height="500" rx="40" fill="'.$kit->color('accent').'"/>'.$kit->logo(false, 280, 243, 520)
            : Svg::image($background, $m, $m, self::CONTENT_WIDTH, 500, 40, 'card');

        return Svg::document(
            '<rect width="'.Svg::WIDTH.'" height="'.Svg::HEIGHT.'" fill="'.$kit->color('primary').'"/>'
            // The logo's tiles, faint, as texture; drawn before the text so it never covers a word.
            .'<g opacity="0.14" fill="'.$white.'"><rect x="760" y="760" width="180" height="180" rx="44"/><path d="M977 760h87a90 90 0 0 1 0 180h-87Z"/>'
            .'<path d="M760 977h180A180 180 0 0 1 760 1157Z"/><circle cx="1067" cy="1067" r="44"/></g>'
            .$picture
            .$this->eyebrow($kit, (string) $text->eyebrow, 666, $kit->color('accent'))
            .Svg::lines($headline, $m, 748, 68, 80, $kit->fontAttributes('heading'), $white)
            .Svg::lines($subline, $m, $last + 96, 30, 42, $kit->fontAttributes('body'), $kit->color('secondary'))
            .'<rect x="'.$m.'" y="'.$pillTop.'" width="'.$ctaWidth.'" height="92" rx="46" fill="'.$white.'"/>'
            .'<text x="'.($m + intdiv($ctaWidth, 2)).'" y="'.($pillTop + 58).'" text-anchor="middle" font-size="32" '.$kit->fontAttributes('strong')
            .' fill="'.$kit->color('foreground').'">'.Svg::escape($cta).'</text>'
            .$this->footer($kit, 'primary', $kit->color('secondary'))
        );
    }
}
