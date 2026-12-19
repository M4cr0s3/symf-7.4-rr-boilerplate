<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Logging;

use App\Infrastructure\Logging\SensitiveDataRedactor;
use PHPUnit\Framework\TestCase;

final class SensitiveDataRedactorTest extends TestCase
{
    public function testSecretsAndBodiesAreRedactedRecursively(): void
    {
        $redactor = new SensitiveDataRedactor();
        $result = $redactor->redact([
            'authorization' => 'Bearer abc.def.ghi',
            'nested' => ['password' => 'p@ss', 'api_key' => 'k', 'headers' => ['cookie' => 'sid=1']],
            'payload' => ['email' => 'private@example.test'],
            'safe' => 'ok',
            'dsn' => 'mysql://user:secret@db/app',
        ]);

        self::assertSame('<redacted>', $result['authorization']);
        self::assertSame('<redacted>', $result['nested']['password']);
        self::assertSame('<redacted>', $result['nested']['api_key']);
        self::assertSame('<redacted>', $result['nested']['headers']['cookie']);
        self::assertSame('<redacted>', $result['payload']);
        self::assertSame('ok', $result['safe']);
        self::assertSame('<redacted>', $result['dsn']);
    }

    public function testTextPatternsHideCredentials(): void
    {
        $redactor = new SensitiveDataRedactor();
        $text = $redactor->redactText('mysql://app:secret@mysql/app token=abc Bearer xyz.123 end');

        self::assertStringNotContainsString('secret', $text);
        self::assertStringNotContainsString('abc', $text);
        self::assertStringNotContainsString('xyz.123', $text);
        self::assertStringContainsString('<redacted>', $text);
    }
}
