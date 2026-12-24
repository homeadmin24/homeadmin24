<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class OfflineMigrationInventoryTest extends TestCase
{
    public function testInventoryIsDeterministicWithoutApplicationEnvironmentOrDatabase(): void
    {
        $first = $this->runInventory();
        $second = $this->runInventory();
        $this->assertSame($first, $second);
        $inventory = json_decode($first, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('offline_queue_only', $inventory['mode']);
        $this->assertSame('denied_by_driver', $inventory['database_access']);
        $this->assertFalse($inventory['connected']);
        $this->assertCount(12, $inventory['migrations']);
        $this->assertCount(19, $inventory['orm_tables']);
        $this->assertSame([], $inventory['mapping_errors']);
        $this->assertContains('mieter', $inventory['orm_tables']['weg_einheit']);
        $this->assertContains('information', $inventory['orm_tables']['rechnung']);
        $this->assertArrayHasKey('umlageschluessel_einheit', $inventory['orm_tables']);
        $this->assertNotEmpty($inventory['orm_create_sql']);
    }

    public function testGuardRejectsActualConnectionAttempt(): void
    {
        $this->assertSame("Offline migration inventory cannot connect to a database\n", $this->runInventory(['--verify-connection-denial']));
    }

    /**
     * @param list<string> $arguments
     */
    private function runInventory(array $arguments = []): string
    {
        $root = \dirname(__DIR__, 2);
        $process = new Process([\PHP_BINARY, $root . '/tools/diagnostics/migration-inventory.php', ...$arguments], $root, [
            'DATABASE_URL' => 'synthetic-invalid-do-not-connect',
            'APP_ENV' => 'synthetic-no-kernel',
        ]);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return $process->getOutput();
    }
}
