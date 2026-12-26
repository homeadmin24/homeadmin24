<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/** Add explicit invoice links and tenant-scoped legacy source identities. */
final class Version20261020_H22bAccountingSourceLinks extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add accounting entry invoice links and legacy source mappings';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        foreach (self::plannedSql($schema) as $statement) {
            $this->addSql($statement);
        }
    }

    /** @return list<string> */
    public static function plannedSql(Schema $schema): array
    {
        foreach (['accounting_entry', 'rechnung', 'weg', 'user', 'legacy_weg_assignment'] as $requiredTable) {
            if (!$schema->hasTable($requiredTable)) {
                throw new \UnexpectedValueException(\sprintf('Required %s table is missing', $requiredTable));
            }
        }
        foreach (['accounting_entry_invoice_link', 'legacy_source_mapping'] as $targetTable) {
            if ($schema->hasTable($targetTable)) {
                throw new \UnexpectedValueException(\sprintf('%s already exists; inspect it before migration', $targetTable));
            }
        }

        return [
            'CREATE TABLE accounting_entry_invoice_link (id INT AUTO_INCREMENT NOT NULL, accounting_entry_id INT NOT NULL, weg_id INT NOT NULL, rechnung_id INT NOT NULL, role VARCHAR(30) NOT NULL, position_key VARCHAR(80) NOT NULL, allocated_amount_minor_units BIGINT DEFAULT NULL, created_at DATETIME NOT NULL, INDEX IDX_ACCOUNTING_INVOICE_LINK_ENTRY (accounting_entry_id), INDEX IDX_ACCOUNTING_INVOICE_LINK_WEG (weg_id, rechnung_id), UNIQUE INDEX UNIQ_ACCOUNTING_INVOICE_POSITION (rechnung_id, position_key), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE accounting_entry_invoice_link ADD CONSTRAINT FK_ACCOUNTING_INVOICE_LINK_ENTRY FOREIGN KEY (accounting_entry_id) REFERENCES accounting_entry (id) ON DELETE CASCADE',
            'ALTER TABLE accounting_entry_invoice_link ADD CONSTRAINT FK_ACCOUNTING_INVOICE_LINK_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
            'ALTER TABLE accounting_entry_invoice_link ADD CONSTRAINT FK_ACCOUNTING_INVOICE_LINK_RECHNUNG FOREIGN KEY (rechnung_id) REFERENCES rechnung (id) ON DELETE RESTRICT',
            'CREATE TABLE legacy_source_mapping (id INT AUTO_INCREMENT NOT NULL, source_type VARCHAR(20) NOT NULL, source_id INT NOT NULL, source_version VARCHAR(128) NOT NULL, weg_id INT NOT NULL, accounting_entry_id INT NOT NULL, target_role VARCHAR(30) NOT NULL, target_key VARCHAR(80) NOT NULL, mapped_by_id INT NOT NULL, mapped_at DATETIME NOT NULL, INDEX IDX_LEGACY_SOURCE_MAPPING_ENTRY (accounting_entry_id), UNIQUE INDEX UNIQ_LEGACY_SOURCE_TARGET (source_type, source_id, source_version, weg_id, target_role, target_key), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE legacy_source_mapping ADD CONSTRAINT FK_LEGACY_SOURCE_MAPPING_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
            'ALTER TABLE legacy_source_mapping ADD CONSTRAINT FK_LEGACY_SOURCE_MAPPING_ENTRY FOREIGN KEY (accounting_entry_id) REFERENCES accounting_entry (id) ON DELETE CASCADE',
            'ALTER TABLE legacy_source_mapping ADD CONSTRAINT FK_LEGACY_SOURCE_MAPPING_USER FOREIGN KEY (mapped_by_id) REFERENCES user (id) ON DELETE RESTRICT',
        ];
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Accounting source mappings must be reviewed before rollback');
    }
}
