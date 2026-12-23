<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner;

use Yii;

/**
 * The database schema the module relies on, checked against the real
 * database of the HumHub installation under test.
 *
 * - The tables of the module, as its migrations create them: columns (type,
 *   size, null, default), indexes, foreign keys, engine and collation. A
 *   fresh install and an update from an earlier version must give the same
 *   schema.
 * - The columns of HumHub tables that the module reads or writes (file,
 *   file_history, user): a new HumHub version that renames, drops or
 *   shrinks one of them breaks the module, and the module catches database
 *   errors to keep uploads working, so without this check the break would
 *   only show as entries in the HumHub error log.
 *
 * When a new migration of the module changes a table, update MODULE_TABLES
 * in the same commit.
 */
final class SchemaContract
{
    /**
     * column => [type, size or null, unsigned, null allowed, default]
     * Types are the DATA_TYPE of information_schema.
     */
    public const MODULE_TABLES = [
        'metadata_cleaner_log' => [
            'columns' => [
                'id' => ['int', null, false, false, null],
                'file_id' => ['int', null, false, true, null],
                'file_guid' => ['varchar', 45, false, true, null],
                'file_name' => ['varchar', 255, false, true, null],
                'mime_type' => ['varchar', 150, false, true, null],
                'size_before' => ['bigint', null, false, true, null],
                'size_after' => ['bigint', null, false, true, null],
                'status' => ['varchar', 16, false, false, 'cleaned'],
                'error' => ['varchar', 255, false, true, null],
                'format' => ['varchar', 16, false, true, null],
                'source' => ['varchar', 16, false, false, null],
                'metadata' => ['text', null, false, true, null],
                'created_by' => ['int', null, false, true, null],
                'created_at' => ['datetime', null, false, false, null],
                'content_hash' => ['varchar', 40, false, true, null],
            ],
            'primaryKey' => ['id'],
            // name => [columns, unique]
            'indexes' => [
                'idx_metadata_cleaner_log_created_at' => [['created_at'], false],
                'idx_metadata_cleaner_log_status' => [['status'], false],
                'idx_metadata_cleaner_log_file_id' => [['file_id'], false],
                'idx_metadata_cleaner_log_content_hash' => [['content_hash'], false],
            ],
            // name => [column, referenced table, referenced column, on delete, on update]
            'foreignKeys' => [
                'fk_metadata_cleaner_log_file' => ['file_id', 'file', 'id', 'SET NULL', 'CASCADE'],
                'fk_metadata_cleaner_log_user' => ['created_by', 'user', 'id', 'SET NULL', 'CASCADE'],
            ],
        ],
        'metadata_cleaner_stats' => [
            'columns' => [
                'id' => ['int', null, false, false, null],
                'year_month' => ['varchar', 7, false, false, null],
                'format' => ['varchar', 16, false, false, ''],
                'status' => ['varchar', 16, false, false, null],
                'total' => ['int', null, true, false, '0'],
                'bytes_saved' => ['bigint', null, false, false, '0'],
            ],
            'primaryKey' => ['id'],
            'indexes' => [
                'idx_metadata_cleaner_stats_bucket' => [['year_month', 'format', 'status'], true],
            ],
            'foreignKeys' => [],
        ],
    ];

    /**
     * HumHub columns used by the module: column => [accepted types, minimum
     * size for strings or null]. Several types are accepted where the module
     * works with either (file.size is a varchar in HumHub 1.19).
     */
    public const CORE_COLUMNS = [
        'file' => [
            'id' => [['int'], null],
            'guid' => [['varchar', 'char'], 36],
            'file_name' => [['varchar', 'text'], 255],
            'mime_type' => [['varchar', 'text'], 100],
            'size' => [['varchar', 'int', 'bigint'], 10],
            'hash_sha1' => [['varchar', 'char'], 40],
            'object_model' => [['varchar', 'text'], 100],
            'object_id' => [['varchar', 'int', 'bigint'], 10],
            'created_by' => [['int'], null],
            'updated_by' => [['int'], null],
            'created_at' => [['datetime', 'timestamp'], null],
        ],
        'file_history' => [
            'id' => [['int'], null],
            'file_id' => [['int'], null],
            'size' => [['varchar', 'int', 'bigint'], 10],
            'hash_sha1' => [['varchar', 'char'], 40],
        ],
        'user' => [
            'id' => [['int'], null],
        ],
        'setting' => [
            'name' => [['varchar'], 50],
            'value' => [['text', 'mediumtext', 'longtext', 'varchar'], null],
            'module_id' => [['varchar'], 50],
        ],
    ];

