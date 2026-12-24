<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261014_B02SchemaBaseline;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261014_B02SchemaBaseline.php';

final class SchemaBaselineMigrationTest extends TestCase
{
    public function testHistoricalShapePlansOnlyRequiredAdditionsAndWidening(): void
    {
        $sql = Version20261014_B02SchemaBaseline::plannedSql(self::schema(false));
        self::assertCount(5, $sql);
        self::assertStringStartsWith('CREATE TABLE umlageschluessel_einheit', $sql[0]);
        self::assertContains('ALTER TABLE weg_einheit ADD mieter VARCHAR(255) DEFAULT NULL', $sql);
        self::assertContains('ALTER TABLE rechnung MODIFY information LONGTEXT DEFAULT NULL', $sql);
        self::assertStringNotContainsString('DROP TABLE', implode(' ', $sql));
    }

    public function testAlreadyUpdatedShapeNeedsNoSql(): void
    {
        self::assertSame([], Version20261014_B02SchemaBaseline::plannedSql(self::schema(true)));
    }

    public function testNullableShortTextIsWidened(): void
    {
        $schema = self::schema(true);
        $schema->getTable('rechnung')->getColumn('information')->setLength(65535);

        self::assertSame(
            ['ALTER TABLE rechnung MODIFY information LONGTEXT DEFAULT NULL'],
            Version20261014_B02SchemaBaseline::plannedSql($schema),
        );
    }

    public function testIncompleteExistingAllocationTableBlocksBeforeSql(): void
    {
        $schema = self::schema(false);
        $schema->createTable('umlageschluessel_einheit')->addColumn('id', 'integer');
        $this->expectException(\UnexpectedValueException::class);
        Version20261014_B02SchemaBaseline::plannedSql($schema);
    }

    public function testExistingAllocationWithoutForeignKeysPlansOnlyMissingConstraints(): void
    {
        $schema = self::schema(true);
        foreach ($schema->getTable('umlageschluessel_einheit')->getForeignKeys() as $foreignKey) {
            $schema->getTable('umlageschluessel_einheit')->removeForeignKey($foreignKey->getName());
        }
        $sql = Version20261014_B02SchemaBaseline::plannedSql($schema);
        self::assertCount(2, $sql);
        self::assertStringContainsString('FOREIGN KEY (umlageschluessel_id)', $sql[0]);
        self::assertStringContainsString('FOREIGN KEY (weg_einheit_id)', $sql[1]);
    }

    private static function schema(bool $updated): Schema
    {
        $schema = new Schema();
        $schema->createTable('rechnung')->addColumn('information', $updated ? 'text' : 'string', ['length' => $updated ? null : 255, 'notnull' => !$updated]);
        $einheit = $schema->createTable('weg_einheit');
        if ($updated) {
            $einheit->addColumn('mieter', 'string', ['length' => 255, 'notnull' => false]);
            $allocation = $schema->createTable('umlageschluessel_einheit');
            $allocation->addColumn('id', 'integer');
            $allocation->addColumn('umlageschluessel_id', 'integer');
            $allocation->addColumn('weg_einheit_id', 'integer');
            $allocation->addColumn('anteil', 'string', ['length' => 50]);
            $allocation->setPrimaryKey(['id']);
            $allocation->addIndex(['umlageschluessel_id']);
            $allocation->addIndex(['weg_einheit_id']);
            $allocation->addForeignKeyConstraint('umlageschluessel', ['umlageschluessel_id'], ['id']);
            $allocation->addForeignKeyConstraint('weg_einheit', ['weg_einheit_id'], ['id']);
        }

        return $schema;
    }
}
