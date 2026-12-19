<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Database\OutboxRepository;
use App\Infrastructure\Messaging\OutboxWriter;
use App\Tests\Support\IntegrationTestCase;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Uid\Uuid;

final class OutboxRepositoryTest extends IntegrationTestCase
{
    public function testOutboxWriterRequiresTransactionAndRollsBackAtomically(): void
    {
        $writer = static::getContainer()->get(OutboxWriter::class);
        self::assertInstanceOf(OutboxWriter::class, $writer);

        try {
            $writer->enqueue('app.processing', 'test.event', []);
            self::fail('Writing outside a transaction must be rejected.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('business MySQL transaction', $exception->getMessage());
        }
        self::assertSame(0, $this->countRows('outbox_messages'));

        $this->db->beginTransaction();
        $writer->enqueue('app.processing', 'test.event', ['value' => 'atomic']);
        $this->db->rollBack();
        self::assertSame(0, $this->countRows('outbox_messages'));

        $this->db->beginTransaction();
        $messageId = $writer->enqueue('app.processing', 'test.event', ['value' => 'atomic']);
        self::assertSame(1, $this->countRows('outbox_messages'));
        $this->db->commit();

        $row = $this->db->fetchAssociative('SELECT * FROM outbox_messages WHERE message_id = ?', [$messageId]);
        self::assertIsArray($row);
        self::assertSame('pending', $row['status']);
        self::assertSame('test.event', $row['message_type']);
        self::assertSame('atomic', json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR)['value']);
    }

    public function testClaimLeaseFencingAndFailureStateTransitions(): void
    {
        $repository = new OutboxRepository($this->db);
        $this->insertOutbox('019bbda7-0bc8-7c4d-a0e1-d2e6e51c2001');
        $this->insertOutbox('019bbda7-0bc8-7c4d-a0e1-d2e6e51c2002');
        $now = new \DateTimeImmutable('2026-12-19 12:00:00', new \DateTimeZone('UTC'));

        $first = $repository->claimBatch(1, 'publisher-a', 30, $now);
        self::assertCount(1, $first);
        $record = $first[0];
        self::assertSame(1, $record->attempts);
        self::assertSame('processing', $this->outboxStatus($record->messageId));

        $second = $repository->claimBatch(5, 'publisher-b', 30, $now);
        self::assertCount(1, $second);
        self::assertNotSame($record->id, $second[0]->id);

        self::assertFalse($repository->markPublished($record->id, 'publisher-b', $now));
        self::assertTrue($repository->markPublished($record->id, 'publisher-a', $now));
        self::assertSame('published', $this->outboxStatus($record->messageId));

        // Fail the second record terminally and verify that a stale owner cannot mark it published.
        self::assertTrue($repository->markFailedAttempt($second[0], 'publisher-b', 'broker down', 1, $now, 1000, 5000));
        self::assertSame('failed', $this->outboxStatus($second[0]->messageId));
        self::assertFalse($repository->markPublished($second[0]->id, 'publisher-b', $now));

        // Expired lease below max attempts is reclaimable.
        $this->insertOutbox('019bbda7-0bc8-7c4d-a0e1-d2e6e51c2003', 'processing', 1, '2026-12-19 11:59:00.000000');
        $this->insertOutbox('019bbda7-0bc8-7c4d-a0e1-d2e6e51c2004', 'processing', 3, '2026-12-19 11:59:00.000000');
        $recovery = $repository->recoverExpiredLeases($now, 3);
        self::assertSame(1, $recovery['requeued']);
        self::assertSame(1, $recovery['failed']);
        self::assertSame('pending', $this->outboxStatus('019bbda7-0bc8-7c4d-a0e1-d2e6e51c2003'));
        self::assertSame('failed', $this->outboxStatus('019bbda7-0bc8-7c4d-a0e1-d2e6e51c2004'));
    }

    public function testRetryBackoffIsBoundedAndReleasesTheLease(): void
    {
        $repository = new OutboxRepository($this->db);
        $this->insertOutbox('019bbda7-0bc8-7c4d-a0e1-d2e6e51c2005');
        $now = new \DateTimeImmutable('2026-12-19 12:00:00', new \DateTimeZone('UTC'));

        $record = $repository->claimBatch(1, 'owner', 30, $now)[0];
        self::assertFalse($repository->markFailedAttempt($record, 'owner', 'temporary', 3, $now, 1000, 2000));
        $row = $this->db->fetchAssociative('SELECT status, available_at, locked_by, last_error FROM outbox_messages WHERE id = ?', [$record->id]);
        self::assertIsArray($row);
        self::assertSame('pending', $row['status']);
        self::assertNull($row['locked_by']);
        self::assertSame('temporary', $row['last_error']);
        $availableAt = new \DateTimeImmutable((string) $row['available_at'], new \DateTimeZone('UTC'));
        self::assertGreaterThan($now, $availableAt);
        self::assertLessThanOrEqual($now->modify('+2.4 seconds'), $availableAt);
    }

