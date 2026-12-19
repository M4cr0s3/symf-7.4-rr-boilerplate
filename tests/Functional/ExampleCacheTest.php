<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Infrastructure\Messaging\JobExecutor;
use App\Tests\Support\MessageEnvelopeFactory;
use Psr\Cache\CacheItemPoolInterface;

final class ExampleCacheTest extends FunctionalTestCase
{
    public function testExplicitCacheAsideAndInvalidationAfterJobProcessing(): void
    {
        $response = $this->jsonRequest('POST', '/api/v1/examples', ['name' => 'Cached example', 'emitEvent' => false]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $id = (string) $this->decode($response)['data']['id'];
        $pool = static::getContainer()->get('app.examples.cache');
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);

        $item = $pool->getItem('example-'.$id);
        self::assertTrue($item->isHit(), 'Create explicitly writes the new view to the Redis pool.');
        self::assertSame('pending', $item->get()['status']);

        $get = $this->request('GET', '/api/v1/examples/'.$id);
        self::assertSame(200, $get->getStatusCode());
        self::assertSame('pending', $this->decode($get)['data']['status']);

        $executor = static::getContainer()->get(JobExecutor::class);
        self::assertInstanceOf(JobExecutor::class, $executor);
        $result = $executor->execute(MessageEnvelopeFactory::make('skeleton.example.requested', ['example_id' => $id]));
        self::assertTrue($result->success, $result->error?->getMessage() ?? 'job execution failed');
        self::assertTrue(false === $result->duplicate);

        $item = $pool->getItem('example-'.$id);
        self::assertFalse($item->isHit(), 'The handler explicitly invalidates the cache item after changing the source of truth.');
        self::assertSame('processed', (string) $this->db->fetchOne('SELECT status FROM examples WHERE id = ?', [$id]));

        $after = $this->request('GET', '/api/v1/examples/'.$id);
        self::assertSame(200, $after->getStatusCode());
        self::assertSame('processed', $this->decode($after)['data']['status']);
        $item = $pool->getItem('example-'.$id);
        self::assertTrue($item->isHit());
        self::assertSame('processed', $item->get()['status']);
    }
}
