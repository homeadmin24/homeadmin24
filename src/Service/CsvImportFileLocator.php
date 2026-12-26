<?php

declare(strict_types=1);

namespace App\Service;

final class CsvImportFileLocator
{
    public static function resolve(string $projectDir, string $filename): string
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*\.csv$/D', $filename)) {
            throw new \InvalidArgumentException('Ungültiger CSV-Dateiname.');
        }

        $directory = realpath($projectDir . '/data/dokumente/bank-statements');
        if (false === $directory) {
            throw new \InvalidArgumentException('CSV-Datei nicht gefunden.');
        }
        $candidate = $directory . \DIRECTORY_SEPARATOR . $filename;
        $path = realpath($candidate);
        if (false === $path || is_link($candidate) || !is_file($path)
            || \dirname($path) !== $directory) {
            throw new \InvalidArgumentException('CSV-Datei nicht gefunden.');
        }

        return $path;
    }
}
