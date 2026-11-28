<?php

declare(strict_types=1);

namespace App\Http\Requests\BackOffice\Content;

use Closure;

/**
 * A revision's content fields, shared by a person's editor and Hermes' `submit_revision_draft` (ADR-0019 §5), so both
 * meet the same limits. Lengths follow Instagram's where it has one.
 */
final class ContentRevisionRules
{
    public const int MAX_HASHTAGS = 30;

    public const int CAPTION_MAX = 2200;

    /**
     * @param  string  $prefix  e.g. `fields.` when the fields are nested
     * @return array<string, mixed>
     */
    public static function fields(string $prefix = ''): array
    {
        return [
            "{$prefix}objective" => ['nullable', 'string', 'max:1000'],
            "{$prefix}audience" => ['nullable', 'string', 'max:1000'],
            "{$prefix}brief" => ['nullable', 'string', 'max:5000'],
            "{$prefix}caption" => ['nullable', 'string', 'max:'.self::CAPTION_MAX],
            "{$prefix}hashtags" => ['nullable', 'string', 'max:1000', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && preg_match_all('/#[^\s#]+/u', $value) > self::MAX_HASHTAGS) {
                    $fail('Instagram menerima maksimal '.self::MAX_HASHTAGS.' hashtag.');
                }
            }],
            "{$prefix}alt_text" => ['nullable', 'string', 'max:1000'],
            "{$prefix}visual_direction" => ['nullable', 'string', 'max:3000'],
        ];
    }
}
