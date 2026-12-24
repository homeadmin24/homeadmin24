<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class MysqlMigrationProbeSafetyTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, int, bool, ?string}> */
    public static function replayScenarios(): iterable
    {
        yield 'success' => ['success', 'historical_replay_completed', 'owned_synthetic_schema_removed', 0, true, null];
        yield 'connection failed' => ['connect_failure', 'failed', 'no_schema_created', 1, false, 'connect'];
        yield 'creation failed' => ['create_failure', 'failed', 'no_schema_created', 1, false, 'create_schema'];
        yield 'marker failed' => ['guard_failure', 'failed', 'unguarded_schema_retained', 1, false, 'create_guard'];
        yield 'replay failed' => ['migration_failure', 'failed', 'owned_synthetic_schema_removed', 1, true, 'replay_migrations'];
        yield 'foreign owner' => ['ownership_mismatch', 'historical_replay_completed', 'failed_schema_retained', 1, false, null];
    }

    /** @dataProvider replayScenarios */
    public function testIsolatedReplayOwnershipAndCleanupOffline(string $scenario, string $status, string $cleanup, int $exit, bool $dropped, ?string $failedStage): void
    {
        $root = \dirname(__DIR__, 2);
        $directory = sys_get_temp_dir() . '/ha24-probe-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $docker = $directory . '/docker';
        $stateFile = $directory . '/state.json';
        try {
            // PATH contains only this owned fake executable; real Docker is unreachable.
            $fixture = file_get_contents($root . '/tests/fixtures/migration-probe/fake-docker.php');
            self::assertNotFalse($fixture);
            file_put_contents($docker, '#!' . \PHP_BINARY . "\n" . $fixture);
            chmod($docker, 0700);
            $process = new Process([\PHP_BINARY, $root . '/tools/diagnostics/mysql-migration-probe.php', '--allow-isolated-mysql-probe'], $root, [
                'PATH' => $directory,
                'HA24_FAKE_DOCKER_STATE' => $stateFile,
                'HA24_FAKE_DOCKER_SCENARIO' => $scenario,
                'DATABASE_URL' => 'invalid://must-not-be-used',
            ]);
            $process->setTimeout(180);
            $process->run();
            self::assertSame($exit, $process->getExitCode(), $process->getErrorOutput());
            $report = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
            $state = json_decode((string) file_get_contents($stateFile), true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame($status, $report['status']);
            self::assertSame($cleanup, $report['cleanup']);
            self::assertSame($failedStage, $report['failed_stage'] ?? null);
            self::assertMatchesRegularExpression('/^ha24_migration_probe_[a-f0-9]{16}$/D', $report['schema']);
            if ('connect_failure' === $scenario) {
                self::assertArrayNotHasKey('schema', $state);
                self::assertSame(['version'], $state['operations']);
            } else {
                self::assertSame($report['schema'], $state['schema']);
            }
            self::assertSame($dropped, \in_array('drop', $state['operations'], true));
            self::assertStringNotContainsString('SYNTHETIC_SENSITIVE_DIAGNOSTIC_DO_NOT_LOG', $process->getOutput());
            if ('historical_replay_completed' === $status) {
                self::assertCount(12, $report['replayed_migrations']);
                self::assertSame([], $report['historical_tables']);
                self::assertContains('weg_einheit.mieter', $report['missing_orm_columns']);
            }
        } finally {
            foreach ([$docker, $stateFile] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }

    public function testNoOptInMeansNoDatabaseOrDockerAccess(): void
    {
        $root = \dirname(__DIR__, 2);
        $process = new Process([\PHP_BINARY, $root . '/tools/diagnostics/mysql-migration-probe.php'], $root, ['PATH' => '/synthetic-no-docker']);
        $process->run();
        $this->assertSame(2, $process->getExitCode());
        $this->assertSame('', $process->getOutput());
        $this->assertSame("Requires --allow-isolated-mysql-probe; no database accessed.\n", $process->getErrorOutput());
    }

    public function testDedicatedCredentialStaysOutOfDockerArgumentsAndOutput(): void
    {
        $root = \dirname(__DIR__, 2);
        $directory = sys_get_temp_dir() . '/ha24-probe-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $docker = $directory . '/docker';
        $credentials = $directory . '/credentials.json';
        $stateFile = $directory . '/state.json';
        try {
            $fixture = file_get_contents($root . '/tests/fixtures/migration-probe/fake-docker.php');
            self::assertNotFalse($fixture);
            file_put_contents($docker, '#!' . \PHP_BINARY . "\n" . $fixture);
            chmod($docker, 0700);
            file_put_contents($credentials, json_encode([
                'user' => 'ha24_probe_1234abcd',
                'password' => str_repeat('a', 64),
            ], \JSON_THROW_ON_ERROR));
            chmod($credentials, 0600);

            $process = new Process([\PHP_BINARY, $root . '/tools/diagnostics/mysql-migration-probe.php', '--allow-isolated-mysql-probe'], $root, [
                'PATH' => $directory,
                'HA24_PROBE_CREDENTIAL_FILE' => $credentials,
                'HA24_FAKE_DOCKER_STATE' => $stateFile,
                'HA24_FAKE_DOCKER_SCENARIO' => 'success',
                'DATABASE_URL' => 'invalid://must-not-be-used',
            ]);
            $process->setTimeout(180);
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertStringNotContainsString(str_repeat('a', 64), $process->getOutput());
            $report = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame('historical_replay_completed', $report['status']);
            self::assertSame('owned_synthetic_schema_removed', $report['cleanup']);
        } finally {
            foreach ([$docker, $credentials, $stateFile] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }

    public function testInvalidDedicatedCredentialBlocksBeforeDocker(): void
    {
        $root = \dirname(__DIR__, 2);
        $process = new Process([\PHP_BINARY, $root . '/tools/diagnostics/mysql-migration-probe.php', '--allow-isolated-mysql-probe'], $root, [
            'PATH' => '/synthetic-no-docker',
            'HA24_PROBE_CREDENTIAL_FILE' => '/synthetic-missing-credentials.json',
        ]);
        $process->run();
        self::assertSame(2, $process->getExitCode());
        self::assertSame('', $process->getOutput());
        self::assertSame("Invalid dedicated probe credential file; no database accessed.\n", $process->getErrorOutput());
    }
}
