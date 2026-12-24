<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class QualityRunnerTest extends TestCase
{
    /** @dataProvider exitProvider */
    public function testGatePropagatesExitAndStopsAtFirstFailure(int $unitExit, int $analysisExit, int $styleExit, int $expectedExit, string $expectedTrace): void
    {
        $base = tempnam(sys_get_temp_dir(), 'ha24_quality_');
        if (false === $base) {
            throw new \RuntimeException('Cannot allocate synthetic test directory');
        }
        unlink($base);
        mkdir($base, 0700);
        mkdir($base . '/bin', 0700);
        mkdir($base . '/vendor', 0700);
        mkdir($base . '/vendor/bin', 0700);
        $files = [$base . '/bin/check-quality.php', $base . '/vendor/bin/phpunit',
            $base . '/vendor/bin/phpstan', $base . '/vendor/bin/php-cs-fixer', $base . '/trace'];
        try {
            copy(__DIR__ . '/../../bin/check-quality.php', $files[0]);
            foreach (['phpunit' => $unitExit, 'phpstan' => $analysisExit, 'php-cs-fixer' => $styleExit] as $name => $exit) {
                file_put_contents($base . '/vendor/bin/' . $name,
                    '<?php file_put_contents("trace", ' . var_export($name . "\n", true) . ', FILE_APPEND); exit(' . $exit . ');');
            }
            $process = new Process([\PHP_BINARY, $files[0]]);
            $process->run();
            $this->assertSame($expectedExit, $process->getExitCode());
            $this->assertSame($expectedTrace, file_get_contents($base . '/trace'));
        } finally {
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($base . '/vendor/bin');
            rmdir($base . '/vendor');
            rmdir($base . '/bin');
            rmdir($base);
        }
    }

    /** @return array<string, array{int, int, int, int, string}> */
    public function exitProvider(): array
    {
        return ['unit failure' => [1, 0, 0, 1, "phpunit\n"],
            'analysis failure' => [0, 2, 0, 2, "phpunit\nphpstan\n"],
            'style failure' => [0, 0, 8, 8, "phpunit\nphpstan\nphp-cs-fixer\n"],
            'all pass' => [0, 0, 0, 0, "phpunit\nphpstan\nphp-cs-fixer\n"]];
    }
}
