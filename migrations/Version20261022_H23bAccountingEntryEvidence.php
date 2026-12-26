<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/** Add immutable evidence references and explicit accounting-entry field links. */
final class Version20261022_H23bAccountingEntryEvidence extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add WEG-scoped evidence references and accounting entry field links';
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
        foreach (['weg', 'user', 'document_version', 'accounting_entry'] as $requiredTable) {
            if (!$schema->hasTable($requiredTable)) {
                throw new \UnexpectedValueException(\sprintf('Required %s table is missing', $requiredTable));
            }
        }
        foreach (['evidence_reference', 'accounting_entry_evidence'] as $targetTable) {
            if ($schema->hasTable($targetTable)) {
                throw new \UnexpectedValueException(\sprintf('%s already exists; inspect it before migration', $targetTable));
            }
        }

        return [
            'CREATE TABLE evidence_reference (id INT AUTO_INCREMENT NOT NULL, weg_id INT NOT NULL, source_type VARCHAR(30) NOT NULL, document_version_id INT DEFAULT NULL, locator VARCHAR(500) DEFAULT NULL, extracted_value LONGTEXT DEFAULT NULL, extraction_method VARCHAR(80) DEFAULT NULL, method_version VARCHAR(80) DEFAULT NULL, confidence_basis_points SMALLINT DEFAULT NULL, source_sha256 CHAR(64) DEFAULT NULL, absence_reason VARCHAR(500) DEFAULT NULL, created_by_id INT NOT NULL, created_at DATETIME NOT NULL, INDEX IDX_EVIDENCE_REFERENCE_WEG_SOURCE (weg_id, source_type), INDEX IDX_EVIDENCE_REFERENCE_DOCUMENT (document_version_id), INDEX IDX_EVIDENCE_REFERENCE_AUTHOR (created_by_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE evidence_reference ADD CONSTRAINT FK_EVIDENCE_REFERENCE_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE RESTRICT',
            'ALTER TABLE evidence_reference ADD CONSTRAINT FK_EVIDENCE_REFERENCE_DOCUMENT FOREIGN KEY (document_version_id) REFERENCES document_version (id) ON DELETE RESTRICT',
            'ALTER TABLE evidence_reference ADD CONSTRAINT FK_EVIDENCE_REFERENCE_AUTHOR FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE RESTRICT',
            'CREATE TABLE accounting_entry_evidence (id INT AUTO_INCREMENT NOT NULL, accounting_entry_id INT NOT NULL, evidence_reference_id INT NOT NULL, weg_id INT NOT NULL, field_key VARCHAR(40) NOT NULL, created_at DATETIME NOT NULL, INDEX IDX_ACCOUNTING_ENTRY_EVIDENCE_WEG_FIELD (weg_id, field_key), INDEX IDX_ACCOUNTING_ENTRY_EVIDENCE_REFERENCE (evidence_reference_id), UNIQUE INDEX UNIQ_ACCOUNTING_ENTRY_EVIDENCE_FIELD_SOURCE (accounting_entry_id, field_key, evidence_reference_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE accounting_entry_evidence ADD CONSTRAINT FK_ACCOUNTING_ENTRY_EVIDENCE_ENTRY FOREIGN KEY (accounting_entry_id) REFERENCES accounting_entry (id) ON DELETE CASCADE',
            'ALTER TABLE accounting_entry_evidence ADD CONSTRAINT FK_ACCOUNTING_ENTRY_EVIDENCE_REFERENCE FOREIGN KEY (evidence_reference_id) REFERENCES evidence_reference (id) ON DELETE RESTRICT',
            'ALTER TABLE accounting_entry_evidence ADD CONSTRAINT FK_ACCOUNTING_ENTRY_EVIDENCE_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
        ];
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Accounting evidence provenance must be reviewed before rollback');
    }
}
