<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

use App\Domain\Content\Images\Templates\Ajakan;
use App\Domain\Content\Images\Templates\Gelap;
use App\Domain\Content\Images\Templates\Langkah;
use App\Domain\Content\Images\Templates\Sorotan;

/** The layouts a brand kit can use, in the order the screen shows them. */
final readonly class PostTemplates
{
    public function __construct(private TextFitter $fitter) {}

    /** @return list<PostTemplate> */
    public function all(): array
    {
        return [new Sorotan($this->fitter), new Gelap($this->fitter), new Langkah($this->fitter), new Ajakan($this->fitter)];
    }

    public function find(string $code): ?PostTemplate
    {
        foreach ($this->all() as $template) {
            if ($template->code() === $code) {
                return $template;
            }
        }

        return null;
    }
}
