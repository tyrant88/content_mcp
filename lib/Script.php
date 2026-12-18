<?php

namespace ContentMcp;

/**
 * Lehnt Feldwerte mit JavaScript oder eingebetteten fremden Seiten ab.
 */
final class Script
{
    private const TAGS = ['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'base', 'meta', 'link'];

    public static function check(string $field, string $value): void
    {
        $found = self::find($value);
        if (null !== $found) {
            throw new ToolException('In ' . $field . ' steckt ' . $found . '. Skripte und eingebettete fremde Seiten sind in Inhalten nicht erlaubt. Nimm sie heraus; passt dann kein Modul, sag das der Person.');
        }
    }

    private static function find(string $value): ?string
    {
        $json = json_decode($value, true);
        if (is_array($json)) {
            $found = null;
            array_walk_recursive($json, static function (mixed $item) use (&$found): void {
                if (null === $found && is_string($item)) {
                    $found = self::find($item);
                }
            });
            if (null !== $found) {
                return $found;
            }
        }

        $text = $value;
        for ($i = 0; $i < 3; ++$i) {
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        if (1 === preg_match('/<\/?(' . implode('|', self::TAGS) . ')(?![a-z0-9-])/i', $text, $match)) {
            return 'ein <' . strtolower($match[1]) . '>-Tag';
        }
        if (1 === preg_match('/<[a-z][^>]*?[\s\/"\'](on[a-z]+)\s*=/i', $text, $match)) {
            return 'das Ereignis-Attribut ' . strtolower($match[1]);
        }
        if (1 === preg_match('/(javascript|vbscript):|data:text\/html/i', preg_replace('/[\x00-\x20]+/', '', $text), $match)) {
            return 'eine Adresse mit ' . strtolower($match[0]);
        }

        return null;
    }
}
