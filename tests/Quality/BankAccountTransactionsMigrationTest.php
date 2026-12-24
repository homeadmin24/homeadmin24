<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261023_H24aBankAccountTransactions;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261023_H24aBankAccountTransactions.php';

final class BankAccountTransactionsMigrationTest extends TestCase
{
    public function testMigrationAddsOnlyTwoAdditiveTablesAndExplicitImportIdentity(): void
    {
        $schema = Schema::editor();
        foreach (['weg', 'user', 'evidence_reference', 'zahlung'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }

        $snapshot = $schema->create();
        $sql = Version20261023_H24aBankAccountTransactions::plannedSql($snapshot);

        self::assertCount(8, $sql);
        self::assertStringContainsString('UNIQ_BANK_TRANSACTION_IMPORT_ROW', $sql[3]);
        self::assertStringContainsString('amount_minor_units BIGINT NOT NULL', $sql[3]);
        self::assertStringContainsString('bank_reference VARCHAR(255) DEFAULT NULL', $sql[3]);
        self::assertTrue($snapshot->hasTable('zahlung'));
        self::assertFalse($snapshot->hasTable('bank_transaction'));
        self::assertStringNotContainsString('UPDATE ', implode(' ', $sql));
        self::assertStringNotContainsString('DROP ', implode(' ', $sql));
    }

    public function testMissingPrerequisitesAndExistingTargetsAreRejected(): void
    {
        try {
            Version20261023_H24aBankAccountTransactions::plannedSql(new Schema());
            self::fail('Missing prerequisites must be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame('Required weg table is missing', $exception->getMessage());
        }

        $schema = Schema::editor();
        foreach (['weg', 'user', 'evidence_reference', 'zahlung', 'bank_account'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }
        $this->expectException(\UnexpectedValueException::class);
        Version20261023_H24aBankAccountTransactions::plannedSql($schema->create());
    }

    public function testRollbackIsRefused(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261023_H24aBankAccountTransactions($connection, new \Psr\Log\NullLogger()))->down(new Schema());
    }
}
