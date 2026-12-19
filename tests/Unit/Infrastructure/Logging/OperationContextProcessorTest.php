<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Logging;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\OperationContextProcessor;
use App\Infrastructure\Runtime\OperationContext;
use App\Infrastructure\Runtime\OperationContextHolder;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class OperationContextProcessorTest extends TestCase
{
    public function testOperationFieldsAppearOnlyWhileContextIsActive(): void
    {
        $holder = new OperationContextHolder();
        $processor = new OperationContextProcessor($holder, RuntimeConfig::fromEnvironment());
        $record = new LogRecord(new \DateTimeImmutable(), 'http', Level::Info, 'probe');

        $without = $processor($record);
        self::assertArrayNotHasKey('request_id', $without->extra);
        self::assertSame('api-skeleton', $without->extra['service']);

        $holder->set(new OperationContext('http', '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a50', '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a51'));
        $with = $processor($record);
        self::assertSame('019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a50', $with->extra['request_id']);
        self::assertSame('019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a51', $with->extra['correlation_id']);

        $holder->clear();
        $after = $processor($record);
        self::assertArrayNotHasKey('request_id', $after->extra);
        self::assertArrayNotHasKey('correlation_id', $after->extra);
    }
}