    /**
     * Differences between the expected and the actual schema, as readable
     * lines; empty when the schema matches.
     *
     * @return string[]
     */
    public static function moduleTableProblems(): array
    {
        $problems = [];
        $reference = self::tableInfo('file');
        foreach (self::MODULE_TABLES as $table => $expected) {
            $info = self::tableInfo($table);
            if ($info === null) {
                $problems[] = "$table: table missing";
                continue;
            }
            if ($reference !== null) {
                // Same engine and collation as the HumHub tables (HumHub's
                // standard table options).
                foreach (['ENGINE', 'TABLE_COLLATION'] as $key) {
                    if (strcasecmp((string)$info[$key], (string)$reference[$key]) !== 0) {
                        $problems[] = "$table: $key {$info[$key]}, HumHub tables use {$reference[$key]}";
                    }
                }
            }

            $columns = self::columns($table);
            foreach ($expected['columns'] as $name => $spec) {
                if (!isset($columns[$name])) {
                    $problems[] = "$table.$name: column missing";
                    continue;
                }
                $actual = $columns[$name];
                if ($actual !== $spec) {
                    $problems[] = "$table.$name: expected " . json_encode($spec) . ', found ' . json_encode($actual);
                }
            }
            foreach (array_diff(array_keys($columns), array_keys($expected['columns'])) as $extra) {
                $problems[] = "$table.$extra: column not in the contract (add it to SchemaContract)";
            }

            $indexes = self::indexes($table);
            $primary = $indexes['PRIMARY'][0] ?? [];
            if ($primary !== $expected['primaryKey']) {
                $problems[] = "$table: primary key " . json_encode($primary);
            }
            unset($indexes['PRIMARY']);
            $foreignKeys = self::foreignKeys($table);
            foreach ($expected['indexes'] as $name => $spec) {
                if (($indexes[$name] ?? null) !== $spec) {
                    $problems[] = "$table: index $name expected " . json_encode($spec) . ', found ' . json_encode($indexes[$name] ?? null);
                }
            }
            foreach ($indexes as $name => $spec) {
                // MySQL and MariaDB add an index for a foreign key column
                // that has none, named after the key.
                if (!isset($expected['indexes'][$name]) && !isset($foreignKeys[$name])) {
                    $problems[] = "$table: index $name not in the contract";
                }
            }
            if ($foreignKeys !== $expected['foreignKeys']) {
                $problems[] = "$table: foreign keys expected " . json_encode($expected['foreignKeys']) . ', found ' . json_encode($foreignKeys);
            }
            foreach ($expected['foreignKeys'] as [$column, $refTable, $refColumn]) {
                $own = self::columns($table)[$column] ?? null;
                $ref = self::columns($refTable)[$refColumn] ?? null;
                if ($own !== null && $ref !== null && ($own[0] !== $ref[0] || $own[2] !== $ref[2])) {
                    $problems[] = "$table.$column: type " . json_encode($own) . " differs from $refTable.$refColumn " . json_encode($ref);
                }
            }
        }

        return $problems;
    }

