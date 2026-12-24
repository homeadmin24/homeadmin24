<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

final class Version20261115_H26HgaInputSnapshot extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add immutable HGA input snapshots with explicit source provenance';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    /** @return list<string> */
    public static function plannedSql(Schema $schema): array
    {
        foreach (['weg', 'accounting_period', 'user'] as $required) {
            if (!$schema->hasTable($required)) {
                throw new \UnexpectedValueException('Required snapshot parent table is missing: ' . $required);
            }
        }
        if ($schema->hasTable('accounting_hga_input_snapshot')) {
            throw new \UnexpectedValueException('HGA snapshot table already exists; inspect it before migration.');
        }

        return [
            'CREATE TABLE accounting_hga_input_snapshot (id INT AUTO_INCREMENT NOT NULL, weg_id INT NOT NULL, accounting_period_id INT NOT NULL, schema_version VARCHAR(40) NOT NULL, payload_json LONGTEXT NOT NULL, provenance_json LONGTEXT NOT NULL, review_status VARCHAR(20) NOT NULL, sha256 CHAR(64) NOT NULL, created_by_id INT NOT NULL, created_at DATETIME NOT NULL, INDEX IDX_HGA_INPUT_WEG_PERIOD (weg_id, accounting_period_id), INDEX IDX_HGA_INPUT_PERIOD (accounting_period_id), INDEX IDX_HGA_INPUT_CREATOR (created_by_id), UNIQUE INDEX UNIQ_HGA_INPUT_PERIOD_HASH (accounting_period_id, sha256), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE accounting_hga_input_snapshot ADD CONSTRAINT FK_HGA_INPUT_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE RESTRICT',
            'ALTER TABLE accounting_hga_input_snapshot ADD CONSTRAINT FK_HGA_INPUT_PERIOD FOREIGN KEY (accounting_period_id) REFERENCES accounting_period (id) ON DELETE RESTRICT',
            'ALTER TABLE accounting_hga_input_snapshot ADD CONSTRAINT FK_HGA_INPUT_CREATOR FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE RESTRICT',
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
        throw new IrreversibleMigration('Historical HGA input snapshots must be retained.');
    }
}
