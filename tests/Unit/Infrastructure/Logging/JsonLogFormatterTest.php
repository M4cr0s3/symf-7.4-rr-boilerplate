<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Logging;

use App\Infrastructure\Logging\JsonLogFormatter;
use App\Infrastructure\Logging\SensitiveDataRedactor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class JsonLogFormatterTest extends TestCase
{
    public function testItProducesOneFlatJsonObjectAndRedactsContext(): void
    {
        $formatter = new JsonLogFormatter(new SensitiveDataRedactor());
        $record = new LogRecord(
            datetime: new \DateTimeImmutable('2026-12-19T12:00:00+00:00'),
            channel: 'http',
            level: Level::Info,
            message: 'http.response',
            context: [
                'method' => 'POST',
                'authorization' => 'Bearer must-not-leak',
                'nested' => ['password' => 'secret-password'],
            ],
            extra: [
                'service' => 'api-skeleton',
                'environment' => 'test',
                'request_id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a50',
                'duration_ms' => 12.5,
            ],
        );

        $formatted = $formatter->format($record);
        self::assertSame(1, substr_count($formatted, "\n"));
        self::assertStringEndsWith("\n", $formatted);
        $decoded = json_decode(trim($formatted), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('2026-12-19T12:00:00.000Z', $decoded['timestamp']);
        self::assertSame('info', $decoded['level']);
        self::assertSame('http', $decoded['channel']);
        self::assertSame('http.response', $decoded['message']);
        self::assertSame('api-skeleton', $decoded['service']);
        self::assertSame('019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a50', $decoded['request_id']);
        self::assertSame(12.5, $decoded['duration_ms']);
        self::assertSame('<redacted>', $decoded['context']['authorization']);
        self::assertSame('<redacted>', $decoded['context']['nested']['password']);
        self::assertStringNotContainsString('must-not-leak', $formatted);
        self::assertStringNotContainsString('secret-password', $formatted);
    }
}
