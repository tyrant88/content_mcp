<?php

namespace ContentMcp;

use rex;
use rex_addon;

/**
 * Adressen des Servers. Mit yrewrite „/content-mcp“, ohne URL-Umschreibung „/index.php?content-mcp“.
 */
final class Route
{
    private const NAME = 'content-mcp';

    /**
     * @param string $path leer = Endpunkt, sonst z. B. „upload/…“
     */
    public static function url(string $path = ''): string
    {
        $base = rtrim(rex::getServer(), '/');
        if (rex_addon::get('yrewrite')->isAvailable()) {
            return $base . '/' . self::NAME . ('' === $path ? '' : '/' . $path);
        }

        return $base . '/index.php?' . self::NAME . ('' === $path ? '' : '=' . $path);
    }

    /**
     * @return string|null der Teil hinter der Adresse des Servers; null, wenn der Aufruf nicht uns gilt
     */
    public static function current(): ?string
    {
        if (isset($_GET[self::NAME])) {
            return rex_get(self::NAME, 'string');
        }

        $path = parse_url(rex_server('REQUEST_URI', 'string', ''), PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }
        // REDAXO kann in einem Unterordner liegen
        $folder = rtrim(str_replace('\\', '/', dirname(rex_server('SCRIPT_NAME', 'string', ''))), '/');
        if ('' !== $folder && str_starts_with($path, $folder . '/')) {
            $path = substr($path, strlen($folder));
        }
        if ('/' . self::NAME === rtrim($path, '/')) {
            return '';
        }

        return str_starts_with($path, '/' . self::NAME . '/') ? substr($path, strlen(self::NAME) + 2) : null;
    }
}
