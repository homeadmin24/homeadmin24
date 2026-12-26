<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

final class Version20261225_KostenkontoVorschlag extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add reviewable AI suggestions for payment cost accounts; existing payments stay unchanged';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    /** @return list<string> */
    public static function plannedSql(Schema $schema): array
    {
        foreach (['zahlung', 'kostenkonto', 'user'] as $required) {
            if (!$schema->hasTable($required)) {
                throw new \UnexpectedValueException('Required suggestion parent table is missing: ' . $required);
            }
        }
        if ($schema->hasTable('kostenkonto_vorschlag')) {
            throw new \UnexpectedValueException('Suggestion table already exists; inspect it before migration.');
        }

        return [
            'CREATE TABLE kostenkonto_vorschlag (id INT AUTO_INCREMENT NOT NULL, zahlung_id INT NOT NULL, kostenkonto_id INT NOT NULL, confidence NUMERIC(3, 2) NOT NULL, reasoning LONGTEXT NOT NULL, status VARCHAR(20) NOT NULL, created_at DATETIME NOT NULL, decided_by_id INT DEFAULT NULL, decided_at DATETIME DEFAULT NULL, INDEX IDX_KONTO_VORSCHLAG_ZAHLUNG (zahlung_id, status), INDEX IDX_KONTO_VORSCHLAG_KONTO (kostenkonto_id), INDEX IDX_KONTO_VORSCHLAG_USER (decided_by_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE kostenkonto_vorschlag ADD CONSTRAINT FK_KONTO_VORSCHLAG_ZAHLUNG FOREIGN KEY (zahlung_id) REFERENCES zahlung (id) ON DELETE CASCADE',
            'ALTER TABLE kostenkonto_vorschlag ADD CONSTRAINT FK_KONTO_VORSCHLAG_KONTO FOREIGN KEY (kostenkonto_id) REFERENCES kostenkonto (id)',
            'ALTER TABLE kostenkonto_vorschlag ADD CONSTRAINT FK_KONTO_VORSCHLAG_USER FOREIGN KEY (decided_by_id) REFERENCES user (id)',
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
        throw new IrreversibleMigration('Review decisions on AI suggestions must be retained.');
    }
}
