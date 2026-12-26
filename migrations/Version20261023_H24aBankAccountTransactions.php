<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/** Preserve imported bank rows with WEG scoped account and source identity. */
final class Version20261023_H24aBankAccountTransactions extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add WEG scoped bank accounts and immutable imported bank transactions';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public static function plannedSql(Schema $schema): array
    {
        foreach (['weg', 'user', 'evidence_reference', 'zahlung'] as $required) {
            if (!$schema->hasTable($required)) {
                throw new \UnexpectedValueException(\sprintf('Required %s table is missing', $required));
            }
        }
        foreach (['bank_account', 'bank_transaction'] as $target) {
            if ($schema->hasTable($target)) {
                throw new \UnexpectedValueException(\sprintf('%s already exists; inspect it before migration', $target));
            }
        }

        return [
            'CREATE TABLE bank_account (id INT AUTO_INCREMENT NOT NULL, weg_id INT NOT NULL, account_type VARCHAR(20) NOT NULL, account_identity_hash CHAR(64) NOT NULL, label VARCHAR(100) DEFAULT NULL, created_at DATETIME NOT NULL, created_by_id INT NOT NULL, INDEX IDX_BANK_ACCOUNT_AUTHOR (created_by_id), UNIQUE INDEX UNIQ_BANK_ACCOUNT_WEG_IDENTITY (weg_id, account_identity_hash), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE bank_account ADD CONSTRAINT FK_BANK_ACCOUNT_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE RESTRICT',
            'ALTER TABLE bank_account ADD CONSTRAINT FK_BANK_ACCOUNT_AUTHOR FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE RESTRICT',
            'CREATE TABLE bank_transaction (id INT AUTO_INCREMENT NOT NULL, bank_account_id INT NOT NULL, source_type VARCHAR(20) NOT NULL, source_sha256 CHAR(64) NOT NULL, source_row_key VARCHAR(100) NOT NULL, amount_minor_units BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, booking_date DATE NOT NULL, value_date DATE DEFAULT NULL, bank_reference VARCHAR(255) DEFAULT NULL, counterparty_name VARCHAR(255) DEFAULT NULL, remittance_information LONGTEXT DEFAULT NULL, evidence_reference_id INT DEFAULT NULL, legacy_payment_id INT DEFAULT NULL, created_at DATETIME NOT NULL, created_by_id INT NOT NULL, INDEX IDX_BANK_TRANSACTION_ACCOUNT_DATE (bank_account_id, booking_date), INDEX IDX_BANK_TRANSACTION_LEGACY_PAYMENT (legacy_payment_id), INDEX IDX_BANK_TRANSACTION_EVIDENCE (evidence_reference_id), INDEX IDX_BANK_TRANSACTION_AUTHOR (created_by_id), UNIQUE INDEX UNIQ_BANK_TRANSACTION_IMPORT_ROW (bank_account_id, source_type, source_sha256, source_row_key), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE bank_transaction ADD CONSTRAINT FK_BANK_TRANSACTION_ACCOUNT FOREIGN KEY (bank_account_id) REFERENCES bank_account (id) ON DELETE RESTRICT',
            'ALTER TABLE bank_transaction ADD CONSTRAINT FK_BANK_TRANSACTION_EVIDENCE FOREIGN KEY (evidence_reference_id) REFERENCES evidence_reference (id) ON DELETE RESTRICT',
            'ALTER TABLE bank_transaction ADD CONSTRAINT FK_BANK_TRANSACTION_LEGACY_PAYMENT FOREIGN KEY (legacy_payment_id) REFERENCES zahlung (id) ON DELETE RESTRICT',
            'ALTER TABLE bank_transaction ADD CONSTRAINT FK_BANK_TRANSACTION_AUTHOR FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE RESTRICT',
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
        throw new IrreversibleMigration('Imported bank transactions must not be deleted by rollback');
    }
}
