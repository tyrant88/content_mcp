<?php

namespace ContentMcp;

use rex;
use rex_sql;

/**
 * Eigener Verlauf der Schreibzugriffe dieses Servers: je Änderung der Stand vorher und nachher.
 * Unabhängig von den History-Funktionen der Struktur und von YForm.
 */
final class History
{
    /**
     * @param int $clangId 0 = alle Sprachen oder ohne Sprachbezug
     * @param array<string, mixed>|null $before null = gab es vorher nicht
     * @param array<string, mixed>|null $after null = gelöscht
     */
    public static function record(string $tool, string $table, int $objectId, int $clangId, ?array $before, ?array $after): int
    {
        $sql = rex_sql::factory();
        $sql->setTable(self::table());
        $sql->setValue('createdate', rex_sql::datetime());
        $sql->setValue('user', rex::requireUser()->getLogin());
        $sql->setValue('token_name', Token::current()->label());
        $sql->setValue('tool', $tool);
        $sql->setValue('object_table', $table);
        $sql->setValue('object_id', $objectId);
        $sql->setValue('clang_id', $clangId);
        $sql->setValue('state_before', self::encode($before));
        $sql->setValue('state_after', self::encode($after));
        $sql->insert();

        return intval($sql->getLastId());
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(int $id): ?array
    {
        $rows = rex_sql::factory()->getArray('SELECT * FROM ' . self::table() . ' WHERE id = ?', [$id]);

        return [] === $rows ? null : self::decode($rows[0]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function find(?string $table, ?int $objectId, ?int $clangId, int $limit): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (null !== $table) {
            $where[] = 'object_table = ?';
            $params[] = $table;
        }
        if (null !== $objectId) {
            $where[] = 'object_id = ?';
            $params[] = $objectId;
        }
        if (null !== $clangId) {
            $where[] = 'clang_id IN (0, ?)';
            $params[] = $clangId;
        }

        $rows = rex_sql::factory()->getArray('SELECT * FROM ' . self::table() . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT ' . $limit, $params);

        return array_map(self::decode(...), $rows);
    }

    public static function has(string $tool, string $table, int $objectId): bool
    {
        return [] !== rex_sql::factory()->getArray(
            'SELECT id FROM ' . self::table() . ' WHERE tool = ? AND object_table = ? AND object_id = ? LIMIT 1',
            [$tool, $table, $objectId],
        );
    }

    /**
     * Einträge, mit denen ein Objekt über bestimmte Werkzeuge angelegt wurde, neueste zuerst.
     *
     * @param list<string> $tools
     * @return list<array<string, mixed>>
     */
    public static function creations(array $tools, string $table, int $objectId): array
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT * FROM ' . self::table() . ' WHERE tool IN (' . implode(', ', array_fill(0, count($tools), '?')) . ') AND object_table = ? AND object_id = ? AND state_before IS NULL ORDER BY id DESC',
            [...$tools, $table, $objectId],
        );

        return array_map(self::decode(...), $rows);
    }

    /**
     * @return int Anzahl der gelöschten Einträge
     */
    public static function deleteOlderThan(int $days): int
    {
        $sql = rex_sql::factory();
        $sql->setQuery('DELETE FROM ' . self::table() . ' WHERE createdate < ?', [rex_sql::datetime(strtotime('-' . $days . ' days'))]);

        return intval($sql->getRows());
    }

    /**
     * NULL und leerer Text gelten als gleich, Zahlen kommen je nach Quelle als Text.
     */
    public static function same(mixed $a, mixed $b): bool
    {
        return strval($a ?? '') === strval($b ?? '');
    }

    /**
     * @param list<string> $conflicts
     */
    public static function requireNoConflict(array $conflicts, bool $force): void
    {
        if ([] !== $conflicts && !$force) {
            throw new ToolException('Nicht zurückgenommen: Seit dieser Änderung wurde hier weitergearbeitet (' . implode(', ', array_unique($conflicts)) . '). Zurücknehmen würde das überschreiben. Entweder zuerst die neueren Änderungen aus list_changes zurücknehmen oder, nur wenn die Person dem Überschreiben ausdrücklich zustimmt, mit force=true wiederholen.');
        }
    }

    private static function table(): string
    {
        return rex::getTable('content_mcp_history');
    }

    /**
     * @param array<string, mixed>|null $state
     */
    private static function encode(?array $state): ?string
    {
        return null === $state ? null : json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        foreach (['state_before', 'state_after'] as $key) {
            $row[$key] = null === $row[$key] ? null : json_decode($row[$key], true, 512, JSON_THROW_ON_ERROR);
        }

        return $row;
    }
}
