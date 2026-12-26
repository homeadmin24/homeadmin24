<?php

declare(strict_types=1);

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/** Physical MySQL schema shape used only by the isolated migration probe. */
final class SchemaSnapshot
{
    /**
     * Build only the metadata inspected by the B0.2 migration. The source is a
     * fresh, owned synthetic schema; no application database is queried.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function migrationPreflightSchema(array $snapshot): Schema
    {
        $schema = new Schema();
        $needed = [
            'rechnung' => ['information'],
            'weg_einheit' => ['mieter'],
            'umlageschluessel_einheit' => ['id', 'umlageschluessel_id', 'weg_einheit_id', 'anteil'],
        ];
        foreach ($needed as $tableName => $columnNames) {
            if (!isset($snapshot['tables'][$tableName])) {
                continue;
            }
            $table = $schema->createTable($tableName);
            foreach ($columnNames as $columnName) {
                $definition = $snapshot['columns'][$tableName][$columnName] ?? null;
                if (null === $definition) {
                    continue;
                }
                $type = (string) $definition['type'];
                $options = ['notnull' => 'NO' === $definition['nullable']];
                if (preg_match('/^varchar\(([0-9]+)\)$/D', $type, $matches)) {
                    $doctrineType = Types::STRING;
                    $options['length'] = (int) $matches[1];
                } elseif (in_array($type, ['text', 'longtext'], true)) {
                    $doctrineType = Types::TEXT;
                    $options['length'] = 'text' === $type ? 65535 : null;
                } elseif ('int' === $type) {
                    $doctrineType = Types::INTEGER;
                } else {
                    throw new UnexpectedValueException('Unexpected synthetic column type');
                }
                $table->addColumn($columnName, $doctrineType, $options);
            }
            if ('umlageschluessel_einheit' === $tableName) {
                foreach ($snapshot['indexes'][$tableName] ?? [] as $name => $parts) {
                    $columns = array_map(static fn (array $part): string => $part[2], $parts);
                    if ('PRIMARY' === $name) {
                        $table->setPrimaryKey($columns);
                    } else {
                        $table->addIndex($columns, $name);
                    }
                }
                foreach ($snapshot['foreignKeys'][$tableName] ?? [] as $name => $parts) {
                    $columns = array_map(static fn (array $part): string => $part[0], $parts);
                    $foreignColumns = array_map(static fn (array $part): string => $part[3], $parts);
                    $table->addForeignKeyConstraint($parts[0][2], $columns, $foreignColumns, [], $name);
                }
            }
        }

        return $schema;
    }

    /**
     * @param callable(string): string $query
     *
     * @return array<string, mixed>
     */
    public static function read(callable $query, string $database): array
    {
        if (!preg_match('/^ha24_migration_probe_[a-f0-9]{16}$/D', $database)) {
            throw new InvalidArgumentException('Invalid probe schema');
        }

        $tables = [];
        foreach (self::rows($query("SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$database' AND TABLE_NAME != '_ha24_probe_guard' ORDER BY TABLE_NAME;"), 3) as [$table, $engine, $collation]) {
            $tables[$table] = ['engine' => $engine, 'collation' => $collation];
        }

        $columns = [];
        foreach (self::rows($query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COALESCE(COLUMN_DEFAULT, '<NULL>'), EXTRA, COALESCE(CHARACTER_SET_NAME, '-'), COALESCE(COLLATION_NAME, '-') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$database' AND TABLE_NAME != '_ha24_probe_guard' ORDER BY TABLE_NAME, ORDINAL_POSITION;"), 8) as [$table, $column, $type, $nullable, $default, $extra, $charset, $collation]) {
            $columns[$table][$column] = compact('type', 'nullable', 'default', 'extra', 'charset', 'collation');
        }

        $indexes = [];
        foreach (self::rows($query("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COALESCE(COLUMN_NAME, '-'), COALESCE(SUB_PART, 0), INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '$database' AND TABLE_NAME != '_ha24_probe_guard' ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;"), 7) as [$table, $name, $nonUnique, $position, $column, $prefixLength, $type]) {
            $indexes[$table][$name][] = [$nonUnique, $position, $column, $prefixLength, $type];
        }

        $foreignKeys = [];
        foreach (self::rows($query("SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.ORDINAL_POSITION, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA = '$database' AND k.REFERENCED_TABLE_SCHEMA = '$database' ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION;"), 8) as [$table, $name, $column, $position, $targetTable, $targetColumn, $onUpdate, $onDelete]) {
            $foreignKeys[$table][$name][] = [$column, $position, $targetTable, $targetColumn, $onUpdate, $onDelete];
        }

        return compact('tables', 'columns', 'indexes', 'foreignKeys');
    }

    /**
     * @param array<string, mixed> $historical
     * @param array<string, mixed> $expected
     * @param list<string>         $ormTables
     *
     * @return list<array{path: string, historical: mixed, orm: mixed}>
     */
    public static function differences(array $historical, array $expected, array $ormTables): array
    {
        $differences = [];
        foreach (['tables', 'columns', 'indexes', 'foreignKeys'] as $kind) {
            foreach ($ormTables as $table) {
                $old = $historical[$kind][$table] ?? null;
                $new = $expected[$kind][$table] ?? null;
                if (null === $old && null === $new) {
                    continue;
                }
                if (!is_array($old) || !is_array($new)) {
                    $differences[] = ['path' => "$kind.$table", 'historical' => $old, 'orm' => $new];
                    continue;
                }
                foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
                    $before = $old[$key] ?? null;
                    $after = $new[$key] ?? null;
                    if ($before !== $after) {
                        $differences[] = ['path' => "$kind.$table.$key", 'historical' => $before, 'orm' => $after];
                    }
                }
            }
        }

        return $differences;
    }

