<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/** Add canonical accounting entries and immutable revision snapshots. */
final class Version20261019_H22aAccountingEntry extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add canonical accounting entries with review revisions';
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
        foreach (['weg', 'accounting_period', 'user', 'dienstleister'] as $requiredTable) {
            if (!$schema->hasTable($requiredTable)) {
                throw new \UnexpectedValueException(\sprintf('Required %s table is missing', $requiredTable));
            }
        }
        if ($schema->hasTable('accounting_entry') || $schema->hasTable('accounting_entry_revision')) {
            throw new \UnexpectedValueException('Accounting entry target already exists; inspect it before migration');
        }

        return [
            'CREATE TABLE accounting_entry (id INT AUTO_INCREMENT NOT NULL, weg_id INT NOT NULL, accounting_period_id INT NOT NULL, amount_minor_units BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, category VARCHAR(30) NOT NULL, entry_type VARCHAR(30) NOT NULL, booking_date DATE NOT NULL, service_start DATE DEFAULT NULL, service_end DATE DEFAULT NULL, dienstleister_id INT DEFAULT NULL, source_type VARCHAR(40) NOT NULL, confidence_basis_points SMALLINT DEFAULT NULL, review_status VARCHAR(20) NOT NULL, revision INT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, INDEX IDX_ACCOUNTING_ENTRY_WEG_PERIOD_REVIEW (weg_id, accounting_period_id, review_status), INDEX IDX_ACCOUNTING_ENTRY_PERIOD_DATE (accounting_period_id, booking_date), INDEX IDX_ACCOUNTING_ENTRY_DIENSTLEISTER (dienstleister_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE accounting_entry ADD CONSTRAINT FK_ACCOUNTING_ENTRY_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
            'ALTER TABLE accounting_entry ADD CONSTRAINT FK_ACCOUNTING_ENTRY_PERIOD FOREIGN KEY (accounting_period_id) REFERENCES accounting_period (id) ON DELETE RESTRICT',
            'ALTER TABLE accounting_entry ADD CONSTRAINT FK_ACCOUNTING_ENTRY_DIENSTLEISTER FOREIGN KEY (dienstleister_id) REFERENCES dienstleister (id) ON DELETE SET NULL',
            'CREATE TABLE accounting_entry_revision (id INT AUTO_INCREMENT NOT NULL, accounting_entry_id INT NOT NULL, revision INT NOT NULL, snapshot JSON NOT NULL, author_id INT NOT NULL, created_at DATETIME NOT NULL, reason VARCHAR(1000) NOT NULL, INDEX IDX_ACCOUNTING_ENTRY_REVISION_AUTHOR (author_id), UNIQUE INDEX UNIQ_ACCOUNTING_ENTRY_REVISION_NUMBER (accounting_entry_id, revision), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE accounting_entry_revision ADD CONSTRAINT FK_ACCOUNTING_ENTRY_REVISION_ENTRY FOREIGN KEY (accounting_entry_id) REFERENCES accounting_entry (id) ON DELETE CASCADE',
            'ALTER TABLE accounting_entry_revision ADD CONSTRAINT FK_ACCOUNTING_ENTRY_REVISION_AUTHOR FOREIGN KEY (author_id) REFERENCES user (id) ON DELETE RESTRICT',
        ];
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Accounting entry revisions must be reviewed before rollback');
    }
}
