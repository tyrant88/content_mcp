<?php

namespace ContentMcp;

/**
 * Prüft im Umfang „nur Texte“, dass sich zwischen zwei Ständen eines Feldes nichts außer Text unterscheidet.
 */
final class TextOnly
{
    /** ohne Attribute im Fließtext frei verwendbar */
    private const FREE_TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'ul', 'ol', 'li'];

    /** @var array<string, string> Art des Eingabefelds je Feld und Pfad */
    private array $types = [];

    /**
     * @param list<array<string, mixed>> $fields aus ModuleForm::fields()
     */
    public function __construct(array $fields)
    {
        foreach ($fields as $field) {
            // eine Zahl im Pfad steht für den laufenden Eintrag einer wiederholbaren Liste
            $path = preg_replace('/\[\d+\]/', '[#]', $field['path'] ?? '');
            $this->types[$field['field'] . $path] = $field['type'];
        }
    }

    public function check(string $field, mixed $old, mixed $new): void
    {
        $this->compare($field, $field, self::decode($old), self::decode($new));
    }

    private static function decode(mixed $value): mixed
    {
        $json = is_string($value) ? json_decode($value, true) : null;

        return is_array($json) ? $json : $value;
    }

    private function compare(string $field, string $key, mixed $old, mixed $new): void
    {
        if (is_array($old) || is_array($new)) {
            if (!is_array($old) || !is_array($new) || [] !== array_diff_key($old, $new) || [] !== array_diff_key($new, $old)) {
                throw self::denied($field, 'Einträge und Angaben lassen sich nicht hinzufügen oder entfernen. Schick das ganze Feld wie gelesen zurück und ändere nur Texte darin');
            }
            foreach ($old as $name => $value) {
                $this->compare($field, $key . '[' . (is_int($name) ? '#' : $name) . ']', $value, $new[$name]);
            }

            return;
        }

        $old = strval($old ?? '');
        $new = strval($new ?? '');
        if ($old === $new) {
            return;
        }

        $type = $this->types[$key] ?? null;
        if ('text' !== $type && 'textarea' !== $type) {
            throw self::denied($field, 'Hier geht es um eine Einstellung, ein Bild, eine Datei oder einen Link, nicht um Text (' . $key . ')');
        }
        if ('' === preg_replace('/(?:\s|\x{00A0})+/u', '', html_entity_decode(strip_tags($old), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
            throw self::denied($field, 'Das Feld enthält bisher keinen Text (' . $key . ')');
        }
        if (1 === preg_match('~^\s*(?:(?:https?|ftp|mailto|tel|redaxo):\S+|(?:www\.|//?|\#[a-z])\S+|[\w.-]+\.(?:jpe?g|png|gif|webp|avif|svg|pdf|mp4))\s*$~i', $old)) {
            throw self::denied($field, 'Das ist eine Adresse oder ein Dateiname, kein Text (' . $key . ')');
        }

        // einfache Auszeichnung nur dort, wo schon HTML steht
        $free = 'textarea' === $type && 1 === preg_match('~<[a-z]~i', $old);
        if (self::markup($old, $free) !== self::markup($new, $free)) {
            throw self::denied($field, $free
                ? 'Überschriften, Links, Bilder, Tabellen und Klassen im HTML müssen bleiben, wie sie sind. Frei sind nur ' . implode(', ', self::FREE_TAGS) . ' ohne Attribute'
                : 'HTML lässt sich hier nicht hinzufügen oder ändern');
        }

        $text = preg_replace(Script::MARKUP, ' ', $new);
        if (null === $text || 1 === preg_match('~<[a-z/!?]~i', $text)) {
            throw self::denied($field, 'Das HTML ist unvollständig');
        }
    }

    /**
     * Alles im HTML, was gleich bleiben muss, in der Reihenfolge des Auftretens.
     *
     * @return list<string>
     */
    private static function markup(string $html, bool $free): array
    {
        if (false === preg_match_all(Script::MARKUP, $html, $matches)) {
            throw new ToolException('Das HTML ließ sich nicht prüfen.');
        }

        $markup = [];
        foreach ($matches[0] as $tag) {
            if ($free && 1 === preg_match('~^</?(?:' . implode('|', self::FREE_TAGS) . ')\s*/?>$~i', $tag)) {
                continue;
            }
            $markup[] = Script::normalize($tag);
        }

        return $markup;
    }

    private static function denied(string $field, string $reason): ToolException
    {
        return new ToolException('In ' . $field . ' nicht möglich: ' . $reason . '. Auf dieser Website dürfen nur vorhandene Texte geändert werden.');
    }
}
