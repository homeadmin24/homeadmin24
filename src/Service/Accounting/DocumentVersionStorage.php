<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Exception\DocumentVersionConflict;
use App\Accounting\Value\StoredDocumentVersionFile;

final readonly class DocumentVersionStorage
{
    public function __construct(private string $projectDir)
    {
    }

    /** Store bytes under a content-addressed, create-only key. */
    public function store(string $sourcePath, int $documentId, int $version, string $sha256): StoredDocumentVersionFile
    {
        if ($documentId <= 0 || $version <= 0 || 1 !== preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
            throw new \InvalidArgumentException('Invalid immutable document identity.');
        }
        $directory = $this->versionDirectory($documentId);
        $key = \sprintf('versions/%d/%d-%s.bin', $documentId, $version, $sha256);
        $destination = $directory . \DIRECTORY_SEPARATOR . $version . '-' . $sha256 . '.bin';
        if ($this->pathExistsIncludingLinks($destination)) {
            $this->assertStoredHash($destination, $sha256);

            return new StoredDocumentVersionFile($key, false);
        }

        $temporary = tempnam($directory, '.version-');
        if (false === $temporary) {
            throw new \RuntimeException('Could not stage immutable document bytes.');
        }
        try {
            if (!copy($sourcePath, $temporary) || $sha256 !== hash_file('sha256', $temporary)) {
                throw new DocumentVersionConflict('Document bytes changed while a version was being copied.');
            }
            chmod($temporary, 0600);
            if (!link($temporary, $destination)) {
                if ($this->pathExistsIncludingLinks($destination)) {
                    $this->assertStoredHash($destination, $sha256);

                    return new StoredDocumentVersionFile($key, false);
                }
                throw new \RuntimeException('Could not create immutable document version.');
            }
        } finally {
            unlink($temporary);
        }

        return new StoredDocumentVersionFile($key, true);
    }

    public function file(string $storageKey, string $expectedHash): string
    {
        if (1 !== preg_match('/^versions\/([1-9][0-9]*)\/([1-9][0-9]*)-([a-f0-9]{64})\.bin$/D', $storageKey, $matches)
            || $expectedHash !== $matches[3]) {
            throw new \InvalidArgumentException('Invalid document version storage key.');
        }
        $directory = $this->versionDirectory((int) $matches[1], false);
        $path = $directory . \DIRECTORY_SEPARATOR . $matches[2] . '-' . $matches[3] . '.bin';
        $this->assertStoredHash($path, $expectedHash);

        return $path;
    }

    public function removeIfHashMatches(string $storageKey, string $expectedHash): void
    {
        $path = $this->file($storageKey, $expectedHash);
        if (!unlink($path)) {
            throw new \RuntimeException('Could not remove an unreferenced staged document version.');
        }
    }

    private function versionDirectory(int $documentId, bool $create = true): string
    {
        $root = realpath($this->projectDir . '/data/dokumente');
        if (false === $root || is_link($this->projectDir . '/data/dokumente')) {
            throw new \InvalidArgumentException('Document storage root is missing or unsafe.');
        }
        $versions = $root . \DIRECTORY_SEPARATOR . 'versions';
        if ($create && !is_dir($versions) && !mkdir($versions, 0700) && !is_dir($versions)) {
            throw new \RuntimeException('Could not create immutable document storage.');
        }
        if (is_link($versions) || !is_dir($versions) || realpath($versions) !== $versions) {
            throw new \InvalidArgumentException('Immutable document storage path is unsafe.');
        }
        $documentDirectory = $versions . \DIRECTORY_SEPARATOR . $documentId;
        if ($create && !is_dir($documentDirectory) && !mkdir($documentDirectory, 0700) && !is_dir($documentDirectory)) {
            throw new \RuntimeException('Could not create document version directory.');
        }
        if (is_link($documentDirectory) || !is_dir($documentDirectory) || realpath($documentDirectory) !== $documentDirectory
            || \dirname($documentDirectory) !== $versions) {
            throw new \InvalidArgumentException('Document version directory is unsafe.');
        }

        return $documentDirectory;
    }

    private function assertStoredHash(string $path, string $expectedHash): void
    {
        if (is_link($path) || !is_file($path) || $expectedHash !== hash_file('sha256', $path)) {
            throw new DocumentVersionConflict('Stored document version is missing, unsafe, or has changed bytes.');
        }
    }

    /** @phpstan-impure */
    private function pathExistsIncludingLinks(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }
}
