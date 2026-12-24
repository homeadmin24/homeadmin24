<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

final class Version20261015_B03WegMembership extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add explicit user-to-WEG membership and legacy tenant assignments without backfill';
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
        if ($schema->hasTable('weg_membership') || $schema->hasTable('legacy_weg_assignment')) {
            throw new \UnexpectedValueException('B0.3 table already exists; inspect before migrating');
        }

        return [
            'CREATE TABLE weg_membership (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, weg_id INT NOT NULL, roles JSON NOT NULL, active TINYINT(1) DEFAULT 1 NOT NULL, INDEX idx_weg_membership_weg_active (weg_id, active), UNIQUE INDEX uniq_weg_membership_user_weg (user_id, weg_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE weg_membership ADD CONSTRAINT FK_B03_MEMBERSHIP_USER FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE',
            'ALTER TABLE weg_membership ADD CONSTRAINT FK_B03_MEMBERSHIP_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
            'CREATE TABLE legacy_weg_assignment (id INT AUTO_INCREMENT NOT NULL, source_type VARCHAR(20) NOT NULL, source_id INT NOT NULL, weg_id INT NOT NULL, INDEX idx_legacy_weg_assignment_weg (weg_id, source_type), UNIQUE INDEX uniq_legacy_weg_source (source_type, source_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE legacy_weg_assignment ADD CONSTRAINT FK_B03_LEGACY_ASSIGNMENT_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
        ];
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Membership assignments must not be deleted by rollback');
    }
}
