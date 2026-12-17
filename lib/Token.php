<?php

namespace ContentMcp;

use rex;
use rex_sql;
use rex_user;

/**
 * Zugang zum Server: je Person oder Programm ein Token mit einem Backend-Benutzer.
 * Gespeichert wird nur der Hash, der Token selbst ist nur beim Anlegen zu sehen.
 */
final class Token
{
    private static ?self $current = null;

    private function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?rex_user $user,
        private readonly string $hash,
    ) {}

    public static function authenticate(string $token): ?self
    {
        return self::load('token_hash = ?', hash('sha256', $token));
    }

    public static function get(int $id): ?self
    {
        return self::load('id = ?', $id);
    }

    /**
     * Zugang, unter dem der laufende Aufruf arbeitet.
     */
    public static function current(): self
    {
        return self::$current ?? throw new ToolException('Kein Zugang angemeldet.');
    }

    /**
     * @param string $login leer = nur lesen
     * @return string der Token im Klartext
     */
    public static function create(string $name, string $login): string
    {
        $token = bin2hex(random_bytes(32));

        $sql = rex_sql::factory();
        $sql->setTable(self::table());
        $sql->setValue('name', $name);
        $sql->setValue('token_hash', hash('sha256', $token));
        $sql->setValue('user', $login);
        $sql->setValue('createdate', rex_sql::datetime());
        $sql->insert();

        return $token;
    }

    public static function delete(int $id): void
    {
        $sql = rex_sql::factory();
        $sql->setTable(self::table());
        $sql->setWhere(['id' => $id]);
        $sql->delete();
    }

    public static function table(): string
    {
        return rex::getTable('content_mcp_token');
    }

    public function activate(): void
    {
        self::$current = $this;

        $sql = rex_sql::factory();
        $sql->setTable(self::table());
        $sql->setWhere(['id' => $this->id]);
        $sql->setValue('lastused', rex_sql::datetime());
        $sql->update();
    }

    /**
     * Signatur für Adressen, die ohne Anmeldung gelten; wird mit dem Löschen des Tokens ungültig.
     */
    public function sign(string $data): string
    {
        return hash_hmac('sha256', $data, $this->hash);
    }

    private static function load(string $where, int|string $value): ?self
    {
        $row = rex_sql::factory()->getArray('SELECT id, name, user, token_hash FROM ' . self::table() . ' WHERE ' . $where, [$value])[0] ?? null;
        if (null === $row) {
            return null;
        }

        $user = null;
        if ('' !== $row['user']) {
            $user = rex_user::forLogin($row['user']);
            if (!$user || 1 != $user->getValue('status')) {
                // Benutzer gelöscht oder gesperrt: Der Token gilt dann auch nicht mehr
                return null;
            }
        }

        return new self(intval($row['id']), $row['name'], $user, $row['token_hash']);
    }
}
