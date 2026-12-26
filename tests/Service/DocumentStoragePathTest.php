<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\DocumentStoragePath;
use PHPUnit\Framework\TestCase;

final class DocumentStoragePathTest extends TestCase
{
    public function testUploadsStayInKnownCategoryDirectory(): void
    {
        $root = sys_get_temp_dir() . '/ha24-doc-storage-' . bin2hex(random_bytes(8));
        $base = $root . '/data/dokumente';
        self::assertTrue(mkdir($base, 0700, true));
        mkdir($root . '/outside', 0700);
        symlink($root . '/outside', $base . '/uploads');
        try {
            self::assertSame(realpath($base) . '/rechnungen', DocumentStoragePath::uploadDirectory($root, 'rechnungen'));
            foreach (['../outside', 'hausgeldabrechnung', '/tmp', 'uploads'] as $invalid) {
                try {
                    DocumentStoragePath::uploadDirectory($root, $invalid);
                    self::fail('Accepted unsafe category: ' . $invalid);
                } catch (\InvalidArgumentException) {
                    // Category allowlist and symlink protection are both required.
                }
            }
        } finally {
            unlink($base . '/uploads');
            rmdir($base . '/rechnungen');
            rmdir($root . '/outside');
            rmdir($base);
            rmdir($root . '/data');
            rmdir($root);
        }
    }

    public function testExistingFilesCannotEscapeOrFollowSymlinks(): void
    {
        $root = sys_get_temp_dir() . '/ha24-doc-storage-' . bin2hex(random_bytes(8));
        $base = $root . '/data/dokumente';
        self::assertTrue(mkdir($base . '/hausgeldabrechnung', 0700, true));
        mkdir($root . '/outside', 0700);
        $file = $base . '/hausgeldabrechnung/synthetic-2025.pdf';
        file_put_contents($file, '%PDF-synthetic');
        file_put_contents($root . '/outside/private.pdf', '%PDF-private-synthetic');
        symlink($root . '/outside/private.pdf', $base . '/linked.pdf');
        symlink($root . '/outside', $base . '/linked-dir');
        try {
            self::assertSame(realpath($file), DocumentStoragePath::existingFile($root, 'hausgeldabrechnung/synthetic-2025.pdf'));
            self::assertNull(DocumentStoragePath::existingFile($root, 'hausgeldabrechnung/missing.pdf'));
            foreach (['../outside/private.pdf', 'linked.pdf', 'linked-dir/private.pdf', '/etc/passwd', 'hausgeldabrechnung//synthetic-2025.pdf', 'hausgeldabrechnung/./synthetic-2025.pdf', 'hausgeldabrechnung\\synthetic-2025.pdf'] as $invalid) {
                try {
                    DocumentStoragePath::existingFile($root, $invalid);
                    self::fail('Accepted unsafe path: ' . $invalid);
                } catch (\InvalidArgumentException) {
                    // No outside or alternate target can be read or removed.
                }
            }
        } finally {
            unlink($base . '/linked-dir');
            unlink($base . '/linked.pdf');
            unlink($file);
            unlink($root . '/outside/private.pdf');
            rmdir($base . '/hausgeldabrechnung');
            rmdir($root . '/outside');
            rmdir($base);
            rmdir($root . '/data');
            rmdir($root);
        }
    }
}
