<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261022_H23bAccountingEntryEvidence;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261022_H23bAccountingEntryEvidence.php';

final class AccountingEntryEvidenceMigrationTest extends TestCase
{
    public function testEvidenceMigrationAddsFieldLinksAndRestrictsEvidenceDeletion(): void
    {
        $schema = Schema::editor();
        foreach (['weg', 'user', 'document_version', 'accounting_entry'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }
        $snapshot = $schema->create();
        $sql = Version20261022_H23bAccountingEntryEvidence::plannedSql($snapshot);

        self::assertCount(8, $sql);
        self::assertStringContainsString('UNIQ_ACCOUNTING_ENTRY_EVIDENCE_FIELD_SOURCE', $sql[4]);
        self::assertStringContainsString('extracted_value LONGTEXT DEFAULT NULL', $sql[0]);
        self::assertStringContainsString('ON DELETE RESTRICT', $sql[2]);
        self::assertStringContainsString('ON DELETE RESTRICT', $sql[6]);
        self::assertFalse($snapshot->hasTable('evidence_reference'));
        self::assertFalse($snapshot->hasTable('accounting_entry_evidence'));
        self::assertStringNotContainsString('UPDATE ', implode(' ', $sql));
        self::assertStringNotContainsString('DROP ', implode(' ', $sql));
    }

    public function testMissingPrerequisiteAndExistingTargetsAreRejected(): void
    {
        try {
            Version20261022_H23bAccountingEntryEvidence::plannedSql(new Schema());
            self::fail('Missing prerequisite must be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame('Required weg table is missing', $exception->getMessage());
        }

        $schema = Schema::editor();
        foreach (['weg', 'user', 'document_version', 'accounting_entry', 'evidence_reference'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }
        $this->expectException(\UnexpectedValueException::class);
        Version20261022_H23bAccountingEntryEvidence::plannedSql($schema->create());
    }

    public function testRollbackIsRefused(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261022_H23bAccountingEntryEvidence($connection, new \Psr\Log\NullLogger()))->down(new Schema());
    }
}
