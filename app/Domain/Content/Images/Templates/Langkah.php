<?php

declare(strict_types=1);

namespace App\Domain\Content\Images\Templates;

use App\Domain\Content\Images\BackgroundUse;
use App\Domain\Content\Images\BrandKit;
use App\Domain\Content\Images\Svg;
use App\Domain\Content\Images\TemplateText;

/** Steps, tips, FAQ: no picture, numbered points in a white card. */
final class Langkah extends BrandTemplate
{
    private const int ROW = 118;

    public function code(): string
    {
        return 'langkah';
    }

    public function label(): string
    {
        return 'Langkah';
    }

    public function description(): string
    {
        return 'Langkah, tips, atau FAQ. Tanpa gambar AI, poin bernomor.';
    }

    public function background(): BackgroundUse
    {
        return BackgroundUse::None;
    }

    public function slots(): array
    {
        return [
            'eyebrow' => ['label' => 'Label atas', 'kind' => 'text', 'max' => 24, 'required' => true],
            'headline' => ['label' => 'Judul', 'kind' => 'text', 'max' => 44, 'required' => true],
            'points' => ['label' => 'Poin', 'kind' => 'list', 'max' => 40, 'required' => true, 'items' => [3, 5]],
            'subline' => ['label' => 'Catatan bawah', 'kind' => 'text', 'max' => 60, 'required' => false],
        ];
    }

    public function compose(BrandKit $kit, TemplateText $text, ?string $background): string
    {
        $m = Svg::MARGIN;
        // The decorative dot sits top-right, so the headline keeps clear of it.
        $headline = $this->fitter->wrap($text->headline, $kit->fontFile('heading'), 68, self::CONTENT_WIDTH - 176, 2, 'Judul');
        $subline = $text->subline === null ? [] : $this->fitter->wrap($text->subline, $kit->fontFile('body'), 30, self::CONTENT_WIDTH, 1, 'Catatan bawah');
        $cardTop = 250 + (count($headline) - 1) * 80 + 60;
        $rows = '';
        foreach ($text->points as $i => $point) {
            $this->fitter->wrap($point, $kit->fontFile('label'), 34, self::CONTENT_WIDTH - 176, 1, 'Poin '.($i + 1));
            $y = $cardTop + 40 + $i * self::ROW;
            $rows .= '<rect x="'.($m + 40).'" y="'.$y.'" width="64" height="64" rx="16" fill="'.$kit->color('primary').'"/>'
                .'<text x="'.($m + 72).'" y="'.($y + 45).'" text-anchor="middle" font-size="34" '.$kit->fontAttributes('heading').' fill="#FFFFFF">'.($i + 1).'</text>'
                .'<text x="'.($m + 136).'" y="'.($y + 44).'" font-size="34" '.$kit->fontAttributes('label').' fill="'.$kit->color('foreground').'">'.Svg::escape($point).'</text>'
                .($i < count($text->points) - 1
                    ? '<line x1="'.($m + 40).'" y1="'.($y + 91).'" x2="'.(Svg::WIDTH - $m - 40).'" y2="'.($y + 91).'" stroke="'.$kit->color('border').'" stroke-width="2"/>'
                    : '');
        }
        $cardHeight = count($text->points) * self::ROW + 22;

        return Svg::document(
            '<rect width="'.Svg::WIDTH.'" height="'.Svg::HEIGHT.'" fill="'.$kit->color('background').'"/>'
            .'<circle cx="'.(Svg::WIDTH - 150).'" cy="150" r="70" fill="'.$kit->color('accent').'"/><circle cx="'.(Svg::WIDTH - 150).'" cy="150" r="22" fill="'.$kit->color('primary').'"/>'
            .$this->accentBar($kit, 108)
            .$this->eyebrow($kit, (string) $text->eyebrow, 166, $kit->color('primary'))
            .Svg::lines($headline, $m, 250, 68, 80, $kit->fontAttributes('heading'), $kit->color('foreground'))
            .'<rect x="'.$m.'" y="'.$cardTop.'" width="'.self::CONTENT_WIDTH.'" height="'.$cardHeight.'" rx="40" fill="#FFFFFF" stroke="'.$kit->color('border').'" stroke-width="2"/>'
            .$rows
            .Svg::lines($subline, $m, $cardTop + $cardHeight + 100, 30, 42, $kit->fontAttributes('body'), $kit->color('muted'))
            .$this->footer($kit, 'light', $kit->color('muted'))
        );
    }
}
