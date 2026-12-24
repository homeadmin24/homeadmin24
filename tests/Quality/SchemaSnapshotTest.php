<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/tools/diagnostics/SchemaSnapshot.php';

final class SchemaSnapshotTest extends TestCase
{
    public function testSemanticComparisonIgnoresNamesAndBooleanWidthButKeepsFkActionsAndDefaults(): void
    {
        $column = ['type' => 'tinyint(1)', 'nullable' => 'NO', 'default' => '0', 'extra' => '', 'charset' => '-', 'collation' => '-'];
        $old = [
            'tables' => ['entry' => ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci']],
            'columns' => ['entry' => ['approved' => $column, 'note' => ['type' => 'text', 'nullable' => 'YES', 'default' => '<NULL>', 'extra' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']]],
            'indexes' => ['entry' => ['IDX_OLD' => [['1', '1', 'owner_id', '0', 'BTREE']], 'IDX_EXTRA' => [['1', '1', 'approved', '0', 'BTREE']]]],
            'foreignKeys' => ['entry' => ['FK_OLD' => [['owner_id', '1', 'owner', 'id', 'NO ACTION', 'CASCADE']]]],
        ];
        $expected = [
            'tables' => $old['tables'],
            'columns' => ['entry' => ['approved' => array_replace($column, ['type' => 'tinyint']), 'note' => ['type' => 'longtext', 'nullable' => 'YES', 'default' => '<NULL>', 'extra' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']]],
            'indexes' => ['entry' => ['IDX_NEW' => [['1', '1', 'owner_id', '0', 'BTREE']]]],
            'foreignKeys' => ['entry' => ['FK_NEW' => [['owner_id', '1', 'owner', 'id', 'NO ACTION', 'NO ACTION']]]],
        ];

        $comparison = \SchemaSnapshot::semanticDifferences($old, $expected, ['entry']);
        self::assertSame(['columns.entry.note', 'foreignKeys.entry'], array_column($comparison['required_differences'], 'path'));
        self::assertSame(['indexes.entry', 'foreignKeys.entry'], array_column($comparison['historical_extras'], 'path'));
    }
}
