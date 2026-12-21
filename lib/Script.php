<?php

namespace ContentMcp;

/**
 * Lehnt Feldwerte mit JavaScript oder eingebetteten fremden Seiten ab.
 */
final class Script
{
    private const TAGS = ['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'base', 'meta', 'link'];

    /** Tags, Kommentare und Elemente, deren Inhalt kein lesbarer Text ist */
    public const MARKUP = '~<!--.*?(?:-->|$)|<(script|style|iframe|object|svg|math|template|noscript|textarea)\b.*?(?:</\1\s*>|$)|</?[a-z](?:[^>"\']+|"[^"]*"|\'[^\']*\')*+>~is';

    /**
     * Was schon im alten Wert stand, etwa ein im Backend eingebettetes Video, darf bleiben.
     */
    public static function check(string $field, string $value, mixed $old = null): void
    {
        $found = self::find($value);
        if (null !== $found && is_string($old) && '' !== $old) {
            $texts = self::texts($old);
            $known = [];
            foreach ($texts as $text) {
                array_push($known, ...self::embeds($text));
            }
            $found = self::find(self::strip($value, $texts, $known));
        }
        if (null !== $found) {
            throw new ToolException('In ' . $field . ' steckt ' . $found . '. Skripte und eingebettete fremde Seiten sind in Inhalten nicht erlaubt. Nimm sie heraus; passt dann kein Modul, sag das der Person.');
        }
    }

    /**
     * Schreibweisen desselben Tags angleichen.
     */
    public static function normalize(string $tag): string
    {
        $tag = html_entity_decode($tag, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace(['~\s+~', '~\s*/?>$~'], [' ', '>'], $tag) ?? $tag;
    }

    /**
     * @return list<string> alle Texte eines Werts, bei JSON die der einzelnen Einträge
     */
    private static function texts(string $value): array
    {
        $json = json_decode($value, true);
        if (!is_array($json)) {
            return [$value];
        }

        $texts = [];
        array_walk_recursive($json, static function (mixed $item) use (&$texts): void {
            if (is_string($item)) {
                array_push($texts, ...self::texts($item));
            }
        });

        return $texts;
    }

    /**
     * @return list<string> Tags und Elemente, die check() ablehnen würde
     */
    private static function embeds(string $text): array
    {
        preg_match_all(self::MARKUP, $text, $matches);

        return array_values(array_map(self::normalize(...), array_filter($matches[0] ?? [], static fn (string $tag) => null !== self::find($tag))));
    }

    /**
     * Nimmt heraus, was unverändert aus dem alten Wert stammt, jede Einbettung nur so oft, wie sie dort stand.
     *
     * @param list<string> $texts
     * @param list<string> $known
     */
    private static function strip(string $value, array $texts, array &$known): string
    {
        $json = json_decode($value, true);
        if (is_array($json)) {
            array_walk_recursive($json, static function (mixed &$item) use ($texts, &$known): void {
                if (is_string($item)) {
                    $item = self::strip($item, $texts, $known);
                }
            });

            return json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        $text = preg_replace_callback(self::MARKUP, static function (array $match) use (&$known): string {
            $index = array_search(self::normalize($match[0]), $known, true);
            if (false === $index) {
                return $match[0];
            }
            unset($known[$index]);

            return ' ';
        }, $value);

        // maskierter Code in einem unveränderten Text
        return in_array($value, $texts, true) ? '' : $text ?? $value;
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
