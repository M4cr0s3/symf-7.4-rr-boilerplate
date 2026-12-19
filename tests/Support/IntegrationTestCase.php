<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Infrastructure\Messaging\AmqpConnectionFactory;
use App\Infrastructure\Messaging\MessagingConfig;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

abstract class IntegrationTestCase extends KernelTestCase
{
    protected Connection $db;

    protected RabbitTestHelper $rabbit;

    protected function setUp(): void
    {
        parent::setUp();
        if ('1' !== getenv('TEST_INTEGRATION')) {
            self::markTestSkipped('Set TEST_INTEGRATION=1 and use the isolated test Compose stack.');
        }

        self::bootKernel();
        $services = static::getContainer();
        $this->db = $services->get(Connection::class);

        foreach (['dead_letter_messages', 'operator_audit_log', 'processed_messages', 'outbox_messages', 'examples'] as $table) {
            $this->db->executeStatement('DELETE FROM '.$table);
        }

        foreach (['app.examples.cache', 'app.alerts.cache'] as $poolId) {
            $pool = $services->get($poolId);
            if ($pool instanceof CacheItemPoolInterface) {
                $pool->clear();
            }
        }

        $this->rabbit = new RabbitTestHelper(
            $services->get(AmqpConnectionFactory::class),
            $services->get(MessagingConfig::class),
        );
        $this->rabbit->declareAndPurge();
    }
}
