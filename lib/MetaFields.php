<?php

namespace ContentMcp;

use PDO;
use rex;
use rex_addon;
use rex_article;
use rex_i18n;
use rex_sql;
use rex_string;

/**
 * Freigegebene Metafelder von Seiten (metainfo, „art_“): Beschreibung, Werte lesen und prüfen.
 */
final class MetaFields
{
    private const PREFIX = 'art_';

    /** Feldtypen aus metainfo, mit denen das AddOn umgehen kann */
    private const TYPES = [
        'text' => 'text',
        'textarea' => 'textarea',
        'select' => 'select',
        'radio' => 'select',
        'checkbox' => 'checkbox',
        'REX_MEDIA_WIDGET' => 'media',
        'REX_MEDIALIST_WIDGET' => 'medialist',
        'REX_LINK_WIDGET' => 'link',
        'REX_LINKLIST_WIDGET' => 'linklist',
        'date' => 'date',
        'datetime' => 'datetime',
        'time' => 'time',
    ];

    private const FORMATS = [
        'date' => ['Y-m-d', 'JJJJ-MM-TT'],
        'datetime' => ['Y-m-d H:i', 'JJJJ-MM-TT HH:MM'],
        'time' => ['H:i', 'HH:MM'],
    ];

    public function __construct(
        private readonly rex_addon $addon,
        private readonly Tools $tools,
    ) {}

    /**
     * Alle Metafelder, die sich in den Einstellungen freigeben lassen.
     *
     * @return array<string, string> Bezeichnung je Feldname
     */
    public static function available(): array
    {
        return array_map(self::label(...), self::rows());
    }

    /**
     * Ist überhaupt ein Metafeld freigegeben?
     */
    public function enabled(): bool
    {
        return [] !== $this->released();
    }

