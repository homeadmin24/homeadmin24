<?php

declare(strict_types=1);

// No DB migrations, deployments, provider calls or Composer install hooks.
$root = dirname(__DIR__);
if (\PHP_VERSION_ID < 80401) {
    fwrite(\STDERR, "Quality checks require PHP >= 8.4.1\n");
    exit(2);
}
if (!chdir($root)) {
    throw new RuntimeException('Cannot enter project directory');
}
$commands = [
    [\PHP_BINARY, 'vendor/bin/phpunit'],
    [\PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '--configuration=phpstan.dist.neon', '--debug', '--no-progress', '--memory-limit=512M'],
    [\PHP_BINARY, 'vendor/bin/php-cs-fixer', 'fix', '--config=.php-cs-fixer.dist.php', '--dry-run', '--diff', '--sequential'],
];
foreach ($commands as $command) {
    passthru(implode(' ', array_map('escapeshellarg', $command)), $exitCode);
    if (0 !== $exitCode) {
        exit($exitCode);
    }
}
