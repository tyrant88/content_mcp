<?php

namespace ContentMcp;

use rex;
use rex_sql;
use rex_user;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Zugang zum Server: je Person oder Programm ein Token mit einem Backend-Benutzer.
 * Gespeichert wird nur der Hash, der Token selbst ist nur beim Anlegen zu sehen.
 *
 * Ein vermittelnder Zugang gehört einem zentralen Server wie Pylon, der für mehrere Personen arbeitet
 * und bei jedem Aufruf mitschickt, für wen.
 */
final class Token
{
    private static ?self $current = null;

    private string $actor = '';

    private function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?rex_user $user,
        private readonly string $hash,
        private readonly bool $relay,
        private readonly string $ips,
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
     * @param bool $relay vermittelnder Zugang
     * @param string $ips zulässige IP-Adressen und Netze, kommagetrennt; leer = alle
     * @return string der Token im Klartext
     */
    public static function create(string $name, string $login, bool $relay = false, string $ips = ''): string
    {
        $token = bin2hex(random_bytes(32));

        $sql = rex_sql::factory();
        $sql->setTable(self::table());
        $sql->setValue('name', $name);
        $sql->setValue('token_hash', hash('sha256', $token));
        $sql->setValue('user', $login);
        $sql->setValue('relay', $relay ? 1 : 0);
        $sql->setValue('ips', $ips);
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

    /**
     * @param string $actor Person, für die ein vermittelnder Zugang arbeitet; bei allen anderen ohne Wirkung
     */
    public function activate(string $actor = ''): void
    {
        self::$current = $this;
        if ($this->relay && mb_check_encoding($actor, 'UTF-8')) {
            $this->actor = mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', $actor) ?? ''), 0, 80);
        }

        $sql = rex_sql::factory();
        $sql->setTable(self::table());
        $sql->setWhere(['id' => $this->id]);
        $sql->setValue('lastused', rex_sql::datetime());
        $sql->update();
    }

    public function actor(): string
    {
        return $this->actor;
    }

    /**
     * Wer arbeitet, für Verlauf und Protokoll.
     */
    public function label(): string
    {
        return '' === $this->actor ? $this->name : $this->actor . ' (über ' . mb_substr($this->name, 0, 100) . ')';
    }

    public function allowsIp(string $ip): bool
    {
        return '' === $this->ips || IpUtils::checkIp($ip, self::splitIps($this->ips));
    }

    /**
     * @return list<string>
     */
    public static function splitIps(string $ips): array
    {
        return preg_split('/[\s,;]+/', $ips, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Gültige IP-Adresse oder Netz wie 192.0.2.0/24?
     */
    public static function isIp(string $ip): bool
    {
        [$address, $mask] = explode('/', $ip, 2) + [1 => null];
        if (false === filter_var($address, FILTER_VALIDATE_IP)) {
            return false;
        }

        return null === $mask || (ctype_digit($mask) && $mask >= 1 && $mask <= (str_contains($address, ':') ? 128 : 32));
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
        $row = rex_sql::factory()->getArray('SELECT id, name, user, token_hash, relay, ips FROM ' . self::table() . ' WHERE ' . $where, [$value])[0] ?? null;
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

        return new self(intval($row['id']), $row['name'], $user, $row['token_hash'], 1 == $row['relay'], $row['ips']);
    }
}
