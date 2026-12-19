<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Initial skeleton schema: examples, transactional outbox, idempotency and DLQ registry.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE examples (
                id CHAR(36) NOT NULL,
                name VARCHAR(120) NOT NULL,
                description LONGTEXT DEFAULT NULL,
                status VARCHAR(20) NOT NULL,
                created_at DATETIME(6) NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                processed_at DATETIME(6) DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                INDEX idx_examples_created_at (created_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE outbox_messages (
                id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
                message_id CHAR(36) NOT NULL,
                queue_name VARCHAR(191) NOT NULL,
                message_type VARCHAR(191) NOT NULL,
                payload JSON NOT NULL,
                headers JSON NOT NULL,
                status VARCHAR(16) NOT NULL,
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                available_at DATETIME(6) NOT NULL,
                created_at DATETIME(6) NOT NULL,
                published_at DATETIME(6) DEFAULT NULL,
                last_error LONGTEXT DEFAULT NULL,
                locked_at DATETIME(6) DEFAULT NULL,
                locked_until DATETIME(6) DEFAULT NULL,
                locked_by VARCHAR(128) DEFAULT NULL,
                UNIQUE INDEX uniq_outbox_message_id (message_id),
                INDEX idx_outbox_status_available (status, available_at),
                INDEX idx_outbox_created_at (created_at),
                INDEX idx_outbox_lease (status, locked_until),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE processed_messages (
                id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
                message_id CHAR(36) NOT NULL,
                handler VARCHAR(191) NOT NULL,
                processed_at DATETIME(6) NOT NULL,
                UNIQUE INDEX uniq_processed_message_handler (message_id, handler),
                INDEX idx_processed_at (processed_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE dead_letter_messages (
                id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
                message_id CHAR(36) NOT NULL,
                queue_name VARCHAR(191) NOT NULL,
                message_type VARCHAR(191) NOT NULL,
                schema_version INT UNSIGNED NOT NULL,
                correlation_id CHAR(36) DEFAULT NULL,
                envelope JSON NOT NULL,
                headers JSON NOT NULL,
                attempts INT UNSIGNED NOT NULL,
                failure_class VARCHAR(32) NOT NULL,
                error LONGTEXT DEFAULT NULL,
                first_dead_at DATETIME(6) NOT NULL,
                last_dead_at DATETIME(6) NOT NULL,
                dead_letter_count INT UNSIGNED NOT NULL DEFAULT 1,
                status VARCHAR(24) NOT NULL,
                replayed_at DATETIME(6) DEFAULT NULL,
                last_dlq_event_id CHAR(36) DEFAULT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                UNIQUE INDEX uniq_dlq_message_id (message_id),
                INDEX idx_dlq_queue_status (queue_name, status),
                INDEX idx_dlq_last_dead_at (last_dead_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE operator_audit_log (
                id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
                action VARCHAR(64) NOT NULL,
                message_id CHAR(36) DEFAULT NULL,
                queue_name VARCHAR(191) DEFAULT NULL,
                actor VARCHAR(128) NOT NULL,
                details JSON DEFAULT NULL,
                created_at DATETIME(6) NOT NULL,
                INDEX idx_operator_audit_message (message_id),
                INDEX idx_operator_audit_created_at (created_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE operator_audit_log');
        $this->addSql('DROP TABLE dead_letter_messages');
        $this->addSql('DROP TABLE processed_messages');
        $this->addSql('DROP TABLE outbox_messages');
        $this->addSql('DROP TABLE examples');
    }
}