    /**
     * @return string[]
     */
    public static function coreColumnProblems(): array
    {
        $problems = [];
        foreach (self::CORE_COLUMNS as $table => $expected) {
            $columns = self::columns($table);
            if ($columns === []) {
                $problems[] = "$table: HumHub table missing";
                continue;
            }
            foreach ($expected as $name => [$types, $minSize]) {
                if (!isset($columns[$name])) {
                    $problems[] = "$table.$name: HumHub column missing";
                    continue;
                }
                [$type, $size] = $columns[$name];
                if (!in_array($type, $types, true)) {
                    $problems[] = "$table.$name: type $type, the module expects " . implode(' or ', $types);
                } elseif ($minSize !== null && $size !== null && $size < $minSize) {
                    $problems[] = "$table.$name: size $size, the module needs at least $minSize";
                }
            }
        }

        return $problems;
    }

    /**
     * The schema of the module tables as text, to compare installations.
     */
    public static function dump(): array
    {
        $dump = [];
        foreach (array_keys(self::MODULE_TABLES) as $table) {
            $info = self::tableInfo($table);
            $dump[$table] = [
                'engine' => $info['ENGINE'] ?? null,
                'collation' => $info['TABLE_COLLATION'] ?? null,
                'columns' => self::columns($table),
                'indexes' => self::indexes($table),
                'foreignKeys' => self::foreignKeys($table),
            ];
        }

        return $dump;
    }

    private static function tableInfo(string $table): ?array
    {
        $row = Yii::$app->db->createCommand(
            'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
            [':t' => Yii::$app->db->tablePrefix . $table],
        )->queryOne();

        return $row === false ? null : $row;
    }

    /**
     * @return array<string, array{0: string, 1: int|null, 2: bool, 3: bool, 4: string|null}>
     */
    private static function columns(string $table): array
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t ORDER BY ORDINAL_POSITION',
            [':t' => Yii::$app->db->tablePrefix . $table],
        )->queryAll();
        $columns = [];
        foreach ($rows as $row) {
            $type = strtolower((string)$row['DATA_TYPE']);
            $size = in_array($type, ['varchar', 'char'], true) ? (int)$row['CHARACTER_MAXIMUM_LENGTH'] : null;
            $columns[$row['COLUMN_NAME']] = [
                $type,
                $size,
                str_contains(strtolower((string)$row['COLUMN_TYPE']), 'unsigned'),
                $row['IS_NULLABLE'] === 'YES',
                self::normalizeDefault($row['COLUMN_DEFAULT']),
            ];
        }

        return $columns;
    }

    /**
     * MariaDB quotes string defaults and reports no default as "NULL",
     * MySQL does neither.
     */
    private static function normalizeDefault(?string $default): ?string
    {
        if ($default === null || strtoupper($default) === 'NULL') {
            return null;
        }
        if (strlen($default) >= 2 && $default[0] === "'" && str_ends_with($default, "'")) {
            return str_replace("''", "'", substr($default, 1, -1));
        }

        return $default;
    }

    /**
     * @return array<string, array{0: string[], 1: bool}>
     */
    private static function indexes(string $table): array
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [':t' => Yii::$app->db->tablePrefix . $table],
        )->queryAll();
        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row['INDEX_NAME']][0][] = $row['COLUMN_NAME'];
            $indexes[$row['INDEX_NAME']][1] = (int)$row['NON_UNIQUE'] === 0;
        }
        ksort($indexes);

        return $indexes;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    private static function foreignKeys(string $table): array
    {
        $prefix = Yii::$app->db->tablePrefix;
        $rows = Yii::$app->db->createCommand(
            'SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE, r.UPDATE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = :t AND k.REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY k.CONSTRAINT_NAME',
            [':t' => $prefix . $table],
        )->queryAll();
        $keys = [];
        foreach ($rows as $row) {
            $refTable = (string)$row['REFERENCED_TABLE_NAME'];
            if ($prefix !== '' && str_starts_with($refTable, $prefix)) {
                $refTable = substr($refTable, strlen($prefix));
            }
            $keys[$row['CONSTRAINT_NAME']] = [$row['COLUMN_NAME'], $refTable, $row['REFERENCED_COLUMN_NAME'], $row['DELETE_RULE'], $row['UPDATE_RULE']];
        }

        return $keys;
    }
}
