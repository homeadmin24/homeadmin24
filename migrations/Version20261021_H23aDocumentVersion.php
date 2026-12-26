<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/** Add immutable, tenant-bound document version metadata. */
final class Version20261021_H23aDocumentVersion extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add immutable tenant-scoped document versions';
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
        foreach (['dokument', 'weg', 'user'] as $requiredTable) {
            if (!$schema->hasTable($requiredTable)) {
                throw new \UnexpectedValueException(\sprintf('Required %s table is missing', $requiredTable));
            }
        }
        if ($schema->hasTable('document_version')) {
            throw new \UnexpectedValueException('document_version already exists; inspect it before migration');
        }

        return [
            'CREATE TABLE document_version (id INT AUTO_INCREMENT NOT NULL, document_id INT NOT NULL, weg_id INT NOT NULL, version INT NOT NULL, sha256 CHAR(64) NOT NULL, storage_key VARCHAR(500) NOT NULL, mime_type VARCHAR(100) NOT NULL, file_size BIGINT NOT NULL, created_at DATETIME NOT NULL, created_by_id INT NOT NULL, INDEX IDX_DOCUMENT_VERSION_WEG_DOCUMENT (weg_id, document_id), INDEX IDX_DOCUMENT_VERSION_AUTHOR (created_by_id), UNIQUE INDEX UNIQ_DOCUMENT_VERSION_NUMBER (document_id, version), UNIQUE INDEX UNIQ_DOCUMENT_VERSION_STORAGE_KEY (storage_key), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE document_version ADD CONSTRAINT FK_DOCUMENT_VERSION_DOCUMENT FOREIGN KEY (document_id) REFERENCES dokument (id) ON DELETE RESTRICT',
            'ALTER TABLE document_version ADD CONSTRAINT FK_DOCUMENT_VERSION_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE RESTRICT',
            'ALTER TABLE document_version ADD CONSTRAINT FK_DOCUMENT_VERSION_AUTHOR FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE RESTRICT',
        ];
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Document versions and their provenance must be reviewed before rollback');
    }
}
