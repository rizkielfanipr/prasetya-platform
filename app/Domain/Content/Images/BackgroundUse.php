<?php

declare(strict_types=1);

namespace App\Domain\Content\Images;

/** Whether a template carries an AI background. */
enum BackgroundUse: string
{
    case Required = 'REQUIRED';
    case Optional = 'OPTIONAL';
    case None = 'NONE';
}
