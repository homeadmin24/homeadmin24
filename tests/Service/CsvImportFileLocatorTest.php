<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\CsvImportFileLocator;
use PHPUnit\Framework\TestCase;

final class CsvImportFileLocatorTest extends TestCase
{
    public function testOnlyRegularFilesInBankStatementDirectoryResolve(): void
    {
        $root = sys_get_temp_dir() . '/ha24-csv-locator-' . bin2hex(random_bytes(8));
        $directory = $root . '/data/dokumente/bank-statements';
        self::assertTrue(mkdir($directory, 0700, true));
        $file = $directory . '/synthetic-123.csv';
        $outside = $root . '/outside.csv';
        file_put_contents($file, "date;amount\n2025-01-01;1,00\n");
        file_put_contents($outside, "private synthetic sentinel\n");
        symlink($outside, $directory . '/linked.csv');
        try {
            self::assertSame(realpath($file), CsvImportFileLocator::resolve($root, 'synthetic-123.csv'));
            $rejected = 0;
            foreach (['../outside.csv', 'linked.csv', 'absent.csv', 'nested/file.csv', 'synthetic-123.php', ''] as $invalid) {
                try {
                    CsvImportFileLocator::resolve($root, $invalid);
                    self::fail('Accepted invalid filename: ' . $invalid);
                } catch (\InvalidArgumentException) {
                    ++$rejected;
                }
            }
            self::assertSame(6, $rejected);
        } finally {
            unlink($directory . '/linked.csv');
            unlink($file);
            unlink($outside);
            rmdir($directory);
            rmdir($root . '/data/dokumente');
            rmdir($root . '/data');
            rmdir($root);
        }
    }
}