    public function testConcurrentPublishersClaimEachRecordOnce(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the concurrency test.');
        }

        $total = 24;
        for ($i = 0; $i < $total; ++$i) {
            $this->insertOutbox(sprintf('019bbda7-0bc8-7c4d-a0e1-d2e6e51c%04d', 3000 + $i));
        }

        $params = $this->db->getParams();
        // Never share a live PDO socket across fork: a child destructor would send COM_QUIT.
        $this->db->close();
        $directory = sys_get_temp_dir().'/outbox-concurrency-'.Uuid::v4()->toRfc4122();
        mkdir($directory, 0o777, true);
        $go = $directory.'/go';
        $children = [];
        for ($worker = 0; $worker < 2; ++$worker) {
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid, 'Could not fork a publisher process.');
            if (0 === $pid) {
                $file = $directory.'/worker-'.$worker.'.log';
                $errorFile = $directory.'/worker-'.$worker.'.error';
                $error = null;
                $connection = null;
                try {
                    while (!is_file($go)) {
                        usleep(1000);
                    }
                    $connection = DriverManager::getConnection($params);
                    $repository = new OutboxRepository($connection);
                    $deadline = microtime(true) + 15.0;
                    while (microtime(true) < $deadline) {
                        $pending = (int) $connection->fetchOne("SELECT COUNT(*) FROM outbox_messages WHERE status = 'pending'");
                        if (0 === $pending) {
                            break;
                        }
                        $records = $repository->claimBatch(1, 'worker-'.$worker, 30, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
                        if ([] === $records) {
                            usleep(1000);
                            continue;
                        }
                        file_put_contents($file, $records[0]->messageId."\n", FILE_APPEND | LOCK_EX);
                        usleep(4000);
                        $repository->markPublished($records[0]->id, 'worker-'.$worker, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
                    }
                } catch (\Throwable $exception) {
                    $error = $exception::class.': '.$exception->getMessage();
                } finally {
                    if (null !== $connection) {
                        $connection->close();
                    }
                }
                if (null !== $error) {
                    file_put_contents($errorFile, $error);
                }
                exit(null === $error ? 0 : 1);
            }
            $children[] = $pid;
        }

        touch($go);
        $exitCodes = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $exitCodes[] = pcntl_wexitstatus($status);
        }
        self::assertSame([0, 0], $exitCodes, $this->childErrors($directory));

        $claims = [];
        foreach (glob($directory.'/worker-*.log') ?: [] as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $id) {
                $claims[] = $id;
            }
        }
        self::assertCount($total, $claims);
        self::assertCount($total, array_unique($claims));
        self::assertSame($total, (int) $this->db->fetchOne("SELECT COUNT(*) FROM outbox_messages WHERE status = 'published'"));

        $this->removeDirectory($directory);
    }

    private function insertOutbox(string $messageId, string $status = 'pending', int $attempts = 0, ?string $lockedUntil = null): void
    {
        $headers = json_encode(['correlation_id' => Uuid::v7()->toRfc4122()], JSON_THROW_ON_ERROR);
        $this->db->insert('outbox_messages', [
            'message_id' => $messageId,
            'queue_name' => 'app.processing',
            'message_type' => 'test.scripted',
            'payload' => '{}',
            'headers' => $headers,
            'status' => $status,
            'attempts' => $attempts,
            'available_at' => '2026-12-19 11:00:00.000000',
            'created_at' => '2026-12-19 11:00:00.000000',
            'locked_by' => 'processing' === $status ? 'stale-owner' : null,
            'locked_at' => 'processing' === $status ? '2026-12-19 11:59:00.000000' : null,
            'locked_until' => $lockedUntil,
        ]);
    }

    private function outboxStatus(string $messageId): string
    {
        return (string) $this->db->fetchOne('SELECT status FROM outbox_messages WHERE message_id = ?', [$messageId]);
    }

    private function countRows(string $table): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.$table);
    }

    private function childErrors(string $directory): string
    {
        $errors = '';
        foreach (glob($directory.'/worker-*.error') ?: [] as $file) {
            $errors .= basename($file).': '.file_get_contents($file)."\n";
        }

        return $errors;
    }

    private function removeDirectory(string $directory): void
    {
        foreach (glob($directory.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($directory);
    }
}
