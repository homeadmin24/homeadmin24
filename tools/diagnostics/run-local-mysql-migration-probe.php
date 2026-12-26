<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$args = array_slice($argv, 1);
if (!in_array($args, [
    ['--allow-isolated-mysql-probe'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--preupdated'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--preupdated-no-fks'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--apply-b03-membership'],
    ['--allow-isolated-mysql-probe', '--apply-h21-accounting-period'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--apply-b03-membership', '--apply-h21-accounting-period'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--apply-b03-membership', '--apply-h21-accounting-period', '--apply-h21b-period-lifecycle'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--apply-b03-membership', '--apply-h21-accounting-period', '--apply-h21b-period-lifecycle', '--apply-h22a-accounting-entry'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--apply-b03-membership', '--apply-h21-accounting-period', '--apply-h21b-period-lifecycle', '--apply-h22a-accounting-entry', '--apply-h22b-accounting-source-links'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--apply-b03-membership', '--apply-h21-accounting-period', '--apply-h21b-period-lifecycle', '--apply-h22a-accounting-entry', '--apply-h22b-accounting-source-links', '--apply-h23a-document-version'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--apply-b03-membership', '--apply-h21-accounting-period', '--apply-h21b-period-lifecycle', '--apply-h22a-accounting-entry', '--apply-h22b-accounting-source-links', '--apply-h23a-document-version', '--apply-h23b-accounting-entry-evidence'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--apply-b03-membership', '--apply-h21-accounting-period', '--apply-h21b-period-lifecycle', '--apply-h22a-accounting-entry', '--apply-h22b-accounting-source-links', '--apply-h23a-document-version', '--apply-h23b-accounting-entry-evidence', '--apply-h24a-bank-account-transactions'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--apply-b03-membership', '--apply-h21-accounting-period', '--apply-h21b-period-lifecycle', '--apply-h22a-accounting-entry', '--apply-h22b-accounting-source-links', '--apply-h23a-document-version', '--apply-h23b-accounting-entry-evidence', '--apply-h24a-bank-account-transactions', '--apply-h24b-settlement-allocation'],
    ['--allow-isolated-mysql-probe', '--apply-b02-correction', '--apply-b03-membership', '--apply-h21-accounting-period', '--apply-h21b-period-lifecycle', '--apply-h22a-accounting-entry', '--apply-h22b-accounting-source-links', '--apply-h23a-document-version', '--apply-h23b-accounting-entry-evidence', '--apply-h24a-bank-account-transactions', '--apply-h24b-settlement-allocation', '--apply-h25b-backfill-batch'],
], true)) {
    fwrite(\STDERR, "Requires --allow-isolated-mysql-probe; no database accessed.\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$localEnvFile = getenv('HA24_LOCAL_ENV_FILE') ?: $root . '/.env.local';
$stage = 'read_local_credentials';
$userCreated = false;
$probeUser = 'ha24_probe_' . bin2hex(random_bytes(4));
$credentialFile = $root . '/var/probe-credentials-' . bin2hex(random_bytes(8)) . '.json';
$rootPassword = null;
$report = ['target_kind' => 'isolated_synthetic_schema', 'temporary_user_cleanup' => 'not_created'];

try {
    $localEnv = (new Dotenv())->parse((string) file_get_contents($localEnvFile), '.env.local');
    $url = parse_url($localEnv['DATABASE_URL'] ?? '');
    if (!is_array($url) || 'mysql' !== ($url['host'] ?? null) || 'root' !== ($url['user'] ?? null)
        || 3306 !== ($url['port'] ?? 3306) || !isset($url['pass'])) {
        throw new UnexpectedValueException('Expected local Docker root credentials');
    }
    $rootPassword = urldecode($url['pass']);
    if (str_contains($rootPassword, "\n") || '' === $rootPassword) {
        throw new UnexpectedValueException('Invalid local root credential');
    }

    $mysql = static function (string $sql) use ($root, $rootPassword): string {
        $process = new Process([
            'docker', 'exec', '-i', 'homeadmin24-mysql-1', 'sh', '-c',
            'IFS= read -r HA24_LOCAL_ROOT_PASSWORD; MYSQL_PWD="$HA24_LOCAL_ROOT_PASSWORD" exec mysql --user=root --batch --raw --skip-column-names',
        ], $root);
        $process->setInput($rootPassword . "\n" . $sql . "\n");
        $process->setTimeout(60);
        $process->mustRun();

        return $process->getOutput();
    };

    $stage = 'connect';
    $mysql('SELECT VERSION();');
    $stage = 'create_user';
    $probePassword = bin2hex(random_bytes(32));
    $mysql("CREATE USER '" . $probeUser . "'@'%' IDENTIFIED BY '" . $probePassword . "';");
    $userCreated = true;
    $stage = 'grant_probe_schema';
    $mysql("GRANT ALL PRIVILEGES ON `ha24\\_migration\\_probe\\_%`.* TO '" . $probeUser . "'@'%';");

    $stage = 'write_temporary_credentials';
    $oldUmask = umask(0077);
    try {
        $handle = fopen($credentialFile, 'x');
        if (false === $handle || false === fwrite($handle, json_encode([
            'user' => $probeUser,
            'password' => $probePassword,
        ], \JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Could not store temporary credentials');
        }
        fclose($handle);
    } finally {
        umask($oldUmask);
    }

    $stage = 'historical_replay';
    $probe = new Process([
        \PHP_BINARY,
        $root . '/tools/diagnostics/mysql-migration-probe.php',
        ...$args,
    ], $root, ['HA24_PROBE_CREDENTIAL_FILE' => $credentialFile]);
    $probe->setTimeout(300);
    $probe->run();
    $probeReport = json_decode($probe->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
    if (!is_array($probeReport)) {
        throw new UnexpectedValueException('Invalid replay report');
    }
    $report['replay'] = $probeReport;
    $report['status'] = $probe->isSuccessful() ? 'completed' : 'replay_failed';
} catch (Throwable $error) {
    $report['status'] = 'failed';
    $report['failed_stage'] = $stage;
    $report['error_class'] = $error::class;
    if ('connect' === $stage && $error instanceof Symfony\Component\Process\Exception\ProcessFailedException) {
        $mysqlError = $error->getProcess()->getErrorOutput();
        $mysqlOutput = $error->getProcess()->getOutput();
        $mysqlFailure = $mysqlError . "\n" . $mysqlOutput;
        $report['connection_process_exit_code'] = $error->getProcess()->getExitCode();
        $report['connection_issue'] = match (true) {
            str_contains($mysqlFailure, 'Access denied') => 'mysql_credentials_rejected',
            str_contains($mysqlFailure, 'Can\'t connect') => 'mysql_service_unreachable',
            str_contains($mysqlFailure, 'Unknown MySQL server host') => 'mysql_host_unresolved',
            str_contains($mysqlFailure, 'Cannot connect to the Docker daemon') => 'docker_daemon_unreachable',
            str_contains($mysqlFailure, 'No such container') => 'mysql_container_missing',
            str_contains($mysqlFailure, 'OCI runtime exec failed') => 'mysql_container_exec_failed',
            default => 'mysql_command_failed',
        };
    }
} finally {
    if ($userCreated && null !== $rootPassword) {
        try {
            $mysql("DROP USER '" . $probeUser . "'@'%';");
            $report['temporary_user_cleanup'] = 'removed';
        } catch (Throwable $error) {
            $report['temporary_user_cleanup'] = 'failed';
            $report['cleanup_error_class'] = $error::class;
            $report['temporary_user'] = $probeUser;
        }
    }
    if (is_file($credentialFile)) {
        unlink($credentialFile);
    }
}

echo json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n";
exit('completed' === $report['status'] && 'removed' === $report['temporary_user_cleanup'] ? 0 : 1);
