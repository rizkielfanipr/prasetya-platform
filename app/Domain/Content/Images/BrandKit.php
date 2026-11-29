<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

use App\Domain\Content\Models\ContentBrand;
use RuntimeException;

/**
 * A brand's image assets (ADR-0022): colours, fonts, logos, and domain from `resources/content-brands/<CODE>/`. A brand
 * without that folder has no templates yet, so image generation is unavailable for it.
 */
final readonly class BrandKit
{
    /**
     * @param  array<string, string>  $colors
     * @param  array<string, array{family: string, weight: int, style?: string, file: string}>  $fonts
     */
    private function __construct(
        public string $code,
        public string $directory,
        public array $colors,
        public array $fonts,
        public string $domain,
        public string $visualGuidance,
    ) {}

    public static function for(ContentBrand $brand): ?self
    {
        // Brand codes are upper-case identifiers; anything else never reaches the filesystem.
        if (preg_match('/^[A-Z0-9_]{2,32}$/', $brand->code) !== 1) {
            return null;
        }
        $directory = resource_path("content-brands/{$brand->code}");
        $manifest = "{$directory}/brand.json";
        if (! is_file($manifest)) {
            return null;
        }
        /** @var array{colors: array<string, string>, fonts: array<string, array{family: string, weight: int, style?: string, file: string}>, domain: string, visual_guidance: string} $data */
        $data = json_decode((string) file_get_contents($manifest), true, 8, JSON_THROW_ON_ERROR);

        return new self($brand->code, $directory, $data['colors'], $data['fonts'], $data['domain'], $data['visual_guidance']);
    }

    public function color(string $name): string
    {
        return $this->colors[$name] ?? throw new RuntimeException("Brand {$this->code} has no colour {$name}.");
    }

    public function fontFile(string $role): string
    {
        return "{$this->directory}/fonts/{$this->font($role)['file']}";
    }

    public function fontDirectory(): string
    {
        return "{$this->directory}/fonts";
    }

    /** SVG presentation attributes for a font role, e.g. `font-family="Raleway" font-weight="700"`. */
    public function fontAttributes(string $role): string
    {
        $font = $this->font($role);
        $attributes = 'font-family="'.Svg::escape($font['family']).'" font-weight="'.$font['weight'].'"';

        return isset($font['style']) ? $attributes.' font-style="'.Svg::escape($font['style']).'"' : $attributes;
    }

    /** The brand's own logo file nested at a position; never recoloured (webworks design.md). */
    public function logo(bool $onDark, int $x, int $y, int $width): string
    {
        $source = (string) file_get_contents($this->directory.($onDark ? '/logo-white.svg' : '/logo.svg'));
        preg_match('/viewBox="([\d.\s]+)"/', $source, $viewBox);
        [, , $boxWidth, $boxHeight] = array_map('floatval', preg_split('/\s+/', trim($viewBox[1] ?? '0 0 1 1')) ?: [0, 0, 1, 1]);
        $inner = (string) preg_replace(['/^.*?<svg[^>]*>/s', '/<\/svg>\s*$/s', '/<title>.*?<\/title>/s'], '', $source);
        $height = (int) round($width * $boxHeight / max($boxWidth, 1));

        return "<svg x=\"{$x}\" y=\"{$y}\" width=\"{$width}\" height=\"{$height}\" viewBox=\"{$viewBox[1]}\">{$inner}</svg>";
    }

    /** @return array{family: string, weight: int, style?: string, file: string} */
    private function font(string $role): array
    {
        return $this->fonts[$role] ?? throw new RuntimeException("Brand {$this->code} has no font role {$role}.");
    }
}
