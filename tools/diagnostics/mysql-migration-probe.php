<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/SchemaSnapshot.php';

// Explicit opt-in only. Never boot the application or read its DATABASE_URL.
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
$applyCorrection = in_array('--apply-b02-correction', $args, true);
$applyMembership = in_array('--apply-b03-membership', $args, true);
$applyAccountingPeriod = in_array('--apply-h21-accounting-period', $args, true);
$applyAccountingPeriodLifecycle = in_array('--apply-h21b-period-lifecycle', $args, true);
$applyAccountingEntry = in_array('--apply-h22a-accounting-entry', $args, true);
$applyAccountingSourceLinks = in_array('--apply-h22b-accounting-source-links', $args, true);
$applyDocumentVersion = in_array('--apply-h23a-document-version', $args, true);
$applyAccountingEvidence = in_array('--apply-h23b-accounting-entry-evidence', $args, true);
$applyBankTransactions = in_array('--apply-h24a-bank-account-transactions', $args, true);
$applySettlementAllocation = in_array('--apply-h24b-settlement-allocation', $args, true);
$applyBackfillBatch = in_array('--apply-h25b-backfill-batch', $args, true);
$preupdatedWithoutFks = in_array('--preupdated-no-fks', $args, true);
$preupdated = in_array('--preupdated', $args, true) || $preupdatedWithoutFks;

