<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Messaging;

use App\Domain\Exception\InvalidMessageException;
use App\Domain\Exception\PermanentException;
use App\Domain\Exception\TemporaryException;
use App\Infrastructure\Messaging\ErrorCategory;
use App\Infrastructure\Messaging\ErrorClassifier;
use PHPUnit\Framework\TestCase;

final class ErrorClassifierTest extends TestCase
{
    public function testClassification(): void
    {
        $classifier = new ErrorClassifier();
        self::assertSame(ErrorCategory::Transient, $classifier->classify(new TemporaryException('later')));
        self::assertSame(ErrorCategory::Permanent, $classifier->classify(new PermanentException('never')));
        self::assertSame(ErrorCategory::Permanent, $classifier->classify(new InvalidMessageException('bad')));
        self::assertSame(ErrorCategory::Unknown, $classifier->classify(new \RuntimeException('?')));
    }
}
