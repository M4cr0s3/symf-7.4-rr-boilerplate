<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

enum ErrorCategory: string
{
    case Transient = 'transient';
    case Permanent = 'permanent';
    case Unknown = 'unknown';
}
