<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261021_H23aDocumentVersion;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261021_H23aDocumentVersion.php';

final class DocumentVersionMigrationTest extends TestCase
{
    public function testDocumentVersionMigrationIsAdditiveAndRestrictsProvenanceDeletion(): void
    {
        $schema = Schema::editor();
        foreach (['dokument', 'weg', 'user'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }
        $snapshot = $schema->create();
        $sql = Version20261021_H23aDocumentVersion::plannedSql($snapshot);

        self::assertCount(4, $sql);
        self::assertStringContainsString('UNIQ_DOCUMENT_VERSION_NUMBER', $sql[0]);
        self::assertStringContainsString('ON DELETE RESTRICT', $sql[1]);
        self::assertStringContainsString('ON DELETE RESTRICT', $sql[2]);
        self::assertFalse($snapshot->hasTable('document_version'));
        self::assertStringNotContainsString('UPDATE ', implode(' ', $sql));
        self::assertStringNotContainsString('DROP ', implode(' ', $sql));
    }

    public function testMissingPrerequisiteAndExistingTargetAreRejected(): void
    {
        try {
            Version20261021_H23aDocumentVersion::plannedSql(new Schema());
            self::fail('Missing document prerequisite must be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame('Required dokument table is missing', $exception->getMessage());
        }
        $schema = Schema::editor();
        foreach (['dokument', 'weg', 'user', 'document_version'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }
        $this->expectException(\UnexpectedValueException::class);
        Version20261021_H23aDocumentVersion::plannedSql($schema->create());
    }

    public function testRollbackIsRefused(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261021_H23aDocumentVersion($connection, new \Psr\Log\NullLogger()))->down(new Schema());
    }
}
