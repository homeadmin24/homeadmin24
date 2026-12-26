<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261225_KostenkontoVorschlag;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261225_KostenkontoVorschlag.php';

final class KostenkontoVorschlagMigrationTest extends TestCase
{
    public function testMigrationOnlyAddsTheSuggestionTable(): void
    {
        $sql = Version20261225_KostenkontoVorschlag::plannedSql($this->schema(['zahlung', 'kostenkonto', 'user']));

        self::assertCount(4, $sql);
        self::assertStringStartsWith('CREATE TABLE kostenkonto_vorschlag ', $sql[0]);
        foreach (\array_slice($sql, 1) as $statement) {
            self::assertStringStartsWith('ALTER TABLE kostenkonto_vorschlag ADD CONSTRAINT ', $statement);
        }
    }

    public function testMissingParentTableBlocksBeforeSql(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Version20261225_KostenkontoVorschlag::plannedSql($this->schema(['zahlung', 'user']));
    }

    public function testExistingTableBlocksBeforeSql(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Version20261225_KostenkontoVorschlag::plannedSql($this->schema(['zahlung', 'kostenkonto', 'user', 'kostenkonto_vorschlag']));
    }

    public function testRollbackRefusesToDiscardReviewDecisions(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261225_KostenkontoVorschlag($connection, new NullLogger()))->down(new Schema());
    }

    /** @param list<string> $tables */
    private function schema(array $tables): Schema
    {
        $schema = new Schema();
        foreach ($tables as $table) {
            $schema->createTable($table)->addColumn('id', 'integer');
        }

        return $schema;
    }
}
