<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (['--read-only-installed-schema'] !== array_slice($argv, 1)) {
    fwrite(\STDERR, "Requires --read-only-installed-schema; no database accessed.\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$report = ['target_kind' => 'local_installed_schema', 'mode' => 'information_schema_and_migration_metadata_only'];
try {
    $localEnv = (new Dotenv())->parse((string) file_get_contents($root . '/.env.local'), '.env.local');
    $url = parse_url($localEnv['DATABASE_URL'] ?? '');
    $database = mb_ltrim((string) ($url['path'] ?? ''), '/');
    if (!is_array($url) || 'mysql' !== ($url['host'] ?? null) || 'root' !== ($url['user'] ?? null)
        || 3306 !== ($url['port'] ?? 3306) || !isset($url['pass'])
        || !preg_match('/^[a-z][a-z0-9_]*$/D', $database)) {
        throw new UnexpectedValueException('Expected local Docker credentials and a simple schema name');
    }
    $password = urldecode($url['pass']);
    if ('' === $password || str_contains($password, "\n")) {
        throw new UnexpectedValueException('Invalid local credential');
    }
    $query = static function (string $sql) use ($root, $password): string {
        $process = new Process([
            'docker', 'exec', '-i', 'homeadmin24-mysql-1', 'sh', '-c',
            'IFS= read -r HA24_LOCAL_ROOT_PASSWORD; MYSQL_PWD="$HA24_LOCAL_ROOT_PASSWORD" exec mysql --user=root --batch --raw --skip-column-names',
        ], $root);
        $process->setInput($password . "\n" . $sql . "\n");
        $process->setTimeout(60);
        $process->mustRun();

        return mb_trim($process->getOutput());
    };

    $report['mysql_version'] = $query('SELECT VERSION();');
    $report['table_count'] = (int) $query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$database';");
    $report['column_count'] = (int) $query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$database';");
    $report['index_part_count'] = (int) $query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '$database';");
    $report['foreign_key_part_count'] = (int) $query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = '$database' AND REFERENCED_TABLE_NAME IS NOT NULL;");
    $report['b02_columns'] = $query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$database' AND ((TABLE_NAME = 'rechnung' AND COLUMN_NAME = 'information') OR (TABLE_NAME = 'weg_einheit' AND COLUMN_NAME = 'mieter') OR TABLE_NAME = 'umlageschluessel_einheit') ORDER BY TABLE_NAME, ORDINAL_POSITION;");
    $report['allocation_indexes'] = $query("SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '$database' AND TABLE_NAME = 'umlageschluessel_einheit' ORDER BY INDEX_NAME, SEQ_IN_INDEX;");
    $report['allocation_foreign_keys'] = $query("SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = '$database' AND TABLE_NAME = 'umlageschluessel_einheit' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY COLUMN_NAME;");
    if ('' !== $report['b02_columns'] && str_contains($report['b02_columns'], 'umlageschluessel_einheit')) {
        $report['allocation_orphan_counts'] = $query("SELECT (SELECT COUNT(*) FROM `$database`.umlageschluessel_einheit a LEFT JOIN `$database`.umlageschluessel u ON u.id = a.umlageschluessel_id WHERE u.id IS NULL), (SELECT COUNT(*) FROM `$database`.umlageschluessel_einheit a LEFT JOIN `$database`.weg_einheit e ON e.id = a.weg_einheit_id WHERE e.id IS NULL);");
    }
    $report['migration_table_exists'] = '1' === $query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$database' AND TABLE_NAME = 'doctrine_migration_versions';");
    if ($report['migration_table_exists']) {
        $report['recorded_migrations'] = $query('SELECT version FROM `' . $database . '`.`doctrine_migration_versions` ORDER BY version;');
    }
    $report['status'] = 'completed';
} catch (Throwable $error) {
    $report['status'] = 'failed';
    $report['error_class'] = $error::class;
}

echo json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n";
exit('completed' === $report['status'] ? 0 : 1);
