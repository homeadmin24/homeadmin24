<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Exception\DocumentVersionConflict;
use App\Service\Accounting\DocumentVersionStorage;
use PHPUnit\Framework\TestCase;

final class DocumentVersionStorageTest extends TestCase
{
    private string $projectDir;
    private string $sourceFile;
    private DocumentVersionStorage $storage;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/ha24-document-version-' . bin2hex(random_bytes(8));
        $this->sourceFile = $this->projectDir . '/data/dokumente/uploads/source.pdf';
        mkdir(\dirname($this->sourceFile), 0700, true);
        file_put_contents($this->sourceFile, 'original PDF bytes');
        $this->storage = new DocumentVersionStorage($this->projectDir);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->projectDir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->projectDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->projectDir);
    }

    public function testVersionBytesAreCopiedAndLaterSourceChangesDoNotRewriteThem(): void
    {
        $hash = hash_file('sha256', $this->sourceFile);
        self::assertIsString($hash);
        $stored = $this->storage->store($this->sourceFile, 12, 1, $hash);
        self::assertTrue($stored->created);
        $repeat = $this->storage->store($this->sourceFile, 12, 1, $hash);
        self::assertFalse($repeat->created);
        self::assertSame($stored->storageKey, $repeat->storageKey);
        $versionPath = $this->storage->file($stored->storageKey, $hash);
        file_put_contents($this->sourceFile, 'replacement PDF bytes');
        $secondHash = hash_file('sha256', $this->sourceFile);
        self::assertIsString($secondHash);
        $second = $this->storage->store($this->sourceFile, 12, 2, $secondHash);

        self::assertSame('original PDF bytes', file_get_contents($versionPath));
        self::assertSame('replacement PDF bytes', file_get_contents($this->storage->file($second->storageKey, $secondHash)));
        self::assertNotSame($stored->storageKey, $second->storageKey);
        self::assertFileExists($this->sourceFile);
    }

    public function testIdenticalBytesForDifferentDocumentsHaveDifferentKeys(): void
    {
        $hash = hash_file('sha256', $this->sourceFile);
        self::assertIsString($hash);
        $one = $this->storage->store($this->sourceFile, 12, 1, $hash);
        $two = $this->storage->store($this->sourceFile, 13, 1, $hash);

        self::assertNotSame($one->storageKey, $two->storageKey);
    }

    public function testChangedStoredBytesAreDetectedInsteadOfReturned(): void
    {
        $hash = hash_file('sha256', $this->sourceFile);
        self::assertIsString($hash);
        $stored = $this->storage->store($this->sourceFile, 12, 1, $hash);
        file_put_contents($this->storage->file($stored->storageKey, $hash), 'tampered');

        $this->expectException(DocumentVersionConflict::class);
        $this->storage->file($stored->storageKey, $hash);
    }
}