    /**
     * Ignore MySQL boolean display widths and generated constraint names, but
     * keep actual defaults, text capacity, index coverage and FK actions.
     * Historical extras are reported separately; the probe never drops them.
     *
     * @param array<string, mixed> $historical
     * @param array<string, mixed> $expected
     * @param list<string>         $ormTables
     *
     * @return array{required_differences: list<array{path: string, historical: mixed, orm: mixed}>, historical_extras: list<array{path: string, historical: mixed}>}
     */
    public static function semanticDifferences(array $historical, array $expected, array $ormTables): array
    {
        $required = [];
        $extras = [];
        foreach ($ormTables as $table) {
            if (!isset($historical['tables'][$table])) {
                $required[] = ['path' => "tables.$table", 'historical' => null, 'orm' => $expected['tables'][$table] ?? null];
                continue;
            }
            if ($historical['tables'][$table] !== ($expected['tables'][$table] ?? null)) {
                $required[] = ['path' => "tables.$table.options", 'historical' => $historical['tables'][$table], 'orm' => $expected['tables'][$table] ?? null];
            }
            foreach ($expected['columns'][$table] ?? [] as $column => $definition) {
                $old = $historical['columns'][$table][$column] ?? null;
                if (is_array($old) && is_array($definition)) {
                    $old['type'] = preg_replace('/^tinyint\(1\)$/', 'tinyint', $old['type']);
                    $definition['type'] = preg_replace('/^tinyint\(1\)$/', 'tinyint', $definition['type']);
                }
                if ($old !== $definition) {
                    $required[] = ['path' => "columns.$table.$column", 'historical' => $old, 'orm' => $definition];
                }
            }
            foreach (['indexes', 'foreignKeys'] as $kind) {
                $oldSignatures = self::signatures($historical[$kind][$table] ?? []);
                $newSignatures = self::signatures($expected[$kind][$table] ?? []);
                foreach ($newSignatures as $signature => $count) {
                    if (($oldSignatures[$signature] ?? 0) < $count) {
                        $required[] = ['path' => "$kind.$table", 'historical' => $oldSignatures, 'orm' => $newSignatures];
                        break;
                    }
                }
                foreach ($oldSignatures as $signature => $count) {
                    if (($newSignatures[$signature] ?? 0) < $count) {
                        $extras[] = ['path' => "$kind.$table", 'historical' => $oldSignatures];
                        break;
                    }
                }
            }
        }

        return ['required_differences' => $required, 'historical_extras' => $extras];
    }

    /**
     * @param array<string, list<list<string>>> $namedStructures
     *
     * @return array<string, int>
     */
    private static function signatures(array $namedStructures): array
    {
        $signatures = [];
        foreach ($namedStructures as $parts) {
            $key = json_encode($parts, \JSON_THROW_ON_ERROR);
            $signatures[$key] = ($signatures[$key] ?? 0) + 1;
        }
        ksort($signatures);

        return $signatures;
    }

    /** @return list<list<string>> */
    private static function rows(string $output, int $width): array
    {
        if ('' === mb_trim($output)) {
            return [];
        }
        $rows = [];
        foreach (explode("\n", mb_trim($output)) as $line) {
            $fields = explode("\t", $line);
            if ($width !== count($fields)) {
                throw new UnexpectedValueException('Invalid schema metadata row');
            }
            $rows[] = $fields;
        }

        return $rows;
    }
}
