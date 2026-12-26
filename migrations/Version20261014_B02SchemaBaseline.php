<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/** Add the confirmed ORM gaps without rebuilding or deleting legacy data. */
final class Version20261014_B02SchemaBaseline extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add missing allocation table and tenant column; widen nullable invoice information';
    }

    public function isTransactional(): bool
    {
        return false; // MySQL DDL commits implicitly.
    }

    public function up(Schema $schema): void
    {
        $statements = self::plannedSql($schema);
        if ($schema->hasTable('umlageschluessel_einheit')
            && \count(array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'ADD CONSTRAINT'))) > 0) {
            foreach (['umlageschluessel_id' => 'umlageschluessel', 'weg_einheit_id' => 'weg_einheit'] as $column => $target) {
                $orphans = $this->connection->fetchOne('SELECT COUNT(*) FROM umlageschluessel_einheit a LEFT JOIN ' . $target . ' t ON t.id = a.' . $column . ' WHERE t.id IS NULL');
                if (0 !== (int) $orphans) {
                    throw new \UnexpectedValueException('Allocation rows contain orphan references; manual review required');
                }
            }
        }
        foreach ($statements as $statement) {
            $this->addSql($statement);
        }
    }

    /** @return list<string> */
    public static function plannedSql(Schema $schema): array
    {
        if (!$schema->hasTable('rechnung') || !$schema->hasTable('weg_einheit')) {
            throw new \UnexpectedValueException('Required legacy tables are missing');
        }

        $information = $schema->getTable('rechnung')->getColumn('information');
        $informationType = $information->getTypeName();
        if (!\in_array($informationType, [Types::STRING, Types::TEXT], true)) {
            throw new \UnexpectedValueException('Unexpected rechnung.information type');
        }

        $einheit = $schema->getTable('weg_einheit');
        if ($einheit->hasColumn('mieter')) {
            $mieter = $einheit->getColumn('mieter');
            if (Types::STRING !== $mieter->getTypeName() || 255 !== $mieter->getLength() || $mieter->getNotnull()) {
                throw new \UnexpectedValueException('Unexpected weg_einheit.mieter shape');
            }
        }

        $missingForeignKeys = [];
        if ($schema->hasTable('umlageschluessel_einheit')) {
            $allocation = $schema->getTable('umlageschluessel_einheit');
            foreach (['id', 'umlageschluessel_id', 'weg_einheit_id', 'anteil'] as $column) {
                if (!$allocation->hasColumn($column)) {
                    throw new \UnexpectedValueException('Incomplete umlageschluessel_einheit table');
                }
            }
            if (Types::STRING !== $allocation->getColumn('anteil')->getTypeName()
                || 50 !== $allocation->getColumn('anteil')->getLength()
                || !$allocation->getColumn('anteil')->getNotnull()) {
                throw new \UnexpectedValueException('Unexpected umlageschluessel_einheit.anteil shape');
            }
            if (['id'] !== $allocation->getPrimaryKey()?->getColumns()) {
                throw new \UnexpectedValueException('Missing umlageschluessel_einheit primary key');
            }
            foreach (['umlageschluessel_id' => 'umlageschluessel', 'weg_einheit_id' => 'weg_einheit'] as $column => $target) {
                $indexed = false;
                foreach ($allocation->getIndexes() as $index) {
                    if ($column === ($index->getColumns()[0] ?? null)) {
                        $indexed = true;
                    }
                }
                $referenced = false;
                foreach ($allocation->getForeignKeys() as $foreignKey) {
                    if ([$column] === $foreignKey->getLocalColumns()
                        && $target === $foreignKey->getForeignTableName()
                        && ['id'] === $foreignKey->getForeignColumns()) {
                        $referenced = true;
                    }
                }
                if (!$indexed) {
                    throw new \UnexpectedValueException('Missing umlageschluessel_einheit index');
                }
                if (!$referenced) {
                    $missingForeignKeys[$column] = $target;
                }
            }
        }

        $statements = [];
        if (!$schema->hasTable('umlageschluessel_einheit')) {
            $statements[] = 'CREATE TABLE umlageschluessel_einheit (id INT AUTO_INCREMENT NOT NULL, umlageschluessel_id INT NOT NULL, weg_einheit_id INT NOT NULL, anteil VARCHAR(50) NOT NULL, INDEX idx_umlageschluessel (umlageschluessel_id), INDEX idx_weg_einheit (weg_einheit_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB';
            $statements[] = 'ALTER TABLE umlageschluessel_einheit ADD CONSTRAINT FK_35818ADA9AAC66A5 FOREIGN KEY (umlageschluessel_id) REFERENCES umlageschluessel (id)';
            $statements[] = 'ALTER TABLE umlageschluessel_einheit ADD CONSTRAINT FK_35818ADAF1394D96 FOREIGN KEY (weg_einheit_id) REFERENCES weg_einheit (id)';
        } else {
            foreach ($missingForeignKeys as $column => $target) {
                $constraint = 'umlageschluessel_id' === $column ? 'FK_35818ADA9AAC66A5' : 'FK_35818ADAF1394D96';
                $statements[] = 'ALTER TABLE umlageschluessel_einheit ADD CONSTRAINT ' . $constraint . ' FOREIGN KEY (' . $column . ') REFERENCES ' . $target . ' (id)';
            }
        }
        if (!$einheit->hasColumn('mieter')) {
            $statements[] = 'ALTER TABLE weg_einheit ADD mieter VARCHAR(255) DEFAULT NULL';
        }
        if (Types::TEXT !== $informationType || null !== $information->getLength() || $information->getNotnull()) {
            $statements[] = 'ALTER TABLE rechnung MODIFY information LONGTEXT DEFAULT NULL';
        }

        return $statements;
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('B0.2 preserves existing data; reverse with a reviewed compensating migration');
    }
}
