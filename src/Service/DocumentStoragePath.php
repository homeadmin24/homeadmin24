<?php

declare(strict_types=1);

namespace App\Service;

final class DocumentStoragePath
{
    private const UPLOAD_CATEGORIES = ['rechnungen', 'bank-statements', 'vertraege', 'protokolle', 'uploads'];

    public static function uploadDirectory(string $projectDir, string $category): string
    {
        if (!\in_array($category, self::UPLOAD_CATEGORIES, true)) {
            throw new \InvalidArgumentException('Ungültige Dokumentkategorie.');
        }
        $base = realpath($projectDir . '/data/dokumente');
        if (false === $base) {
            throw new \InvalidArgumentException('Dokumentverzeichnis nicht gefunden.');
        }
        $candidate = $base . \DIRECTORY_SEPARATOR . $category;
        if (!is_dir($candidate) && !mkdir($candidate, 0755)) {
            throw new \RuntimeException('Upload-Verzeichnis konnte nicht erstellt werden.');
        }
        $directory = realpath($candidate);
        if (false === $directory || \dirname($directory) !== $base || is_link($candidate)) {
            throw new \InvalidArgumentException('Ungültiges Upload-Verzeichnis.');
        }

        return $directory;
    }

    public static function existingFile(string $projectDir, ?string $relativePath): ?string
    {
        if (null === $relativePath || '' === $relativePath || str_starts_with($relativePath, '/')
            || str_contains($relativePath, '\\') || preg_match('/[\x00-\x1f]/', $relativePath)) {
            throw new \InvalidArgumentException('Ungültiger Dokumentpfad.');
        }
        foreach (explode('/', $relativePath) as $segment) {
            if ('' === $segment || '.' === $segment || '..' === $segment) {
                throw new \InvalidArgumentException('Ungültiger Dokumentpfad.');
            }
        }
        $base = realpath($projectDir . '/data/dokumente');
        if (false === $base) {
            return null;
        }
        $candidate = $base . \DIRECTORY_SEPARATOR . $relativePath;
        if (is_link($candidate)) {
            throw new \InvalidArgumentException('Symlink als Dokumentdatei nicht erlaubt.');
        }
        $resolved = realpath($candidate);
        if (false === $resolved) {
            return null;
        }
        if (!str_starts_with($resolved, $base . \DIRECTORY_SEPARATOR) || !is_file($resolved)) {
            throw new \InvalidArgumentException('Dokument liegt außerhalb des Verzeichnisses.');
        }

        return $resolved;
    }

    public static function requireExistingFile(string $projectDir, ?string $relativePath): string
    {
        $path = self::existingFile($projectDir, $relativePath);
        if (null === $path) {
            throw new \InvalidArgumentException('Dokumentdatei nicht gefunden.');
        }

        return $path;
    }
}
