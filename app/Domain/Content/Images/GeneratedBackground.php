<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

/** One background from the provider: the image bytes and what it cost. */
final readonly class GeneratedBackground
{
    public function __construct(
        public string $bytes,
        public ?string $requestId,
        public float $billedCoins,
    ) {}
}
