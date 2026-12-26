<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

final class Version20261015_B03WegWirtschaftsplan extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add explicitly WEG-bound economic plans without assigning historical global plans';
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
        if ($schema->hasTable('weg_wirtschaftsplan_config')) {
            throw new \UnexpectedValueException('WEG economic plan table already exists; inspect before migrating');
        }

        return [
            'CREATE TABLE weg_wirtschaftsplan_config (id INT AUTO_INCREMENT NOT NULL, weg_id INT NOT NULL, year INT NOT NULL, data JSON NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, INDEX IDX_B03_PLAN_WEG (weg_id), UNIQUE INDEX uniq_weg_wirtschaftsplan_year (weg_id, year), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE weg_wirtschaftsplan_config ADD CONSTRAINT FK_B03_PLAN_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
        ];
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('WEG economic plans must not be deleted by rollback');
    }
}
