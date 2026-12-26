<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class LocalMysqlMigrationProbeTest extends TestCase
{
    public function testOptInIsRequiredBeforeDockerOrCredentials(): void
    {
        $root = \dirname(__DIR__, 2);
        $process = new Process([\PHP_BINARY, $root . '/tools/diagnostics/run-local-mysql-migration-probe.php'], $root, [
            'PATH' => '/synthetic-no-docker',
            'HA24_LOCAL_ENV_FILE' => '/synthetic-missing-env',
        ]);
        $process->run();
        self::assertSame(2, $process->getExitCode());
        self::assertSame('', $process->getOutput());
        self::assertSame("Requires --allow-isolated-mysql-probe; no database accessed.\n", $process->getErrorOutput());
    }

    public function testBootstrapReplayAndUserCleanupWithFakeDocker(): void
    {
        $root = \dirname(__DIR__, 2);
        $directory = sys_get_temp_dir() . '/ha24-local-probe-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $docker = $directory . '/docker';
        $envFile = $directory . '/local.env';
        $stateFile = $directory . '/state.json';
        try {
            $fixture = file_get_contents($root . '/tests/fixtures/migration-probe/fake-docker.php');
            self::assertNotFalse($fixture);
            file_put_contents($docker, '#!' . \PHP_BINARY . "\n" . $fixture);
            chmod($docker, 0700);
            file_put_contents($envFile, "DATABASE_URL=mysql://root:synthetic-root-password@mysql:3306/homeadmin24\n");

            $process = new Process([\PHP_BINARY, $root . '/tools/diagnostics/run-local-mysql-migration-probe.php', '--allow-isolated-mysql-probe'], $root, [
                'PATH' => $directory,
                'HA24_LOCAL_ENV_FILE' => $envFile,
                'HA24_FAKE_DOCKER_STATE' => $stateFile,
                'HA24_FAKE_DOCKER_SCENARIO' => 'wrapper_success',
            ]);
            $process->setTimeout(180);
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            $report = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
            $state = json_decode((string) file_get_contents($stateFile), true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame('completed', $report['status']);
            self::assertSame('removed', $report['temporary_user_cleanup']);
            self::assertSame('historical_replay_completed', $report['replay']['status']);
            self::assertSame('owned_synthetic_schema_removed', $report['replay']['cleanup']);
            self::assertSame(['version', 'create_user', 'grant_user'], \array_slice($state['operations'], 0, 3));
            self::assertSame('drop_user', end($state['operations']));
            self::assertContains('drop', $state['operations']);
            self::assertStringNotContainsString('synthetic-root-password', $process->getOutput());
            self::assertSame([], glob($root . '/var/probe-credentials-*.json'));
        } finally {
            foreach ([$docker, $envFile, $stateFile] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }
}
