<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

use App\Domain\Content\Exceptions\ContentActionRefused;

/** One brand layout for a 1080×1350 post (ADR-0022). Every word and the logo are drawn here, never by the model. */
interface PostTemplate
{
    public function code(): string;

    public function label(): string;

    public function description(): string;

    public function background(): BackgroundUse;

    /**
     * The text slots in screen order.
     *
     * @return array<string, array{label: string, kind: 'text'|'list'|'cta', max: int, required: bool, items?: array{int, int}}>
     */
    public function slots(): array;

    /**
     * The finished SVG; `$background` is a data URI, or null for a template-only image.
     *
     * @throws ContentActionRefused when the text does not fit
     */
    public function compose(BrandKit $kit, TemplateText $text, ?string $background): string;
}
