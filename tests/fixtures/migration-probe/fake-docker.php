<?php

declare(strict_types=1);

// Offline process double: never launches Docker, a shell, or a database client.
$stateFile = getenv('HA24_FAKE_DOCKER_STATE');
if (false === $stateFile || '' === $stateFile) {
    exit(90);
}
$state = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true, 512, \JSON_THROW_ON_ERROR) : ['operations' => []];
$input = stream_get_contents(\STDIN);
$command = $argv[6] ?? '';
$scenario = getenv('HA24_FAKE_DOCKER_SCENARIO');
if (str_contains($command, 'HA24_LOCAL_ROOT_PASSWORD')) {
    [$password, $input] = explode("\n", $input, 2);
    if ('synthetic-root-password' !== $password || str_contains($command, $password)) {
        exit(96);
    }
}
if (str_contains($command, 'HA24_PROBE_PASSWORD')) {
    [$password, $input] = explode("\n", $input, 2);
    if (('wrapper_success' === $scenario ? !preg_match('/^[a-f0-9]{64}$/D', $password) : str_repeat('a', 64) !== $password)
        || str_contains($command, $password)
        || !preg_match('/--user=ha24_probe_[a-f0-9]{8}(?: |$)/', $command)) {
        exit(95);
    }
}
$sql = mb_trim($input);
if (['exec', '-i', 'homeadmin24-mysql-1', 'sh', '-c'] !== array_slice($argv, 1, 5)) {
    exit(91);
}
$operation = 'migration';
$output = '';
$failure = false;
if (str_starts_with($sql, 'CREATE USER ')) {
    $operation = 'create_user';
} elseif (str_starts_with($sql, 'GRANT ALL PRIVILEGES ON ')) {
    $operation = 'grant_user';
    if (!str_contains($sql, 'ha24\\_migration\\_probe\\_%')) {
        exit(97);
    }
} elseif (str_starts_with($sql, 'DROP USER ')) {
    $operation = 'drop_user';
} elseif ('SELECT VERSION();' === $sql) {
    $operation = 'version';
    $output = "9.5.0-synthetic\n";
    $failure = 'connect_failure' === $scenario;
} elseif (preg_match('/^CREATE DATABASE `(ha24_migration_probe_[a-f0-9]{16})`/', $sql, $match)) {
    $operation = 'create';
    $state['schema'] = $match[1];
    $failure = 'create_failure' === $scenario;
} elseif (str_starts_with($sql, 'CREATE TABLE _ha24_probe_guard')) {
    $operation = 'guard';
    if (!preg_match("/VALUES \\('([a-f0-9]{32})'\\)/", $sql, $match)) {
        exit(92);
    }
    $state['token'] = $match[1];
    $failure = 'guard_failure' === $scenario;
} elseif (str_starts_with($sql, 'SELECT TABLE_NAME')) {
    $operation = 'metadata';
// Empty metadata is intentional: missing ORM columns must still be reported.
} elseif ('SELECT token FROM _ha24_probe_guard;' === $sql) {
    $operation = 'ownership';
    $output = 'ownership_mismatch' === $scenario ? "different-owner\n" : $state['token'] . "\n";
} elseif (preg_match('/^DROP DATABASE `(ha24_migration_probe_[a-f0-9]{16})`;$/D', $sql, $match)) {
    $operation = 'drop';
    if (($state['schema'] ?? null) !== $match[1]) {
        exit(93);
    }
} else {
    $failure = 'migration_failure' === $scenario;
}
if (!in_array($operation, ['version', 'create', 'drop', 'create_user', 'grant_user', 'drop_user'], true)
    && !str_ends_with($command, '--database=' . ($state['schema'] ?? 'invalid'))) {
    exit(94);
}
$state['operations'][] = $operation;
file_put_contents($stateFile, json_encode($state, \JSON_THROW_ON_ERROR));
if ($failure) {
    fwrite(\STDERR, "SYNTHETIC_SENSITIVE_DIAGNOSTIC_DO_NOT_LOG\n");
    exit(1);
}
echo $output;