$root = dirname(__DIR__, 2);
$credentialFile = getenv('HA24_PROBE_CREDENTIAL_FILE');
$probeUser = null;
$probePassword = null;
if (false !== $credentialFile && '' !== $credentialFile) {
    try {
        $contents = @file_get_contents($credentialFile);
        if (false === $contents) {
            throw new UnexpectedValueException('Unreadable probe credentials');
        }
        $credentials = json_decode($contents, true, 512, \JSON_THROW_ON_ERROR);
        if (!is_array($credentials)
            || !is_string($credentials['user'] ?? null)
            || !preg_match('/^ha24_probe_[a-f0-9]{8}$/D', $credentials['user'])
            || !is_string($credentials['password'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $credentials['password'])) {
            throw new UnexpectedValueException('Invalid probe credentials');
        }
        $probeUser = $credentials['user'];
        $probePassword = $credentials['password'];
    } catch (Throwable) {
        fwrite(\STDERR, "Invalid dedicated probe credential file; no database accessed.\n");
        exit(2);
    }
}
$inventoryProcess = new Process([\PHP_BINARY, $root . '/tools/diagnostics/migration-inventory.php'], $root);
$inventoryProcess->mustRun();
$inventory = json_decode($inventoryProcess->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
$database = 'ha24_migration_probe_' . bin2hex(random_bytes(8));
$token = bin2hex(random_bytes(16));
$container = 'homeadmin24-mysql-1';
$created = false;
$guarded = false;
$report = ['format_version' => 1, 'target_kind' => 'isolated_synthetic_schema', 'schema' => $database];
$stage = 'connect';

/** No caller-supplied identifiers or credentials. SQL is confined to our fresh schema. */
$mysql = static function (string $sql, bool $server = false) use ($database, $container, $root, $probeUser, $probePassword): string {
    if (!preg_match('/^ha24_migration_probe_[a-f0-9]{16}$/D', $database)) {
        throw new LogicException('Invalid isolated schema name');
    }
    $command = null === $probeUser
        ? 'MYSQL_PWD="${MYSQL_ROOT_PASSWORD:?Missing container root password}" exec mysql --user=root --batch --raw --skip-column-names'
        : 'IFS= read -r HA24_PROBE_PASSWORD; MYSQL_PWD="$HA24_PROBE_PASSWORD" exec mysql --user=' . $probeUser . ' --batch --raw --skip-column-names';
    if (!$server) {
        $command .= ' --database=' . $database;
    }
    $process = new Process(['docker', 'exec', '-i', $container, 'sh', '-c', $command], $root);
    $process->setInput((null === $probePassword ? '' : $probePassword . "\n") . $sql . "\n");
    $process->setTimeout(60);
    $process->mustRun();

    return $process->getOutput();
};

try {
    $report['mysql_version'] = mb_trim($mysql('SELECT VERSION();', true));
    $stage = 'create_schema';
    // No IF NOT EXISTS: an existing namespace is never reused or overwritten.
    $mysql('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;', true);
    $created = true;
    $stage = 'create_guard';
    $mysql("CREATE TABLE _ha24_probe_guard (token CHAR(32) NOT NULL PRIMARY KEY); INSERT INTO _ha24_probe_guard VALUES ('" . $token . "');");
    $guarded = true;
    $report['replayed_migrations'] = [];
    $stage = 'replay_migrations';
    foreach ($inventory['migrations'] as $migration) {
        foreach ($migration['statements'] as $statement) {
            if (preg_match('/\b(?:DATABASE|USE|OUTFILE|INFILE)\b|\bSET\s+GLOBAL\b/i', $statement)) {
                throw new LogicException('Migration contains SQL outside isolated replay scope');
            }
            $mysql($statement . ';');
        }
        $report['replayed_migrations'][] = $migration['id'];
    }
    $stage = 'read_schema_metadata';
    $rows = $mysql("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . $database . "' AND TABLE_NAME != '_ha24_probe_guard' ORDER BY TABLE_NAME, ORDINAL_POSITION;");
    $tables = [];
    foreach ('' === mb_trim($rows) ? [] : explode("\n", mb_trim($rows)) as $row) {
        if (4 !== count(explode("\t", $row))) {
            throw new UnexpectedValueException('Invalid schema metadata row');
        }
        [$table, $column, $type, $nullable] = explode("\t", $row);
        $tables[$table][$column] = ['type' => $type, 'nullable' => $nullable];
    }
    $report['historical_tables'] = $tables;
    $report['missing_orm_columns'] = [];
    foreach ($inventory['orm_tables'] as $table => $columns) {
        foreach ($columns as $column) {
            if (!isset($tables[$table][$column])) {
                $report['missing_orm_columns'][] = $table . '.' . $column;
            }
        }
    }
    $report['historical_non_orm_tables'] = array_values(array_diff(array_keys($tables), array_keys($inventory['orm_tables'])));
    $historicalSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
    $currentSnapshot = $historicalSnapshot;
    if ($applyCorrection) {
        $stage = 'apply_b02_correction';
        require_once $root . '/migrations/Version20261014_B02SchemaBaseline.php';
        $mysql("INSERT INTO rechnung (id, information, ausstehend, betrag_mit_steuern) VALUES (900000001, 'B02_SYNTHETIC_INVOICE', 0, 12.34);");
        $mysql("INSERT INTO weg (id, bezeichnung, adresse) VALUES (900000001, 'B02_WEG', 'B02_ADDRESS');");
        $mysql("INSERT INTO weg_einheit (id, nummer, bezeichnung, hauptwohneinheit, miteigentuemer, miteigentumsanteile, weg_id) VALUES (900000001, 'B02', 'B02_UNIT', 1, 'B02_OWNER', '1/1', 900000001);");
        $mysql("INSERT INTO umlageschluessel (id, schluessel, bezeichnung) VALUES (900000001, 'B02', 'B02_KEY');");
        if ($preupdated) {
            foreach ($inventory['orm_create_sql'] as $statement) {
                if (str_starts_with($statement, 'CREATE TABLE umlageschluessel_einheit ')
                    || str_starts_with($statement, 'ALTER TABLE umlageschluessel_einheit ')) {
                    $mysql($statement . ';');
                }
            }
            $mysql('ALTER TABLE weg_einheit ADD mieter VARCHAR(255) DEFAULT NULL;');
            $mysql('ALTER TABLE rechnung MODIFY information LONGTEXT DEFAULT NULL;');
            if ($preupdatedWithoutFks) {
                $beforeForeignKeyRemoval = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
                foreach (array_keys($beforeForeignKeyRemoval['foreignKeys']['umlageschluessel_einheit'] ?? []) as $name) {
                    if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
                        throw new UnexpectedValueException('Invalid synthetic foreign key name');
                    }
                    $mysql('ALTER TABLE umlageschluessel_einheit DROP FOREIGN KEY `' . $name . '`;');
                }
            }
        }
        $preflightSnapshot = $preupdated
            ? SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database)
            : $historicalSnapshot;
        $correctionSql = DoctrineMigrations\Version20261014_B02SchemaBaseline::plannedSql(SchemaSnapshot::migrationPreflightSchema($preflightSnapshot));
        foreach ($correctionSql as $statement) {
            $mysql($statement . ';');
        }
        $mysql("INSERT INTO umlageschluessel_einheit (id, umlageschluessel_id, weg_einheit_id, anteil) VALUES (900000001, 900000001, 900000001, '1/1');");
        $currentSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $remainingSql = DoctrineMigrations\Version20261014_B02SchemaBaseline::plannedSql(SchemaSnapshot::migrationPreflightSchema($currentSnapshot));
        $preservedInvoice = mb_trim($mysql('SELECT CONCAT(id, CHAR(58), information, CHAR(58), betrag_mit_steuern) FROM rechnung WHERE id = 900000001;'));
        $preservedUnit = mb_trim($mysql("SELECT CONCAT(id, CHAR(58), nummer, CHAR(58), IFNULL(mieter, 'NULL')) FROM weg_einheit WHERE id = 900000001;"));
        $validAllocation = mb_trim($mysql('SELECT CONCAT(id, CHAR(58), umlageschluessel_id, CHAR(58), weg_einheit_id, CHAR(58), anteil) FROM umlageschluessel_einheit WHERE id = 900000001;'));
        if ([] !== $remainingSql || '900000001:B02_SYNTHETIC_INVOICE:12.34' !== $preservedInvoice
            || '900000001:B02:NULL' !== $preservedUnit || '900000001:900000001:900000001:1/1' !== $validAllocation) {
            throw new UnexpectedValueException('B0.2 correction did not preserve synthetic data or was not idempotent');
        }
        $report['b02_correction'] = [
            'preupdated' => $preupdated,
            'preupdated_without_fks' => $preupdatedWithoutFks,
            'statements' => count($correctionSql),
            'repeat_statements' => count($remainingSql),
            'synthetic_invoice_preserved' => true,
            'synthetic_unit_preserved' => true,
            'synthetic_allocation_valid' => true,
        ];
    }
    if ($applyMembership) {
        $stage = 'apply_b03_membership';
        require_once $root . '/migrations/Version20261015_B03WegMembership.php';
        foreach (DoctrineMigrations\Version20261015_B03WegMembership::plannedSql(new Doctrine\DBAL\Schema\Schema()) as $statement) {
            $mysql($statement . ';');
        }
        require_once $root . '/migrations/Version20261015_B03WegWirtschaftsplan.php';
        foreach (DoctrineMigrations\Version20261015_B03WegWirtschaftsplan::plannedSql(new Doctrine\DBAL\Schema\Schema()) as $statement) {
            $mysql($statement . ';');
        }
        require_once $root . '/migrations/Version20261016_B03AiQueryWeg.php';
        foreach (DoctrineMigrations\Version20261016_B03AiQueryWeg::plannedSql(new Doctrine\DBAL\Schema\Schema()) as $statement) {
            $mysql($statement . ';');
        }
        $membershipSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $columns = $membershipSnapshot['columns']['weg_membership'] ?? [];
        $foreignKeys = $membershipSnapshot['foreignKeys']['weg_membership'] ?? [];
        $indexes = $membershipSnapshot['indexes']['weg_membership'] ?? [];
        $legacyColumns = $membershipSnapshot['columns']['legacy_weg_assignment'] ?? [];
        $legacyForeignKeys = $membershipSnapshot['foreignKeys']['legacy_weg_assignment'] ?? [];
        $legacyIndexes = $membershipSnapshot['indexes']['legacy_weg_assignment'] ?? [];
        $planColumns = $membershipSnapshot['columns']['weg_wirtschaftsplan_config'] ?? [];
        $planForeignKeys = $membershipSnapshot['foreignKeys']['weg_wirtschaftsplan_config'] ?? [];
        $planIndexes = $membershipSnapshot['indexes']['weg_wirtschaftsplan_config'] ?? [];
        $aiResponseWegColumns = $membershipSnapshot['columns']['ai_query_response_weg'] ?? [];
        $aiResponseWegForeignKeys = $membershipSnapshot['foreignKeys']['ai_query_response_weg'] ?? [];
        $aiResponseWegIndexes = $membershipSnapshot['indexes']['ai_query_response_weg'] ?? [];
        if (5 !== count($columns) || 2 !== count($foreignKeys) || 3 !== count($indexes)
            || 'json' !== ($columns['roles']['type'] ?? null)
            || 'NO' !== ($columns['roles']['nullable'] ?? null)
            || 4 !== count($legacyColumns) || 1 !== count($legacyForeignKeys) || 3 !== count($legacyIndexes)
            || 6 !== count($planColumns) || 1 !== count($planForeignKeys) || 3 !== count($planIndexes)
            || 2 !== count($aiResponseWegColumns) || 2 !== count($aiResponseWegForeignKeys)
            || 2 !== count($aiResponseWegIndexes) || !isset($aiResponseWegColumns['ai_query_response_id'])
            || !isset($aiResponseWegColumns['weg_id'])) {
            throw new UnexpectedValueException('B0.3 membership schema differs from expected structure');
        }
        $mysql("INSERT INTO `user` (id, email, roles, password, is_active, created_at, updated_at) VALUES (900000001, 'b03@example.invalid', '[\"ROLE_VIEWER\"]', 'synthetic', 1, NOW(), NOW());");
        $mysql("INSERT INTO weg (id, bezeichnung, adresse) VALUES (900000002, 'B03_WEG', 'B03_ADDRESS');");
        $mysql("INSERT INTO weg_membership (user_id, weg_id, roles, active) VALUES (900000001, 900000001, '[\"viewer\"]', 1), (900000001, 900000002, '[\"admin\"]', 1);");
        $mysql("INSERT INTO legacy_weg_assignment (source_type, source_id, weg_id) VALUES ('zahlung', 900000001, 900000001), ('rechnung', 900000001, 900000002);");
        $mysql("INSERT INTO weg_wirtschaftsplan_config (weg_id, year, data, created_at, updated_at) VALUES (900000001, 2025, '{\"synthetic\":\"A\"}', NOW(), NOW()), (900000002, 2025, '{\"synthetic\":\"B\"}', NOW(), NOW());");
        $mysql("INSERT INTO ai_query_response (id, query, context, provider, response, response_time, was_used_for_training, created_at) VALUES (900001001, 'same synthetic query', '{}', 'ollama', 'same synthetic answer', 0.1, 0, NOW()), (900001002, 'same synthetic query', '{}', 'ollama', 'same synthetic answer', 0.1, 0, NOW()), (900001003, 'legacy response', '{}', 'ollama', 'legacy', 0.1, 0, NOW());");
        $mysql('INSERT INTO ai_query_response_weg (ai_query_response_id, weg_id) VALUES (900001001, 900000001), (900001002, 900000002);');
        $membershipRows = mb_trim($mysql('SELECT CONCAT(user_id, CHAR(58), weg_id, CHAR(58), JSON_UNQUOTE(JSON_EXTRACT(roles, \'$[0]\'))) FROM weg_membership ORDER BY weg_id;'));
        if ("900000001:900000001:viewer\n900000001:900000002:admin" !== $membershipRows) {
            throw new UnexpectedValueException('B0.3 synthetic memberships were not preserved');
        }
        $planRows = mb_trim($mysql("SELECT CONCAT(weg_id, CHAR(58), JSON_UNQUOTE(JSON_EXTRACT(data, '$.synthetic'))) FROM weg_wirtschaftsplan_config ORDER BY weg_id;"));
        if ("900000001:A\n900000002:B" !== $planRows) {
            throw new UnexpectedValueException('B0.3 tenant economic plans were not preserved');
        }
        $aiResponseRows = mb_trim($mysql('SELECT CONCAT(r.id, CHAR(58), IFNULL(t.weg_id, \'NULL\')) FROM ai_query_response r LEFT JOIN ai_query_response_weg t ON t.ai_query_response_id = r.id WHERE r.id BETWEEN 900001001 AND 900001003 ORDER BY r.id;'));
        if ("900001001:900000001\n900001002:900000002\n900001003:NULL" !== $aiResponseRows) {
            throw new UnexpectedValueException('B0.3 AI response WEG ownership was not scoped or legacy response was backfilled');
        }
        $report['b03_membership'] = ['table_created' => true, 'foreign_keys' => 2, 'indexes' => 3, 'synthetic_memberships' => 2, 'legacy_assignment_table_created' => true, 'tenant_plan_table_created' => true, 'ai_response_weg_link_created' => true];
        $currentSnapshot = $membershipSnapshot;
    }
    if ($applyAccountingPeriod) {
        $stage = 'apply_h21_accounting_period';
        require_once $root . '/migrations/Version20261017_H21AccountingPeriod.php';
        $h21Schema = new Doctrine\DBAL\Schema\Schema();
        $h21Schema->createTable('weg')->addColumn('id', 'integer');
        foreach (DoctrineMigrations\Version20261017_H21AccountingPeriod::plannedSql($h21Schema) as $statement) {
            $mysql($statement . ';');
        }
        $mysql("INSERT INTO weg (id, bezeichnung, adresse) VALUES (900000010, 'H21_WEG_A', 'H21_ADDRESS_A'), (900000011, 'H21_WEG_B', 'H21_ADDRESS_B');");
        $mysql("INSERT INTO accounting_period (weg_id, start_date, end_date, status, locked_at, created_at, revision) VALUES (900000010, '2024-01-01', '2024-12-31', 'open', NULL, NOW(), 1), (900000010, '2025-01-01', '2025-12-31', 'open', NULL, NOW(), 1), (900000011, '2024-01-01', '2024-12-31', 'open', NULL, NOW(), 1), (900000010, '2024-02-29', '2024-02-29', 'open', NULL, NOW(), 1);");
        $periodSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $periodColumns = $periodSnapshot['columns']['accounting_period'] ?? [];
        $periodForeignKeys = $periodSnapshot['foreignKeys']['accounting_period'] ?? [];
        $periodIndexes = $periodSnapshot['indexes']['accounting_period'] ?? [];
        if (8 !== count($periodColumns) || 1 !== count($periodForeignKeys) || 3 !== count($periodIndexes)
            || !isset($periodIndexes['PRIMARY'], $periodIndexes['IDX_ACCOUNTING_PERIOD_WEG_STATUS_START'], $periodIndexes['UNIQ_ACCOUNTING_PERIOD_WEG_RANGE'])
            || 'weg' !== ($periodForeignKeys['FK_ACCOUNTING_PERIOD_WEG'][0][2] ?? null)
            || 'CASCADE' !== ($periodForeignKeys['FK_ACCOUNTING_PERIOD_WEG'][0][5] ?? null)) {
            throw new UnexpectedValueException('H2.1 accounting period schema differs from expected structure');
        }
        $periodRows = mb_trim($mysql('SELECT CONCAT(weg_id, CHAR(58), DATE_FORMAT(start_date, \'%Y-%m-%d\'), CHAR(58), DATE_FORMAT(end_date, \'%Y-%m-%d\')) FROM accounting_period ORDER BY weg_id, start_date;'));
        if ("900000010:2024-01-01:2024-12-31\n900000010:2024-02-29:2024-02-29\n900000010:2025-01-01:2025-12-31\n900000011:2024-01-01:2024-12-31" !== $periodRows) {
            throw new UnexpectedValueException('H2.1 periods did not preserve WEG-specific calendar boundaries');
        }
        $report['h21_accounting_period'] = ['table_created' => true, 'columns' => 8, 'foreign_keys' => 1, 'indexes' => 3, 'synthetic_periods' => 4, 'legacy_year_tables_preserved' => true];
        $currentSnapshot = $periodSnapshot;
    }
    if ($applyAccountingPeriodLifecycle) {
        $stage = 'apply_h21b_period_lifecycle';
        require_once $root . '/migrations/Version20261018_H21bAccountingPeriodStatusChange.php';
        $schema = new Doctrine\DBAL\Schema\Schema();
        $schema->createTable('accounting_period')->addColumn('id', 'integer');
        $schema->createTable('user')->addColumn('id', 'integer');
        foreach (DoctrineMigrations\Version20261018_H21bAccountingPeriodStatusChange::plannedSql($schema) as $statement) {
            $mysql($statement . ';');
        }
        $statusSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $statusColumns = $statusSnapshot['columns']['accounting_period_status_change'] ?? [];
        $statusForeignKeys = $statusSnapshot['foreignKeys']['accounting_period_status_change'] ?? [];
        if (7 !== count($statusColumns) || 2 !== count($statusForeignKeys)) {
            throw new UnexpectedValueException('H2.1b period status audit schema differs from expected structure');
        }
        $mysql("INSERT INTO accounting_period_status_change (accounting_period_id, actor_id, from_status, to_status, changed_at, reason) SELECT id, 900000001, 'open', 'reconciliation', NOW(), 'synthetic lifecycle replay' FROM accounting_period WHERE weg_id = 900000010 AND start_date = '2024-01-01' AND end_date = '2024-12-31';");
        $auditRows = mb_trim($mysql('SELECT CONCAT(accounting_period_id, CHAR(58), actor_id, CHAR(58), from_status, CHAR(58), to_status, CHAR(58), reason) FROM accounting_period_status_change;'));
        if ('1:900000001:open:reconciliation:synthetic lifecycle replay' !== $auditRows) {
            throw new UnexpectedValueException('H2.1b synthetic status audit was not preserved');
        }
        $report['h21b_period_lifecycle'] = ['table_created' => true, 'columns' => 7, 'foreign_keys' => 2, 'synthetic_audit_rows' => 1, 'legacy_tables_preserved' => true];
        $currentSnapshot = $statusSnapshot;
    }
    if ($applyAccountingEntry) {
        $stage = 'apply_h22a_accounting_entry';
        require_once $root . '/migrations/Version20261019_H22aAccountingEntry.php';
        $schema = new Doctrine\DBAL\Schema\Schema();
        foreach (['weg', 'accounting_period', 'user', 'dienstleister'] as $table) {
            $schema->createTable($table)->addColumn('id', 'integer');
        }
        foreach (DoctrineMigrations\Version20261019_H22aAccountingEntry::plannedSql($schema) as $statement) {
            $mysql($statement . ';');
        }
        $entrySnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $entryColumns = $entrySnapshot['columns']['accounting_entry'] ?? [];
        $revisionColumns = $entrySnapshot['columns']['accounting_entry_revision'] ?? [];
        $entryForeignKeys = $entrySnapshot['foreignKeys']['accounting_entry'] ?? [];
        $revisionForeignKeys = $entrySnapshot['foreignKeys']['accounting_entry_revision'] ?? [];
        if (17 !== count($entryColumns) || 7 !== count($revisionColumns) || 3 !== count($entryForeignKeys) || 2 !== count($revisionForeignKeys)) {
            throw new UnexpectedValueException('H2.2a accounting entry schema differs from expected structure');
        }
        $mysql("INSERT INTO accounting_entry (weg_id, accounting_period_id, amount_minor_units, currency, category, entry_type, booking_date, service_start, service_end, dienstleister_id, source_type, confidence_basis_points, review_status, revision, created_at, updated_at) VALUES (900000010, 1, 1234567, 'EUR', 'operating_cost', 'expense', '2025-02-14', '2024-01-01', '2024-12-31', NULL, 'legacy_payment', 9000, 'proposed', 1, NOW(), NOW());");
        $mysql("INSERT INTO accounting_entry_revision (accounting_entry_id, revision, snapshot, author_id, created_at, reason) VALUES (1, 1, JSON_OBJECT('amount_minor_units', 1234567, 'currency', 'EUR', 'review_status', 'proposed'), 900000001, NOW(), 'synthetic initial proposal');");
        $revisionRows = mb_trim($mysql("SELECT CONCAT(accounting_entry_id, CHAR(58), revision, CHAR(58), JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.amount_minor_units')), CHAR(58), author_id, CHAR(58), reason) FROM accounting_entry_revision;"));
        if ('1:1:1234567:900000001:synthetic initial proposal' !== $revisionRows) {
            throw new UnexpectedValueException('H2.2a immutable revision snapshot was not preserved');
        }
        $report['h22a_accounting_entry'] = ['entry_columns' => 17, 'revision_columns' => 7, 'foreign_keys' => 5, 'synthetic_revisions' => 1, 'legacy_tables_preserved' => true];
        $currentSnapshot = $entrySnapshot;
    }
    if ($applyAccountingSourceLinks) {
        $stage = 'apply_h22b_accounting_source_links';
        require_once $root . '/migrations/Version20261020_H22bAccountingSourceLinks.php';
        $schema = new Doctrine\DBAL\Schema\Schema();
        foreach (['accounting_entry', 'rechnung', 'weg', 'user', 'legacy_weg_assignment'] as $table) {
            $schema->createTable($table)->addColumn('id', 'integer');
        }
        foreach (DoctrineMigrations\Version20261020_H22bAccountingSourceLinks::plannedSql($schema) as $statement) {
            $mysql($statement . ';');
        }
        $sourceLinkSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $invoiceLinkColumns = $sourceLinkSnapshot['columns']['accounting_entry_invoice_link'] ?? [];
        $sourceMappingColumns = $sourceLinkSnapshot['columns']['legacy_source_mapping'] ?? [];
        $invoiceLinkForeignKeys = $sourceLinkSnapshot['foreignKeys']['accounting_entry_invoice_link'] ?? [];
        $sourceMappingForeignKeys = $sourceLinkSnapshot['foreignKeys']['legacy_source_mapping'] ?? [];
        if (8 !== count($invoiceLinkColumns) || 10 !== count($sourceMappingColumns) || 3 !== count($invoiceLinkForeignKeys) || 3 !== count($sourceMappingForeignKeys)) {
            throw new UnexpectedValueException('H2.2b source link schema differs from expected structure');
        }
        $mysql("INSERT INTO rechnung (id, information, ausstehend, betrag_mit_steuern) VALUES (900000010, 'H22B_SYNTHETIC_INVOICE', 0, 12345.67);");
        $mysql("INSERT INTO legacy_weg_assignment (source_type, source_id, weg_id) VALUES ('rechnung', 900000010, 900000010);");
        $mysql("INSERT INTO accounting_entry_invoice_link (accounting_entry_id, weg_id, rechnung_id, role, position_key, allocated_amount_minor_units, created_at) VALUES (1, 900000010, 900000010, 'cost_source', 'position-a', 1234567, NOW());");
        $mysql("INSERT INTO legacy_source_mapping (source_type, source_id, source_version, weg_id, accounting_entry_id, target_role, target_key, mapped_by_id, mapped_at) VALUES ('rechnung', 900000010, 'sha256:synthetic-v1', 900000010, 1, 'invoice_position', 'position-a', 900000001, NOW());");
        $mappingRows = mb_trim($mysql('SELECT CONCAT(source_type, CHAR(58), source_id, CHAR(58), source_version, CHAR(58), weg_id, CHAR(58), accounting_entry_id, CHAR(58), target_key) FROM legacy_source_mapping;'));
        if ('rechnung:900000010:sha256:synthetic-v1:900000010:1:position-a' !== $mappingRows) {
            throw new UnexpectedValueException('H2.2b source mapping identity was not preserved');
        }
        $report['h22b_accounting_source_links'] = ['invoice_link_columns' => 8, 'source_mapping_columns' => 10, 'foreign_keys' => 6, 'synthetic_mappings' => 1, 'legacy_tables_preserved' => true];
        $currentSnapshot = $sourceLinkSnapshot;
    }
    if ($applyDocumentVersion) {
        $stage = 'apply_h23a_document_version';
        require_once $root . '/migrations/Version20261021_H23aDocumentVersion.php';
        $schema = new Doctrine\DBAL\Schema\Schema();
        foreach (['dokument', 'weg', 'user'] as $table) {
            $schema->createTable($table)->addColumn('id', 'integer');
        }
        foreach (DoctrineMigrations\Version20261021_H23aDocumentVersion::plannedSql($schema) as $statement) {
            $mysql($statement . ';');
        }
        $documentVersionSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $versionColumns = $documentVersionSnapshot['columns']['document_version'] ?? [];
        $versionForeignKeys = $documentVersionSnapshot['foreignKeys']['document_version'] ?? [];
        $versionIndexes = $documentVersionSnapshot['indexes']['document_version'] ?? [];
        if (10 !== count($versionColumns) || 3 !== count($versionForeignKeys) || 5 !== count($versionIndexes)) {
            throw new UnexpectedValueException('H2.3a document version schema differs from expected structure');
        }
        $hash = str_repeat('a', 64);
        $storageKey = 'versions/900000010/1-' . $hash . '.bin';
        $mysql("INSERT INTO dokument (id, dateiname, dateipfad, upload_datum, weg_id) VALUES (900000010, 'synthetic.pdf', 'uploads/synthetic.pdf', NOW(), 900000010);");
        $mysql("INSERT INTO document_version (document_id, weg_id, version, sha256, storage_key, mime_type, file_size, created_at, created_by_id) VALUES (900000010, 900000010, 1, '" . $hash . "', '" . $storageKey . "', 'application/pdf', 16, NOW(), 900000001);");
        $versionRows = mb_trim($mysql('SELECT CONCAT(document_id, CHAR(58), weg_id, CHAR(58), version, CHAR(58), sha256, CHAR(58), storage_key, CHAR(58), created_by_id) FROM document_version;'));
        if ('900000010:900000010:1:' . $hash . ':' . $storageKey . ':900000001' !== $versionRows) {
            throw new UnexpectedValueException('H2.3a document version provenance was not preserved');
        }
        $report['h23a_document_version'] = ['columns' => 10, 'foreign_keys' => 3, 'indexes' => 5, 'synthetic_versions' => 1, 'legacy_document_rows_preserved' => true];
        $currentSnapshot = $documentVersionSnapshot;
    }
    if ($applyAccountingEvidence) {
        $stage = 'apply_h23b_accounting_entry_evidence';
        require_once $root . '/migrations/Version20261022_H23bAccountingEntryEvidence.php';
        $schema = new Doctrine\DBAL\Schema\Schema();
        foreach (['weg', 'user', 'document_version', 'accounting_entry'] as $table) {
            $schema->createTable($table)->addColumn('id', 'integer');
        }
        foreach (DoctrineMigrations\Version20261022_H23bAccountingEntryEvidence::plannedSql($schema) as $statement) {
            $mysql($statement . ';');
        }
        $evidenceSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $referenceColumns = $evidenceSnapshot['columns']['evidence_reference'] ?? [];
        $linkColumns = $evidenceSnapshot['columns']['accounting_entry_evidence'] ?? [];
        $referenceForeignKeys = $evidenceSnapshot['foreignKeys']['evidence_reference'] ?? [];
        $linkForeignKeys = $evidenceSnapshot['foreignKeys']['accounting_entry_evidence'] ?? [];
        if (13 !== count($referenceColumns) || 6 !== count($linkColumns) || 3 !== count($referenceForeignKeys) || 3 !== count($linkForeignKeys)) {
            throw new UnexpectedValueException('H2.3b evidence schema differs from expected structure');
        }
        $hash = str_repeat('a', 64);
        $mysql("INSERT INTO evidence_reference (weg_id, source_type, document_version_id, locator, extracted_value, extraction_method, method_version, confidence_basis_points, source_sha256, absence_reason, created_by_id, created_at) VALUES (900000010, 'document_version', 1, 'page=2;bbox=10,20,30,40', '123.45', 'synthetic-parser', '1.0', NULL, '" . $hash . "', NULL, 900000001, NOW());");
        $mysql("INSERT INTO accounting_entry_evidence (accounting_entry_id, evidence_reference_id, weg_id, field_key, created_at) VALUES (1, 1, 900000010, 'amount', NOW());");
        $evidenceRows = mb_trim($mysql('SELECT CONCAT(e.weg_id, CHAR(58), e.source_type, CHAR(58), e.document_version_id, CHAR(58), e.extracted_value, CHAR(58), a.accounting_entry_id, CHAR(58), a.field_key) FROM evidence_reference e JOIN accounting_entry_evidence a ON a.evidence_reference_id=e.id;'));
        if ('900000010:document_version:1:123.45:1:amount' !== $evidenceRows) {
            throw new UnexpectedValueException('H2.3b evidence field provenance was not preserved');
        }
        $report['h23b_accounting_entry_evidence'] = ['reference_columns' => 13, 'link_columns' => 6, 'foreign_keys' => 6, 'synthetic_field_links' => 1, 'legacy_tables_preserved' => true];
        $currentSnapshot = $evidenceSnapshot;
    }
    if ($applyBankTransactions) {
        $stage = 'apply_h24a_bank_account_transactions';
        require_once $root . '/migrations/Version20261023_H24aBankAccountTransactions.php';
        $schema = new Doctrine\DBAL\Schema\Schema();
        foreach (['weg', 'user', 'evidence_reference', 'zahlung'] as $table) {
            $schema->createTable($table)->addColumn('id', 'integer');
        }
        foreach (DoctrineMigrations\Version20261023_H24aBankAccountTransactions::plannedSql($schema) as $statement) {
            $mysql($statement . ';');
        }
        $hash = str_repeat('b', 64);
        $mysql("INSERT INTO bank_account (weg_id, account_type, account_identity_hash, label, created_at, created_by_id) VALUES (900000010, 'hausgeld', '" . $hash . "', 'Synthetic checking', NOW(), 900000001);");
        $mysql("INSERT INTO bank_transaction (bank_account_id, source_type, source_sha256, source_row_key, amount_minor_units, currency, booking_date, value_date, bank_reference, counterparty_name, remittance_information, evidence_reference_id, legacy_payment_id, created_at, created_by_id) VALUES (1, 'csv', '" . str_repeat('a', 64) . "', 'row=7', -12345, 'EUR', '2026-01-05', NULL, NULL, 'Synthetic source', 'Bank fee sample', 1, NULL, NOW(), 900000001);");
        $bankSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $accountColumns = $bankSnapshot['columns']['bank_account'] ?? [];
        $transactionColumns = $bankSnapshot['columns']['bank_transaction'] ?? [];
        $transactionFks = $bankSnapshot['foreignKeys']['bank_transaction'] ?? [];
        $sourceIdentityIndex = $bankSnapshot['indexes']['bank_transaction']['UNIQ_BANK_TRANSACTION_IMPORT_ROW'] ?? [];
        $sourceIdentityColumns = array_column($sourceIdentityIndex, 2);
        $synthetic = mb_trim($mysql("SELECT CONCAT(b.account_type, CHAR(58), t.amount_minor_units, CHAR(58), t.currency, CHAR(58), IFNULL(t.bank_reference, 'NULL'), CHAR(58), t.evidence_reference_id) FROM bank_transaction t JOIN bank_account b ON b.id=t.bank_account_id;"));
        if (7 !== count($accountColumns) || 16 !== count($transactionColumns) || 4 !== count($transactionFks)
            || ['bank_account_id', 'source_type', 'source_sha256', 'source_row_key'] !== $sourceIdentityColumns
            || 'hausgeld:-12345:EUR:NULL:1' !== $synthetic) {
            throw new UnexpectedValueException('H2.4a bank transaction schema or synthetic import differs from expected structure');
        }
        $report['h24a_bank_account_transactions'] = ['account_columns' => 7, 'transaction_columns' => 16, 'transaction_foreign_keys' => 4, 'synthetic_signed_amount_minor_units' => -12345, 'synthetic_import_rows' => 1, 'identity_unique_per_source_row' => true];
        $currentSnapshot = $bankSnapshot;
    }
    if ($applySettlementAllocation) {
        $stage = 'apply_h24b_settlement_allocation';
        require_once $root . '/migrations/Version20261024_H24bSettlementAllocation.php';
        $schema = new Doctrine\DBAL\Schema\Schema();
        foreach (['weg', 'user', 'accounting_entry', 'bank_transaction'] as $table) {
            $schema->createTable($table)->addColumn('id', 'integer');
        }
        foreach (DoctrineMigrations\Version20261024_H24bSettlementAllocation::plannedSql($schema) as $statement) {
            $mysql($statement . ';');
        }
        $splitHash = str_repeat('c', 64);
        $mysql("INSERT INTO bank_transaction (bank_account_id, source_type, source_sha256, source_row_key, amount_minor_units, currency, booking_date, value_date, bank_reference, counterparty_name, remittance_information, evidence_reference_id, legacy_payment_id, created_at, created_by_id) VALUES (1, 'csv', '" . $splitHash . "', 'row=split-payment', -10000, 'EUR', '2026-01-06', NULL, NULL, 'Synthetic payer', 'Split payment', 1, NULL, NOW(), 900000001);");
        $mysql("INSERT INTO accounting_entry_payment_allocation (accounting_entry_id, bank_transaction_id, weg_id, bank_amount_minor_units, currency, status, revision, supersedes_id, created_by_id, created_at, reviewed_by_id, reviewed_at) VALUES (1, 2, 900000010, -6000, 'EUR', 'confirmed', 2, NULL, 900000001, NOW(), 900000001, NOW()), (1, 2, 900000010, -4000, 'EUR', 'confirmed', 2, NULL, 900000001, NOW(), 900000001, NOW()), (1, 2, 900000010, -1000, 'EUR', 'proposed', 1, NULL, 900000001, NOW(), NULL, NULL);");
        $allocationSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $allocationColumns = $allocationSnapshot['columns']['accounting_entry_payment_allocation'] ?? [];
        $allocationFks = $allocationSnapshot['foreignKeys']['accounting_entry_payment_allocation'] ?? [];
        $allocationTotals = mb_trim($mysql("SELECT CONCAT(COUNT(*), CHAR(58), SUM(CASE WHEN status='confirmed' THEN bank_amount_minor_units ELSE 0 END), CHAR(58), SUM(status='confirmed'), CHAR(58), SUM(status='proposed')) FROM accounting_entry_payment_allocation WHERE bank_transaction_id=2;"));
        if (13 !== count($allocationColumns) || 6 !== count($allocationFks) || '3:-10000:2:1' !== $allocationTotals) {
            throw new UnexpectedValueException('H2.4b allocation schema or confirmed 60/40 split differs from expected structure');
        }
        $report['h24b_settlement_allocation'] = ['columns' => 13, 'foreign_keys' => 6, 'synthetic_partial_allocations' => 2, 'synthetic_proposals_excluded' => 1, 'signed_confirmed_total_minor_units' => -10000, 'proposed_counted' => false];
        $currentSnapshot = $allocationSnapshot;
    }
    if ($applyBackfillBatch) {
        $stage = 'apply_h25b_backfill_batch';
        require_once $root . '/migrations/Version20261025_H25bLegacyBackfillBatch.php';
        $schema = new Doctrine\DBAL\Schema\Schema();
        foreach (['weg', 'accounting_period', 'user'] as $table) {
            $schema->createTable($table)->addColumn('id', 'integer');
        }
        foreach (DoctrineMigrations\Version20261025_H25bLegacyBackfillBatch::plannedSql($schema) as $statement) {
            $mysql($statement . ';');
        }
        $hash = str_repeat('d', 64);
        $mysql("INSERT INTO legacy_backfill_batch (batch_uuid, weg_id, accounting_period_id, plan_sha256, mapping_version, status, created_at, updated_at, approved_by_id) VALUES ('" . str_repeat('a', 32) . "', 900000010, 1, '" . $hash . "', '" . $hash . "', 'completed', NOW(), NOW(), 900000001);");
        $mysql("INSERT INTO legacy_backfill_batch_item (batch_id, source_type, source_id, source_sha256, operation_sha256, status, target_entity, target_id, reason_code, attempts, created_at, processed_at) VALUES (1, 'invoice', 1, '" . $hash . "', '" . $hash . "', 'applied', 'accounting_entry', 1, NULL, 1, NOW(), NOW());");
        $batchSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
        $batchColumns = $batchSnapshot['columns']['legacy_backfill_batch'] ?? [];
        $itemColumns = $batchSnapshot['columns']['legacy_backfill_batch_item'] ?? [];
        $batchFks = $batchSnapshot['foreignKeys']['legacy_backfill_batch'] ?? [];
        $itemFks = $batchSnapshot['foreignKeys']['legacy_backfill_batch_item'] ?? [];
        $synthetic = mb_trim($mysql('SELECT CONCAT(b.status, CHAR(58), i.status, CHAR(58), i.target_entity, CHAR(58), i.target_id) FROM legacy_backfill_batch b JOIN legacy_backfill_batch_item i ON i.batch_id=b.id;'));
        if (10 !== count($batchColumns) || 13 !== count($itemColumns) || 3 !== count($batchFks) || 1 !== count($itemFks) || 'completed:applied:accounting_entry:1' !== $synthetic) {
            throw new UnexpectedValueException('H2.5b batch schema or synthetic resume row differs from expected structure');
        }
        $report['h25b_backfill_batch'] = ['batch_columns' => 10, 'item_columns' => 13, 'foreign_keys' => 4, 'synthetic_applied_items' => 1];
        $currentSnapshot = $batchSnapshot;
    }
    $stage = 'build_orm_schema';
    $tableNames = array_keys($currentSnapshot['tables']);
    foreach ($tableNames as $tableName) {
        if (!preg_match('/^[a-z][a-z0-9_]*$/D', $tableName)) {
            throw new UnexpectedValueException('Invalid synthetic table name');
        }
    }
    if ([] !== $tableNames) {
        $quotedTables = array_map(static fn (string $name): string => '`' . $name . '`', $tableNames);
        $mysql('SET FOREIGN_KEY_CHECKS=0; DROP TABLE ' . implode(', ', $quotedTables) . '; SET FOREIGN_KEY_CHECKS=1;');
    }
    foreach ($inventory['orm_create_sql'] as $statement) {
        if (preg_match('/\b(?:DATABASE|USE|OUTFILE|INFILE)\b|\bSET\s+GLOBAL\b/i', $statement)) {
            throw new LogicException('ORM SQL outside isolated replay scope');
        }
        $mysql($statement . ';');
    }
    $stage = 'compare_orm_schema';
    $ormSnapshot = SchemaSnapshot::read(static fn (string $sql): string => $mysql($sql), $database);
    $report['schema_differences'] = SchemaSnapshot::differences($historicalSnapshot, $ormSnapshot, array_keys($inventory['orm_tables']));
    $report['semantic_schema_comparison'] = SchemaSnapshot::semanticDifferences($historicalSnapshot, $ormSnapshot, array_keys($inventory['orm_tables']));
    if ($applyCorrection) {
        $report['post_correction_semantic_comparison'] = SchemaSnapshot::semanticDifferences($currentSnapshot, $ormSnapshot, array_keys($inventory['orm_tables']));
    }
    $report['status'] = 'historical_replay_completed';
} catch (Throwable $exception) {
    $report['status'] = 'failed';
    $report['failed_stage'] = $stage;
    $report['error_class'] = $exception::class;
    if ('apply_h24a_bank_account_transactions' === $stage && $exception instanceof UnexpectedValueException) {
        $report['safe_diagnostic'] = $exception->getMessage();
    }
    // Process errors can include SQL and container stderr. Never emit their raw text.
    $report['error'] = 'Isolated replay failed; inspect the local execution context.';
} finally {
    $report['cleanup'] = 'no_schema_created';
    if ($created && $guarded) {
        try {
            if ($token !== mb_trim($mysql('SELECT token FROM _ha24_probe_guard;'))) {
                throw new LogicException('Ownership guard mismatch; refusing cleanup');
            }
            $mysql('DROP DATABASE `' . $database . '`;', true);
            $report['cleanup'] = 'owned_synthetic_schema_removed';
        } catch (Throwable $exception) {
            $report['cleanup'] = 'failed_schema_retained';
            $report['cleanup_error_class'] = $exception::class;
        }
    } elseif ($created) {
        $report['cleanup'] = 'unguarded_schema_retained';
    }
}

echo json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n";
exit('historical_replay_completed' === $report['status'] && 'owned_synthetic_schema_removed' === $report['cleanup'] ? 0 : 1);
