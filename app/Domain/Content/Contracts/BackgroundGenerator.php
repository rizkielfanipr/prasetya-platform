<?php

declare(strict_types=1);

namespace App\Domain\Content\Contracts;

use App\Domain\Content\Images\BackgroundFailed;
use App\Domain\Content\Images\GeneratedBackground;

/** Makes one text-free background picture for a post template (ADR-0022). */
interface BackgroundGenerator
{
    public function provider(): string;

    public function model(): ?string;

    /** Why backgrounds cannot be made with this configuration, or null when they can. */
    public function unavailableReason(): ?string;

    /**
     * The same idempotency key with the same prompt never bills twice.
     *
     * @throws BackgroundFailed
     */
    public function generate(string $prompt, string $idempotencyKey): GeneratedBackground;
}
