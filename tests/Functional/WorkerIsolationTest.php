<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Infrastructure\Runtime\OperationContextHolder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use OpenTelemetry\API\Trace\Span;
use Symfony\Component\Uid\Uuid;

final class WorkerIsolationTest extends FunctionalTestCase
{
    public function testSequentialRequestsInOneWorkerDoNotLeakOperationState(): void
    {
        $firstCorrelation = Uuid::v7()->toRfc4122();
        $first = $this->jsonRequest('POST', '/api/v1/examples', ['name' => 'First in worker', 'emitEvent' => false], [
            'X-Correlation-ID' => $firstCorrelation,
            'X-User-Id' => 'spoofed-user-must-be-ignored',
        ]);
        self::assertSame(201, $first->getStatusCode());
        $firstBody = $this->decode($first);
        $id = (string) $firstBody['data']['id'];
        $firstRequestId = (string) $firstBody['meta']['request_id'];

        $services = static::getContainer();
        $holder = $services->get(OperationContextHolder::class);
        self::assertInstanceOf(OperationContextHolder::class, $holder);
        self::assertNull($holder->get(), 'Operation context must be cleared after the HTTP operation.');
        self::assertFalse(Span::getCurrent()->getContext()->isValid(), 'OTel scope must not leak into the next operation.');

        $registry = $services->get(ManagerRegistry::class);
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $manager = $registry->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        self::assertSame([], $manager->getUnitOfWork()->getIdentityMap(), 'ORM identity map must be cleared after the operation.');
        self::assertTrue($manager->getConnection()->isConnected(), 'Database connection must stay open for the next operation in the worker.');
        $nativeConnection = $manager->getConnection()->getNativeConnection();

        $secondCorrelation = Uuid::v7()->toRfc4122();
        $second = $this->request('GET', '/api/v1/examples/'.$id, null, ['X-Correlation-ID' => $secondCorrelation]);
        self::assertSame(200, $second->getStatusCode(), (string) $second->getContent());
        $secondBody = $this->decode($second);

        self::assertSame($id, $secondBody['data']['id']);
        self::assertNotSame($firstRequestId, $secondBody['meta']['request_id']);
        self::assertSame($secondCorrelation, $secondBody['meta']['correlation_id']);
        self::assertSame($secondCorrelation, $second->headers->get('X-Correlation-ID'));
        self::assertNull($holder->get());
        self::assertFalse(Span::getCurrent()->getContext()->isValid());
        self::assertTrue($manager->getConnection()->isConnected(), 'The worker must not pay a new MySQL handshake for every request.');
        self::assertSame($nativeConnection, $registry->getManager()->getConnection()->getNativeConnection());
        self::assertStringNotContainsString('spoofed-user', (string) $second->getContent());
        self::assertStringNotContainsString('spoofed-user', (string) $first->getContent());
    }
}