    /**
     * Freigegebene Metafelder, die es auf dieser Seite gibt, mit ihrem Wert.
     *
     * @return list<array<string, mixed>>
     */
    public function read(rex_article $article): array
    {
        $values = $this->row($article);

        $fields = [];
        foreach ($this->fields($article) as $name => $row) {
            $type = self::TYPES[$row['label']];
            $field = ['field' => $name, 'label' => self::label($row), 'type' => $type];
            if (isset(self::FORMATS[$type])) {
                $field['format'] = self::FORMATS[$type][1];
            }
            if ('select' === $type || 'checkbox' === $type) {
                $field['multiple'] = self::isMultiple($row);
                foreach (self::options($row) as $value => $label) {
                    $field['options'][] = ['value' => strval($value), 'label' => $label];
                }
            }
            $note = self::attributes($row)['note'] ?? null;
            if (is_string($note) && '' !== $note) {
                $field['notice'] = rex_i18n::translate($note, false);
            }
            $field['value'] = self::decode($row, $values[$name] ?? null);
            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * Prüft die Eingabe und bringt sie in die Form, in der metainfo sie speichert.
     *
     * @return array<string, string>
     */
    public function values(rex_article $article, mixed $input): array
    {
        if (!is_array($input) || [] === $input) {
            throw new ToolException('values fehlt oder ist leer.');
        }

        $fields = $this->fields($article);
        $old = $this->row($article);

        $values = [];
        foreach ($input as $name => $value) {
            if (!is_string($name) || !isset($fields[$name])) {
                throw new ToolException('Das Metafeld ' . $name . ' gibt es auf dieser Seite nicht oder es ist nicht freigegeben. Welche es gibt, steht in get_article unter „meta“.');
            }
            $values[$name] = $this->encode($name, $fields[$name], $value);
            Script::check($name, $values[$name], $old[$name] ?? null);
        }

        return $values;
    }

    /**
     * Metafelder, in denen sich zwei Stände einer Seite unterscheiden.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return list<string>
     */
    public static function changed(array $a, array $b): array
    {
        $names = [];
        foreach ($a as $name => $value) {
            if (str_starts_with($name, self::PREFIX) && array_key_exists($name, $b) && !History::same($value, $b[$name])) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param list<string> $names
     */
    public function requireReleased(rex_article $article, array $names): void
    {
        $missing = array_diff($names, array_keys($this->fields($article)));
        if ([] !== $missing) {
            throw new ToolException('Diese Metafelder gibt es auf der Seite nicht oder sie sind nicht freigegeben: ' . implode(', ', $missing) . '.');
        }
    }

    public function isReleased(string $name): bool
    {
        return isset($this->released()[$name]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function rows(): array
    {
        if (!rex_addon::get('metainfo')->isAvailable()) {
            return [];
        }

        $rows = rex_sql::factory()->getArray(
            'SELECT f.*, t.label
               FROM ' . rex::getTable('metainfo_field') . ' f
               JOIN ' . rex::getTable('metainfo_type') . ' t ON t.id = f.type_id
              WHERE f.name LIKE ?
              ORDER BY f.priority',
            [str_replace('_', '\_', self::PREFIX) . '%'],
        );

        return array_filter(array_column($rows, null, 'name'), static fn (array $row) => isset(self::TYPES[$row['label']]));
    }

    /**
     * In den Einstellungen freigegeben und für den Benutzer sichtbar.
     *
     * @return array<string, array<string, mixed>>
     */
    private function released(): array
    {
        $names = $this->addon->getConfig('meta_fields', []);
        if (is_string($names)) {
            $names = explode('|', $names);
        }
        $names = is_array($names) ? array_filter($names, static fn (mixed $name) => is_string($name) && '' !== $name) : [];
        if ([] === $names) {
            return [];
        }

        $user = Token::current()->user;

        return array_filter(self::rows(), static function (array $row) use ($names, $user): bool {
            $perm = self::attributes($row)['perm'] ?? null;

            return in_array($row['name'], $names, true) && (null === $perm || !$user || $user->hasPerm($perm));
        });
    }

    /**
     * Wie im Backend: Ein Feld kann auf Kategorien und Templates beschränkt sein.
     *
     * @return array<string, array<string, mixed>>
     */
    private function fields(rex_article $article): array
    {
        $path = array_map('strval', $article->getPathAsArray());
        $template = strval($article->getTemplateId());

        return array_filter($this->released(), static function (array $row) use ($path, $template): bool {
            $restrictions = self::split($row['restrictions'] ?? '');
            $templates = self::split($row['templates'] ?? '');

            return ([] === $restrictions || [] !== array_intersect($restrictions, $path))
                && ([] === $templates || in_array($template, $templates, true));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function row(rex_article $article): array
    {
        return rex_sql::factory()->getArray(
            'SELECT * FROM ' . rex::getTable('article') . ' WHERE id = ? AND clang_id = ?',
            [$article->getId(), $article->getClangId()],
        )[0];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function label(array $row): string
    {
        return '' === strval($row['title']) ? $row['name'] : rex_i18n::translate($row['title'], false);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<int|string, string>
     */
    private static function attributes(array $row): array
    {
        return rex_string::split(strval($row['attributes']));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function isMultiple(array $row): bool
    {
        if ('checkbox' === $row['label']) {
            return count(self::options($row)) > 1;
        }

        // auch als Attribut ohne Wert
        $attributes = self::attributes($row);

        return 'select' === $row['label'] && (isset($attributes['multiple']) || in_array('multiple', $attributes, true));
    }

    /**
     * Auswahlwerte, gelesen wie in rex_metainfo_handler.
     *
     * @param array<string, mixed> $row
     * @return array<int|string, string> Bezeichnung je Wert
     */
    private static function options(array $row): array
    {
        $params = strval($row['params']);
        $options = [];
        if ('SELECT' === rex_sql::getQueryType($params)) {
            foreach (rex_sql::factory()->getDBArray($params, [], PDO::FETCH_NUM) as $option) {
                $options[strval($option[1] ?? $option[0])] = strval($option[0]);
            }

            return $options;
        }

        foreach (explode('|', $params) as $option) {
            if (str_contains($option, ':') && !str_starts_with($option, 'translate:')) {
                [$value, $label] = explode(':', $option, 2);
                $options[$value] = rex_i18n::translate($label, false);
            } else {
                $options[$option] = rex_i18n::translate($option, false);
            }
        }
        if ('select' !== $row['label'] && [''] === array_map('strval', array_keys($options))) {
            // einzelnes Kästchen ohne Werte: metainfo speichert „true“
            return ['true' => 'ja'];
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function decode(array $row, mixed $value): mixed
    {
        $value = strval($value ?? '');
        $type = self::TYPES[$row['label']];

        if (isset(self::FORMATS[$type])) {
            return '' === $value || '0' === $value ? '' : date(self::FORMATS[$type][0], intval($value));
        }
        if ('checkbox' === $type || self::isMultiple($row)) {
            $values = self::split($value);

            return self::isMultiple($row) ? $values : $values[0] ?? '';
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function encode(string $name, array $row, mixed $value): string
    {
        $type = self::TYPES[$row['label']];
        if (is_array($value)) {
            $items = array_values(array_map(static fn (mixed $item) => is_scalar($item) ? strval($item) : throw new ToolException($name . ': Ungültiger Wert.'), $value));
        } elseif (is_bool($value)) {
            $items = [$value ? ('checkbox' === $type ? strval(array_key_first(self::options($row))) : '1') : ''];
        } else {
            $items = [strval($value ?? '')];
        }
        $text = implode(',', $items);

        if ('select' === $type || 'checkbox' === $type) {
            $multiple = self::isMultiple($row);
            $items = array_values(array_filter($items, static fn (string $item) => '' !== $item));
            if (!$multiple && count($items) > 1) {
                throw new ToolException($name . ': Hier ist nur ein Wert möglich.');
            }
            $options = array_map('strval', array_keys(self::options($row)));
            foreach ($items as $item) {
                if (!in_array($item, $options, true)) {
                    throw new ToolException($name . ': „' . $item . '“ steht nicht zur Auswahl. Möglich: ' . implode(', ', array_filter($options, static fn (string $option) => '' !== $option)) . '.');
                }
            }

            return $multiple || 'checkbox' === $type ? '|' . implode('|', $items) . '|' : $items[0] ?? '';
        }

        if (isset(self::FORMATS[$type])) {
            return self::timestamp($name, $type, $text);
        }

        return match ($type) {
            'media' => $this->tools->mediaValue($name, $text),
            'medialist' => implode(',', array_map(fn (string $file) => $this->tools->mediaValue($name, $file), $this->tools->listItems($text))),
            'link' => strval($this->tools->linkValue($name, $text) ?? ''),
            'linklist' => implode(',', array_map(fn (string $id) => strval($this->tools->linkValue($name, $id)), $this->tools->listItems($text))),
            default => $text,
        };
    }

    /**
     * metainfo speichert Datum und Uhrzeit als Zeitstempel, „kein Datum“ als 0.
     */
    private static function timestamp(string $name, string $type, string $text): string
    {
        if ('' === $text) {
            return '0';
        }

        [$format, $description] = self::FORMATS[$type];
        $date = \DateTimeImmutable::createFromFormat('!' . $format, $text);
        if (!$date || $date->format($format) !== $text) {
            throw new ToolException($name . ': Bitte in der Form ' . $description . ' angeben.');
        }

        return strval('time' === $type ? mktime(intval($date->format('H')), intval($date->format('i')), 0, 0, 0, 0) : $date->getTimestamp());
    }

    /**
     * @return list<string>
     */
    private static function split(string $value): array
    {
        return array_values(array_filter(explode('|', $value), static fn (string $item) => '' !== $item));
    }
}
