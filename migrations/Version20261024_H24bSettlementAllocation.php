<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/** Add reviewed, signed partial settlement links between entries and bank rows. */
final class Version20261024_H24bSettlementAllocation extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add WEG scoped, reviewed partial settlement allocations';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public static function plannedSql(Schema $schema): array
    {
        foreach (['weg', 'user', 'accounting_entry', 'bank_transaction'] as $required) {
            if (!$schema->hasTable($required)) {
                throw new \UnexpectedValueException(\sprintf('Required %s table is missing', $required));
            }
        }
        if ($schema->hasTable('accounting_entry_payment_allocation')) {
            throw new \UnexpectedValueException('accounting_entry_payment_allocation already exists; inspect it before migration');
        }

        return [
            'CREATE TABLE accounting_entry_payment_allocation (id INT AUTO_INCREMENT NOT NULL, accounting_entry_id INT NOT NULL, bank_transaction_id INT NOT NULL, weg_id INT NOT NULL, bank_amount_minor_units BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, status VARCHAR(20) NOT NULL, revision INT NOT NULL, supersedes_id INT DEFAULT NULL, created_by_id INT NOT NULL, created_at DATETIME NOT NULL, reviewed_by_id INT DEFAULT NULL, reviewed_at DATETIME DEFAULT NULL, INDEX IDX_PAYMENT_ALLOCATION_WEG_STATUS (weg_id, status), INDEX IDX_PAYMENT_ALLOCATION_ENTRY_STATUS (accounting_entry_id, status), INDEX IDX_PAYMENT_ALLOCATION_TRANSACTION_STATUS (bank_transaction_id, status), INDEX IDX_PAYMENT_ALLOCATION_SUPERSEDES (supersedes_id), INDEX IDX_PAYMENT_ALLOCATION_AUTHOR (created_by_id), INDEX IDX_PAYMENT_ALLOCATION_REVIEWER (reviewed_by_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE accounting_entry_payment_allocation ADD CONSTRAINT FK_PAYMENT_ALLOCATION_ENTRY FOREIGN KEY (accounting_entry_id) REFERENCES accounting_entry (id) ON DELETE RESTRICT',
            'ALTER TABLE accounting_entry_payment_allocation ADD CONSTRAINT FK_PAYMENT_ALLOCATION_TRANSACTION FOREIGN KEY (bank_transaction_id) REFERENCES bank_transaction (id) ON DELETE RESTRICT',
            'ALTER TABLE accounting_entry_payment_allocation ADD CONSTRAINT FK_PAYMENT_ALLOCATION_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE RESTRICT',
            'ALTER TABLE accounting_entry_payment_allocation ADD CONSTRAINT FK_PAYMENT_ALLOCATION_SUPERSEDES FOREIGN KEY (supersedes_id) REFERENCES accounting_entry_payment_allocation (id) ON DELETE RESTRICT',
            'ALTER TABLE accounting_entry_payment_allocation ADD CONSTRAINT FK_PAYMENT_ALLOCATION_AUTHOR FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE RESTRICT',
            'ALTER TABLE accounting_entry_payment_allocation ADD CONSTRAINT FK_PAYMENT_ALLOCATION_REVIEWER FOREIGN KEY (reviewed_by_id) REFERENCES user (id) ON DELETE RESTRICT',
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
        throw new IrreversibleMigration('Reviewed settlement history must not be deleted by rollback');
    }
}
