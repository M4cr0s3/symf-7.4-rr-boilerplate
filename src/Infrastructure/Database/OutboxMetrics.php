<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Doctrine\DBAL\Connection;

/**
 * DB-derived metrics for the standalone outbox publisher container.
 */
final readonly class OutboxMetrics
{
    public function __construct(private Connection $connection)
    {
    }

    public function render(): string
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $row = $this->connection->fetchAssociative(
            "SELECT
                COALESCE(SUM(status = 'pending'), 0) AS pending_count,
                COALESCE(SUM(status = 'processing'), 0) AS processing_count,
                COALESCE(SUM(status = 'published'), 0) AS published_count,
                COALESCE(SUM(status = 'failed'), 0) AS failed_count,
                COALESCE(SUM(last_error IS NOT NULL), 0) AS error_rows,
                COALESCE(SUM(attempts), 0) AS attempts_sum,
                COALESCE(MAX(CASE WHEN status IN ('pending','processing')
                    THEN TIMESTAMPDIFF(MICROSECOND, created_at, ?) / 1000000 END), 0) AS oldest_age_seconds,
                COALESCE(AVG(CASE WHEN published_at IS NOT NULL
                    THEN TIMESTAMPDIFF(MICROSECOND, created_at, published_at) / 1000000 END), 0) AS avg_delay_seconds,
                COALESCE(MAX(CASE WHEN published_at IS NOT NULL
                    THEN TIMESTAMPDIFF(MICROSECOND, created_at, published_at) / 1000000 END), 0) AS max_delay_seconds
             FROM outbox_messages",
            [$now->format('Y-m-d H:i:s.u')],
        );
        if (!\is_array($row)) {
            $row = [];
        }

        $metrics = [
            'app_outbox_pending' => ['gauge', 'Outbox records waiting for publication.', $row['pending_count'] ?? 0],
            'app_outbox_processing' => ['gauge', 'Outbox records currently reserved by a publisher.', $row['processing_count'] ?? 0],
            'app_outbox_published' => ['gauge', 'Outbox records marked published.', $row['published_count'] ?? 0],
            'app_outbox_failed' => ['gauge', 'Outbox records in terminal failed state.', $row['failed_count'] ?? 0],
            'app_outbox_error_rows' => ['gauge', 'Outbox rows whose last attempt recorded an error.', $row['error_rows'] ?? 0],
            'app_outbox_attempts' => ['gauge', 'Sum of outbox publication attempts.', $row['attempts_sum'] ?? 0],
            'app_outbox_oldest_pending_age_seconds' => ['gauge', 'Age of the oldest pending or processing outbox record.', number_format((float) ($row['oldest_age_seconds'] ?? 0), 3, '.', '')],
            'app_outbox_publication_delay_seconds_avg' => ['gauge', 'Average delay from enqueue to confirmed publication.', number_format((float) ($row['avg_delay_seconds'] ?? 0), 3, '.', '')],
            'app_outbox_publication_delay_seconds_max' => ['gauge', 'Maximum delay from enqueue to confirmed publication.', number_format((float) ($row['max_delay_seconds'] ?? 0), 3, '.', '')],
        ];

        $output = '';
        foreach ($metrics as $name => [$type, $help, $value]) {
            $output .= \sprintf("# HELP %s %s\n# TYPE %s %s\n%s %s\n", $name, $help, $name, $type, $name, $value);
        }

        return $output;
    }
}
