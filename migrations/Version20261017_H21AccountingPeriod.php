<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/** Add the first canonical accounting period table without touching legacy year data. */
final class Version20261017_H21AccountingPeriod extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add tenant-bound canonical accounting periods';
    }

    public function isTransactional(): bool
    {
        return false; // MySQL DDL commits implicitly.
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
        if (!$schema->hasTable('weg')) {
            throw new \UnexpectedValueException('Required WEG table is missing');
        }
        if ($schema->hasTable('accounting_period')) {
            throw new \UnexpectedValueException('accounting_period already exists; inspect it before migration');
        }

        return [
            'CREATE TABLE accounting_period (id INT AUTO_INCREMENT NOT NULL, weg_id INT NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, status VARCHAR(20) NOT NULL, locked_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, revision INT NOT NULL, INDEX IDX_ACCOUNTING_PERIOD_WEG_STATUS_START (weg_id, status, start_date), UNIQUE INDEX UNIQ_ACCOUNTING_PERIOD_WEG_RANGE (weg_id, start_date, end_date), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE accounting_period ADD CONSTRAINT FK_ACCOUNTING_PERIOD_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
        ];
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Accounting period data must be reviewed before rollback');
    }
}
