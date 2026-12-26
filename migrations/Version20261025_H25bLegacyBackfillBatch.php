<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/** Add durable, resumable backfill batch and item progress records. */
final class Version20261025_H25bLegacyBackfillBatch extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add resumable legacy backfill batch progress without changing legacy rows';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public static function plannedSql(Schema $schema): array
    {
        foreach (['weg', 'accounting_period', 'user'] as $required) {
            if (!$schema->hasTable($required)) {
                throw new \UnexpectedValueException(\sprintf('Required %s table is missing', $required));
            }
        }
        foreach (['legacy_backfill_batch', 'legacy_backfill_batch_item'] as $target) {
            if ($schema->hasTable($target)) {
                throw new \UnexpectedValueException(\sprintf('%s already exists; inspect it before migration', $target));
            }
        }

        return [
            'CREATE TABLE legacy_backfill_batch (id INT AUTO_INCREMENT NOT NULL, batch_uuid VARCHAR(32) NOT NULL, weg_id INT NOT NULL, accounting_period_id INT NOT NULL, plan_sha256 VARCHAR(64) NOT NULL, mapping_version VARCHAR(64) NOT NULL, status VARCHAR(20) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, approved_by_id INT NOT NULL, INDEX IDX_BACKFILL_BATCH_STATUS (weg_id, status, created_at), UNIQUE INDEX UNIQ_BACKFILL_BATCH_UUID (batch_uuid), UNIQUE INDEX UNIQ_BACKFILL_BATCH_PLAN (weg_id, accounting_period_id, plan_sha256), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE legacy_backfill_batch ADD CONSTRAINT FK_BACKFILL_BATCH_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE RESTRICT',
            'ALTER TABLE legacy_backfill_batch ADD CONSTRAINT FK_BACKFILL_BATCH_PERIOD FOREIGN KEY (accounting_period_id) REFERENCES accounting_period (id) ON DELETE RESTRICT',
            'ALTER TABLE legacy_backfill_batch ADD CONSTRAINT FK_BACKFILL_BATCH_APPROVER FOREIGN KEY (approved_by_id) REFERENCES user (id) ON DELETE RESTRICT',
            'CREATE TABLE legacy_backfill_batch_item (id INT AUTO_INCREMENT NOT NULL, batch_id INT NOT NULL, source_type VARCHAR(20) NOT NULL, source_id INT NOT NULL, source_sha256 VARCHAR(64) NOT NULL, operation_sha256 VARCHAR(64) NOT NULL, status VARCHAR(20) NOT NULL, target_entity VARCHAR(40) DEFAULT NULL, target_id INT DEFAULT NULL, reason_code VARCHAR(80) DEFAULT NULL, attempts INT NOT NULL, created_at DATETIME NOT NULL, processed_at DATETIME DEFAULT NULL, INDEX IDX_BACKFILL_ITEM_STATUS (batch_id, status, id), UNIQUE INDEX UNIQ_BACKFILL_ITEM_SOURCE (batch_id, source_type, source_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE legacy_backfill_batch_item ADD CONSTRAINT FK_BACKFILL_ITEM_BATCH FOREIGN KEY (batch_id) REFERENCES legacy_backfill_batch (id) ON DELETE CASCADE',
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::plannedSql($schema) as $statement) {
            $this->addSql($statement);
        }
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Backfill audit and resume records must not be dropped on rollback');
    }
}
