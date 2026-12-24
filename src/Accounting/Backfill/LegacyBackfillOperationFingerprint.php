<?php

declare(strict_types=1);

namespace App\Accounting\Backfill;

/** Stable integrity hash for an explicitly reviewed per-source operation. */
final class LegacyBackfillOperationFingerprint
{
    /** @param array<string, mixed> $operation */
    public static function hash(array $operation): string
    {
        unset($operation['operation_sha256']);
        $canonical = self::canonicalize($operation);

        return hash('sha256', json_encode($canonical, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::canonicalize(...), $value);
        }
        ksort($value, \SORT_STRING);

        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }

        return $value;
    }
}
