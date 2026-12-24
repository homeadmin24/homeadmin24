<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/** Persist audited period lifecycle transitions without changing legacy records. */
final class Version20261018_H21bAccountingPeriodStatusChange extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add audited accounting period status changes';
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
        if (!$schema->hasTable('accounting_period') || !$schema->hasTable('user')) {
            throw new \UnexpectedValueException('Required accounting_period and user tables are missing');
        }
        if ($schema->hasTable('accounting_period_status_change')) {
            throw new \UnexpectedValueException('accounting_period_status_change already exists; inspect it before migration');
        }

        return [
            'CREATE TABLE accounting_period_status_change (id INT AUTO_INCREMENT NOT NULL, accounting_period_id INT NOT NULL, actor_id INT NOT NULL, from_status VARCHAR(20) NOT NULL, to_status VARCHAR(20) NOT NULL, changed_at DATETIME NOT NULL, reason VARCHAR(1000) NOT NULL, INDEX IDX_PERIOD_STATUS_CHANGE_PERIOD_TIME (accounting_period_id, changed_at), INDEX IDX_PERIOD_STATUS_CHANGE_ACTOR (actor_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE accounting_period_status_change ADD CONSTRAINT FK_PERIOD_STATUS_CHANGE_PERIOD FOREIGN KEY (accounting_period_id) REFERENCES accounting_period (id) ON DELETE CASCADE',
            'ALTER TABLE accounting_period_status_change ADD CONSTRAINT FK_PERIOD_STATUS_CHANGE_ACTOR FOREIGN KEY (actor_id) REFERENCES user (id) ON DELETE RESTRICT',
        ];
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Accounting period status audit must be reviewed before rollback');
    }
}
