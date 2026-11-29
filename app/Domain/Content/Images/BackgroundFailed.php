<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

use RuntimeException;

/** The provider gave no usable background. `code` is stored on the generation; the message is safe to show. */
final class BackgroundFailed extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function because(string $reason, string $message): self
    {
        return new self($reason, $message);
    }
}
