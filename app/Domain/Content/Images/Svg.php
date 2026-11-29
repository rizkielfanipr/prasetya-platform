<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

/** Small helpers the templates share. Every piece of text goes through escape(); nothing is ever interpolated raw. */
final class Svg
{
    public const int WIDTH = 1080;

    public const int HEIGHT = 1350;

    public const int MARGIN = 72;

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function document(string $body): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="'.self::WIDTH.'" height="'.self::HEIGHT
            .'" viewBox="0 0 '.self::WIDTH.' '.self::HEIGHT.'">'.$body.'</svg>';
    }

    /**
     * One text element per line, baselines `leading` apart.
     *
     * @param  list<string>  $lines
     */
    public static function lines(array $lines, int $x, int $y, int $size, int $leading, string $fontAttributes, string $fill, string $extra = ''): string
    {
        $out = '';
        foreach ($lines as $i => $line) {
            $out .= '<text x="'.$x.'" y="'.($y + $i * $leading).'" font-size="'.$size.'" '.$fontAttributes.' fill="'.$fill.'"'.$extra.'>'.self::escape($line).'</text>';
        }

        return $out;
    }

    /** A picture clipped to a rounded card, or full-bleed when $radius is 0. Covers the box like CSS `object-fit: cover`. */
    public static function image(string $dataUri, int $x, int $y, int $width, int $height, int $radius, string $id): string
    {
        $image = '<image x="'.$x.'" y="'.$y.'" width="'.$width.'" height="'.$height.'" preserveAspectRatio="xMidYMid slice" xlink:href="'.self::escape($dataUri).'"';
        if ($radius === 0) {
            return $image.'/>';
        }

        return '<defs><clipPath id="'.$id.'"><rect x="'.$x.'" y="'.$y.'" width="'.$width.'" height="'.$height.'" rx="'.$radius.'"/></clipPath></defs>'
            .$image.' clip-path="url(#'.$id.')"/>';
    }
}
