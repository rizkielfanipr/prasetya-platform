<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

use App\Domain\Content\Exceptions\ContentActionRefused;

/** The words a person chose for one image, checked against the template's slots. */
final readonly class TemplateText
{
    /** @param  list<string>  $points */
    private function __construct(
        public ?string $eyebrow,
        public string $headline,
        public ?string $emphasis,
        public ?string $subline,
        public array $points,
        public ?string $cta,
    ) {}

    /**
     * @param  array<string, mixed>  $input  slot name => string, or list of strings for `points`
     * @param  list<string>  $allowedCtas  the brand's allowed CTAs; empty means any
     *
     * @throws ContentActionRefused
     */
    public static function from(PostTemplate $template, array $input, array $allowedCtas): self
    {
        $values = [];
        foreach ($template->slots() as $name => $slot) {
            if ($slot['kind'] === 'list') {
                $raw = is_array($input[$name] ?? null) ? $input[$name] : [];
                $items = array_values(array_filter(array_map(static fn (mixed $v): string => is_string($v) ? trim($v) : '', $raw), static fn (string $v): bool => $v !== ''));
                [$min, $max] = $slot['items'] ?? [1, 5];
                if (count($items) < $min || count($items) > $max) {
                    throw ContentActionRefused::because("{$slot['label']}: isi {$min} sampai {$max} poin.");
                }
                foreach ($items as $item) {
                    if (mb_strlen($item) > $slot['max']) {
                        throw ContentActionRefused::because("{$slot['label']}: setiap poin maksimal {$slot['max']} karakter.");
                    }
                }
                $values[$name] = $items;

                continue;
            }

            $value = is_string($input[$name] ?? null) ? trim((string) $input[$name]) : '';
            if ($value === '') {
                if ($slot['required']) {
                    throw ContentActionRefused::because("{$slot['label']} wajib diisi.");
                }
                $values[$name] = null;

                continue;
            }
            if (mb_strlen($value) > $slot['max']) {
                throw ContentActionRefused::because("{$slot['label']} maksimal {$slot['max']} karakter.");
            }
            if ($slot['kind'] === 'cta' && $allowedCtas !== [] && ! in_array($value, $allowedCtas, true)) {
                throw ContentActionRefused::because("{$slot['label']} harus salah satu CTA brand: ".implode(', ', $allowedCtas).'.');
            }
            $values[$name] = $value;
        }

        return new self(
            $values['eyebrow'] ?? null,
            (string) ($values['headline'] ?? ''),
            $values['emphasis'] ?? null,
            $values['subline'] ?? null,
            $values['points'] ?? [],
            $values['cta'] ?? null,
        );
    }

    /** @return array<string, string|list<string>|null> as stored on the generation */
    public function toArray(): array
    {
        return array_filter([
            'eyebrow' => $this->eyebrow,
            'headline' => $this->headline,
            'emphasis' => $this->emphasis,
            'subline' => $this->subline,
            'points' => $this->points === [] ? null : $this->points,
            'cta' => $this->cta,
        ], static fn (mixed $v): bool => $v !== null);
    }
}
