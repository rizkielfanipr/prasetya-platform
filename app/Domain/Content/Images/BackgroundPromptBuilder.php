<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

/**
 * The background prompt (ADR-0022 §4): the person's visual direction, the brand's look, where the template leaves room,
 * and a fixed ban on anything the template draws itself. Text in a generated image is never trusted, so it is forbidden.
 */
final class BackgroundPromptBuilder
{
    public const string VERSION = 'background-v1';

    private const array COMPOSITION = [
        'sorotan' => 'Landscape-friendly composition with the main subject in the centre, bright natural light.',
        'gelap' => 'Low-key, moody scene with deep navy shadows; keep the lower half calm and uncluttered.',
        'ajakan' => 'Bright, friendly, horizontal composition with the subject in the centre.',
    ];

    public function build(BrandKit $kit, PostTemplate $template, string $visualDirection): string
    {
        $prompt = implode("\n", array_filter([
            trim($visualDirection),
            'Style: '.$kit->visualGuidance.' Palette: cream '.$kit->color('background').', navy '.$kit->color('foreground').', orange '.$kit->color('primary').' accents.',
            self::COMPOSITION[$template->code()] ?? null,
            'Photographic or clean editorial illustration for an Indonesian small-business audience.',
            'Strictly no text, letters, numbers, words, signage, logos, brand marks, watermarks, or user-interface labels anywhere in the image. No recognisable real people.',
        ]));

        return mb_substr($prompt, 0, 4000);
    }
}
