<?php

declare(strict_types=1);

namespace App\Domain\Content\Enums;

enum SourceOrigin: string
{
    case Search = 'SEARCH';
    case Manual = 'MANUAL';
    // Submitted by Hermes with `submit_research` (ADR-0019 §5); never fetched by Laravel.
    case Hermes = 'HERMES';
}
