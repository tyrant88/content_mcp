<?php

namespace ContentMcp;

use rex;
use rex_addon;
use rex_article;
use rex_extension;
use rex_extension_point;
use rex_i18n;
use rex_media;
use rex_sql;
use rex_yform_manager_dataset;
use rex_yform_manager_field;
use rex_yform_manager_table;

/**
 * Werkzeuge für freigegebene YForm-Tabellen.
 */
final class DataTools
{
    private const AUTO_TYPES = ['datestamp', 'be_user', 'uuid'];

    public function __construct(
        private readonly rex_addon $addon,
        private readonly Tools $tools,
    ) {}

    /**
     * Freigegebene Tabellen mit den Vorgaben für neue Datensätze, aus der Einstellung
     * „yform_tables“: eine Zeile pro Tabelle, optional gefolgt von feld=wert.
     *
     * @return array<string, array<string, string>>
     */
    public function tables(): array
    {
        if (!rex_addon::get('yform')->isAvailable()) {
            return [];
        }

        $tables = [];
        foreach (preg_split('/\R/', $this->addon->getConfig('yform_tables', '')) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $name = array_shift($parts);
            $table = null === $name ? null : rex_yform_manager_table::get($name);
            if (!$table || !Access::table($table)) {
                continue;
            }

            $defaults = [];
            foreach ($parts as $part) {
                if (str_contains($part, '=')) {
                    [$field, $value] = explode('=', $part, 2);
                    $defaults[$field] = $value;
                }
            }
            $tables[$name] = $defaults;
        }

        return $tables;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $table = ['type' => 'string', 'description' => 'Tabellenname aus list_tables.'];
        $values = [
            'type' => 'object',
            'description' => 'Feldwerte, Schlüssel sind die Feldnamen aus get_table. Mehrfachwerte (Relationen, Medienlisten) kommagetrennt.',
            'additionalProperties' => true,
        ];

        $definitions = [
            $this->tools->definition('list_tables', 'Datentabellen der Website (z. B. Produkte, News) mit Anzahl der Datensätze.', [], [], true),
            $this->tools->definition('get_table', 'Eine Datentabelle im Detail: Felder mit Typ und Auswahlwerten, dazu Beispieldatensätze.', [
                'table' => $table,
            ], ['table'], true),
            $this->tools->definition('find_datasets', 'Datensätze einer Tabelle auflisten oder nach Text durchsuchen. Liefert ID und die Textfelder zur Orientierung.', [
                'table' => $table,
                'search' => ['type' => 'string', 'description' => 'Suchtext, optional.'],
            ], ['table'], true),
            $this->tools->definition('get_dataset', 'Einen Datensatz mit allen Feldern lesen.', [
                'table' => $table,
                'id' => ['type' => 'integer'],
            ], ['table', 'id'], true),
            $this->tools->definition('create_dataset', 'Legt einen neuen Datensatz an. Er ist zunächst nicht sichtbar; sichtbar schaltet ihn jemand im Backend.', [
                'table' => $table,
                'values' => $values,
            ], ['table', 'values'], false),
            $this->tools->definition('update_dataset', 'Ändert Felder eines vorhandenen Datensatzes. Nur die angegebenen Felder werden überschrieben.', [
                'table' => $table,
                'id' => ['type' => 'integer'],
                'values' => $values,
            ], ['table', 'id', 'values'], false),
        ];

        $definitions[] = $this->tools->definition('delete_dataset', 'Löscht einen Datensatz. Geht nur bei Datensätzen, die über diesen Server angelegt wurden; alle anderen lassen sich hier nicht löschen.', [
            'table' => $table,
            'id' => ['type' => 'integer'],
        ], ['table', 'id'], false);

        if ($this->statusSwitchable()) {
            $definitions[] = $this->tools->definition('set_dataset_status', 'Schaltet die Sichtbarkeit eines Datensatzes um (z. B. sichtbar/versteckt). Nur verwenden, wenn die Person das für genau diesen Datensatz ausdrücklich verlangt – nie von dir aus und nie als Teil einer anderen Aufgabe. Die erlaubten Werte zeigt get_table.', [
                'table' => $table,
                'id' => ['type' => 'integer'],
                'status' => ['type' => 'string', 'description' => 'Neuer Wert des Sichtbarkeitsfelds.'],
            ], ['table', 'id', 'status'], false);
        }

        return $definitions;
    }

    public function statusSwitchable(): bool
    {
        return !$this->tools->textsOnly() && 1 == $this->addon->getConfig('status_switch');
    }

    /**
     * @param array<mixed> $args
     */
    public function call(string $name, array $args): mixed
    {
        // die YForm-History nimmt außerhalb des Backends sonst „frontend“ als Benutzer
        rex_extension::register('YCOM_HISTORY_USER', static fn (rex_extension_point $ep) => rex::getUser()?->getLogin() ?? $ep->getSubject());

        return match ($name) {
            'list_tables' => $this->listTables(),
            'get_table' => $this->getTable($args),
            'find_datasets' => $this->findDatasets($args),
            'get_dataset' => $this->getDataset($args),
            'create_dataset' => $this->saveDataset($args, false),
            'update_dataset' => $this->saveDataset($args, true),
            'set_dataset_status' => $this->setStatus($args),
            'delete_dataset' => $this->delete($args),
            default => throw new ToolException('Unbekanntes Werkzeug: ' . $name),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listTables(): array
    {
        $list = [];
        foreach ($this->tables() as $name => $defaults) {
            $table = rex_yform_manager_table::get($name);
            $sql = rex_sql::factory();
            $count = $sql->getArray('SELECT COUNT(*) AS c FROM ' . $sql->escapeIdentifier($name))[0]['c'];
            $list[] = ['table' => $name, 'name' => $this->label($table->getName()), 'datasets' => $count];
        }

        return $list;
    }

    /**
     * Übersetzt „translate:schluessel“ an jeder Stelle: Manche AddOns setzen ein Emoji davor, in Auswahlfeldern stehen mehrere.
     */
    private function label(string $text): string
    {
        return preg_replace_callback('/translate:([\w.-]+)/', static function (array $match): string {
            return rex_i18n::hasMsgOrFallback($match[1]) ? rex_i18n::rawMsg($match[1]) : $match[1];
        }, $text) ?? $text;
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function getTable(array $args): array
    {
        $table = $this->table($args);
        $defaults = $this->tables()[$table->getTableName()];

        $fields = [];
        foreach ($this->fields($table) as $field) {
            $name = $field->getName();
            $info = ['name' => $name, 'label' => $this->label($field->getLabel()), 'type' => $field->getTypeName()];

            foreach (['choices', 'notice'] as $element) {
                $value = $field->getElement($element);
                if (is_string($value) && '' !== $value) {
                    $info[$element] = $this->label($value);
                }
            }
            if ('be_manager_relation' === $field->getTypeName()) {
                $info['relation_table'] = $field->getElement('table');
                $info['multiple'] = in_array($field->getElement('type'), [1, 3, '1', '3'], true);
            }
            if ('be_media' === $field->getTypeName()) {
                $info['multiple'] = 1 == $field->getElement('multiple');
            }
            if (in_array($field->getTypeName(), self::AUTO_TYPES, true)) {
                $info['note'] = 'wird automatisch gesetzt';
            } elseif (array_key_exists($name, $defaults)) {
                $info['note'] = 'steuert die Sichtbarkeit; neue Datensätze bekommen „' . $defaults[$name] . '“. '
                    . ($this->statusSwitchable() ? 'Ändern nur mit set_dataset_status auf ausdrückliche Anweisung der Person.' : 'Wird nur im Backend geändert.');
            }

            $fields[] = $info;
        }

        $sql = rex_sql::factory();
        $examples = [];
        foreach ($sql->getArray('SELECT * FROM ' . $sql->escapeIdentifier($table->getTableName()) . ' ORDER BY id DESC LIMIT 3') as $row) {
            $examples[] = $this->row($table, $row);
        }

        return [
            'table' => $table->getTableName(),
            'name' => $this->label($table->getName()),
            'fields' => $fields,
            'examples' => $examples,
        ];
    }

    /**
     * @param array<mixed> $args
     * @return list<array<string, mixed>>
     */
    private function findDatasets(array $args): array
    {
        $table = $this->table($args);
        $defaults = $this->tables()[$table->getTableName()];
        $search = is_string($args['search'] ?? null) ? trim($args['search']) : '';

        $sql = rex_sql::factory();
        $textFields = [];
        foreach ($this->fields($table) as $field) {
            if ('text' === $field->getTypeName()) {
                $textFields[] = $field->getName();
            }
        }

        $where = '';
        $params = [];
        if ('' !== $search && [] !== $textFields) {
            $conditions = [];
            foreach ($textFields as $name) {
                $conditions[] = $sql->escapeIdentifier($name) . ' LIKE ?';
                $params[] = '%' . $sql->escapeLikeWildcards($search) . '%';
            }
            $where = ' WHERE ' . implode(' OR ', $conditions);
        }

        $columns = array_merge(array_slice($textFields, 0, 4), array_keys($defaults));
        $list = [];
        foreach ($sql->getArray('SELECT * FROM ' . $sql->escapeIdentifier($table->getTableName()) . $where . ' ORDER BY id DESC LIMIT 200', $params) as $row) {
            $item = ['id' => $row['id']];
            foreach ($columns as $column) {
                if (isset($row[$column]) && '' !== $row[$column]) {
                    $item[$column] = $row[$column];
                }
            }
            $list[] = $item;
        }

        return $list;
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function getDataset(array $args): array
    {
        $table = $this->table($args);
        $id = $this->tools->int($args, 'id');

        $sql = rex_sql::factory();
        $rows = $sql->getArray('SELECT * FROM ' . $sql->escapeIdentifier($table->getTableName()) . ' WHERE id = ?', [$id]);
        if ([] === $rows) {
            throw new ToolException('Den Datensatz ' . $id . ' gibt es in ' . $table->getTableName() . ' nicht.');
        }

        return $this->row($table, $rows[0]);
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function saveDataset(array $args, bool $update): array
    {
        $this->tools->requireUser();
        $table = $this->table($args, true);
        $tableName = $table->getTableName();
        $defaults = $this->tables()[$tableName];

        $input = $args['values'] ?? null;
        if (!is_array($input) || [] === $input) {
            throw new ToolException('values fehlt oder ist leer.');
        }

        if ($update) {
            $id = $this->tools->int($args, 'id');
            $dataset = rex_yform_manager_dataset::get($id, $tableName);
            if (!$dataset) {
                throw new ToolException('Den Datensatz ' . $id . ' gibt es in ' . $tableName . ' nicht.');
            }
            $before = $this->state($tableName, $id);
            $this->requireEditable($tableName, $before ?? []);
        } else {
            $before = null;
            $dataset = rex_yform_manager_dataset::create($tableName);
        }

        $fields = [];
        foreach ($this->fields($table) as $field) {
            $fields[$field->getName()] = $field;
        }

        foreach ($input as $name => $value) {
            if (!is_string($name) || !isset($fields[$name])) {
                throw new ToolException('Unbekanntes Feld: ' . $name);
            }
            if (in_array($fields[$name]->getTypeName(), self::AUTO_TYPES, true)) {
                throw new ToolException('Das Feld ' . $name . ' wird automatisch gesetzt.');
            }
            if (array_key_exists($name, $defaults)) {
                throw new ToolException('Das Feld ' . $name . ' steuert die Sichtbarkeit und lässt sich hier nicht setzen.');
            }

            $value = $this->value($fields[$name], $value);
            Script::check($name, $value, $update ? $dataset->getValue($name) : null);
            $dataset->setValue($name, $value);
        }

        if (!$update) {
            foreach ($defaults as $name => $value) {
                $dataset->setValue($name, $value);
            }
            foreach ($fields as $name => $field) {
                // das prio-Feld belegt sich nur im Backend-Formular selbst vor
                if (isset($input[$name]) || isset($defaults[$name]) || in_array($field->getTypeName(), self::AUTO_TYPES, true)) {
                    continue;
                }
                if ('prio' === $field->getTypeName()) {
                    $dataset->setValue($name, $this->nextPrio($tableName, $field));
                } else {
                    // wie ein leer abgeschicktes Backend-Formular: leerer Text statt NULL
                    $dataset->setValue($name, '');
                }
            }
        }

        if (!$dataset->save()) {
            throw new ToolException('Nicht gespeichert: ' . implode(' / ', array_map('strip_tags', $dataset->getMessages())));
        }

        $tool = $update ? 'update_dataset' : 'create_dataset';
        $changeId = History::record($tool, $tableName, $dataset->getId(), 0, $before, $this->state($tableName, $dataset->getId()));
        $this->tools->log($tool, ['table' => $tableName, 'id' => $dataset->getId(), 'fields' => array_keys($input)]);

        $result = ['ok' => true, 'table' => $tableName, 'id' => $dataset->getId(), 'change_id' => $changeId];
        if (!$update && [] !== $defaults) {
            $result['note'] = 'Der Datensatz ist noch nicht sichtbar. Sichtbar schaltet ihn jemand im Backend.';
        }

        return $result;
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function setStatus(array $args): array
    {
        if (!$this->statusSwitchable()) {
            throw new ToolException('Unbekanntes Werkzeug: set_dataset_status');
        }

        $this->tools->requireUser();
        $table = $this->table($args, true);
        $tableName = $table->getTableName();
        $name = array_key_first($this->tables()[$tableName]);
        if (null === $name) {
            throw new ToolException('Für ' . $tableName . ' ist kein Sichtbarkeitsfeld festgelegt.');
        }

        $id = $this->tools->int($args, 'id');
        $dataset = rex_yform_manager_dataset::get($id, $tableName);
        if (!$dataset) {
            throw new ToolException('Den Datensatz ' . $id . ' gibt es in ' . $tableName . ' nicht.');
        }

        $status = $args['status'] ?? null;
        if (is_int($status) || is_bool($status)) {
            $status = strval(intval($status));
        }
        $allowed = $this->statusValues($table, $name);
        if (!is_string($status) || ([] !== $allowed && !in_array($status, $allowed, true))) {
            throw new ToolException('status muss einer dieser Werte sein: ' . implode(', ', $allowed));
        }

        $before = $this->state($tableName, $id);
        $old = $dataset->getValue($name);
        $dataset->setValue($name, $status);
        if (!$dataset->save()) {
            throw new ToolException('Nicht gespeichert: ' . implode(' / ', array_map('strip_tags', $dataset->getMessages())));
        }

        $changeId = History::record('set_dataset_status', $tableName, $id, 0, $before, $this->state($tableName, $id));
        $this->tools->log('set_dataset_status', ['table' => $tableName, 'id' => $id, 'field' => $name, 'from' => $old, 'to' => $status]);

        return ['ok' => true, 'table' => $tableName, 'id' => $id, $name => $status, 'change_id' => $changeId];
    }

    /**
     * Erlaubte Werte des Sichtbarkeitsfelds; leer, wenn sie sich nicht aus der Felddefinition ergeben.
     *
     * @return list<string>
     */
    private function statusValues(rex_yform_manager_table $table, string $name): array
    {
        foreach ($this->fields($table) as $field) {
            if ($field->getName() !== $name) {
                continue;
            }
            if ('checkbox' === $field->getTypeName()) {
                return ['0', '1'];
            }

            $choices = $field->getElement('choices');
            if ('choice' !== $field->getTypeName() || !is_string($choices) || 1 === preg_match('/^\s*(select|\{|\[)/i', $choices) || str_contains($choices, '::')) {
                return [];
            }

            $values = [];
            foreach (explode(',', $choices) as $choice) {
                $parts = explode('=', $choice);
                $values[] = trim(end($parts));
            }

            return $values;
        }

        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function state(string $tableName, int $id): ?array
    {
        $sql = rex_sql::factory();

        return $sql->getArray('SELECT * FROM ' . $sql->escapeIdentifier($tableName) . ' WHERE id = ?', [$id])[0] ?? null;
    }

    /**
     * Felder, die sich zwischen zwei Ständen unterscheiden, ohne die automatisch gesetzten.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<string>
     */
    private function changedFields(rex_yform_manager_table $table, array $before, array $after): array
    {
        $names = [];
        foreach ($this->fields($table) as $field) {
            $name = $field->getName();
            if (!in_array($field->getTypeName(), self::AUTO_TYPES, true) && !History::same($before[$name] ?? null, $after[$name] ?? null)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $entry Eintrag aus dem Verlauf
     * @return array<string, mixed>
     */
    public function describe(array $entry): array
    {
        $table = rex_yform_manager_table::get($entry['object_table']);
        $before = $entry['state_before'];
        $after = $entry['state_after'];
        if (null === $before || null === $after) {
            $created = 'undo_change' === $entry['tool'] ? 'gelöschter Datensatz zurückgeholt' : 'Datensatz angelegt';

            return [
                'change' => null === $before ? $created : 'Datensatz gelöscht',
                'values' => array_map(Tools::shorten(...), $this->row($table, $before ?? $after)),
            ];
        }

        $fields = [];
        foreach ($this->changedFields($table, $before, $after) as $name) {
            $fields[$name] = ['before' => Tools::shorten($before[$name] ?? null), 'after' => Tools::shorten($after[$name] ?? null)];
        }

        return ['fields' => $fields];
    }

    /**
     * @param array<string, mixed> $entry Eintrag aus dem Verlauf
     * @return array<string, mixed>
     */
    public function undo(array $entry, bool $force): array
    {
        $table = $this->table(['table' => $entry['object_table']], true);
        $tableName = $table->getTableName();
        $defaults = $this->tables()[$tableName];
        $id = $entry['object_id'];
        $before = $entry['state_before'];
        $after = $entry['state_after'];
        $current = $this->state($tableName, $id);

        if (null === $after) {
            if (null !== $current) {
                throw new ToolException('Den Datensatz ' . $id . ' gibt es schon (wieder).');
            }

            $dataset = rex_yform_manager_dataset::create($tableName);
            foreach (array_merge($before, array_intersect_key($defaults, $before)) as $name => $value) {
                $dataset->setValue($name, $value);
            }
        } else {
            if (null === $current) {
                throw new ToolException('Den Datensatz ' . $id . ' gibt es nicht mehr. Wurde er über diesen Server gelöscht, zuerst das Löschen zurücknehmen.');
            }

            $dataset = rex_yform_manager_dataset::get($id, $tableName);
            $conflicts = [];
            $open = false;
            $names = $this->changedFields($table, $before, $after);
            if ([] !== array_diff($names, array_keys($defaults))) {
                $this->requireEditable($tableName, $current);
            }
            foreach ($names as $name) {
                if (isset($defaults[$name]) && !$this->statusSwitchable()) {
                    throw new ToolException('Die Sichtbarkeit zu schalten ist hier nicht freigegeben.');
                }
                if (!History::same($current[$name] ?? null, $before[$name] ?? null)) {
                    $open = true;
                }
                if (!History::same($current[$name] ?? null, $after[$name] ?? null)) {
                    $conflicts[] = $name;
                }
                $dataset->setValue($name, $before[$name] ?? null);
            }
            if (!$open) {
                throw new ToolException('Diese Änderung ist bereits zurückgenommen.');
            }
            History::requireNoConflict($conflicts, $force);
        }

        if (!$dataset->save()) {
            throw new ToolException('Nicht gespeichert: ' . implode(' / ', array_map('strip_tags', $dataset->getMessages())));
        }

        $result = [
            'ok' => true,
            'table' => $tableName,
            'id' => $id,
            'change_id' => History::record('undo_change', $tableName, $id, 0, $current, $this->state($tableName, $id)),
        ];
        if (null === $after && [] !== $defaults) {
            $result['note'] = 'Der Datensatz ist wieder da, aber nicht sichtbar.';
        }

        return $result;
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function delete(array $args): array
    {
        $this->tools->requireUser();
        $table = $this->table($args, true);
        $tableName = $table->getTableName();
        $id = $this->tools->int($args, 'id');

        $dataset = rex_yform_manager_dataset::get($id, $tableName);
        if (!$dataset) {
            throw new ToolException('Den Datensatz ' . $id . ' gibt es in ' . $tableName . ' nicht.');
        }

        if (!History::has('create_dataset', $tableName, $id)) {
            throw new ToolException('Dieser Datensatz wurde nicht über diesen Server angelegt und lässt sich hier nicht löschen.');
        }

        $before = $this->state($tableName, $id);
        if (!$dataset->delete()) {
            throw new ToolException('Der Datensatz ließ sich nicht löschen.');
        }

        $changeId = History::record('delete_dataset', $tableName, $id, 0, $before, null);
        $this->tools->log('delete_dataset', ['table' => $tableName, 'id' => $id]);

        return ['ok' => true, 'table' => $tableName, 'id' => $id, 'deleted' => true, 'change_id' => $changeId];
    }

    /**
     * Online ist ein Datensatz, dessen Sichtbarkeitsfeld nicht auf der Vorgabe für neue Datensätze steht.
     * Ohne Vorgabe lässt sich das nicht erkennen, dann gilt jeder als online.
     *
     * @param array<string, mixed> $row
     */
    private function requireEditable(string $tableName, array $row): void
    {
        if ($this->tools->onlineEditable()) {
            return;
        }

        $defaults = $this->tables()[$tableName];
        $name = array_key_first($defaults);
        if (null === $name) {
            throw new ToolException('Bei dieser Tabelle ist nicht erkennbar, ob ein Datensatz online ist. Vorhandene Datensätze dürfen deshalb auf dieser Website nicht geändert werden.');
        }
        if (!History::same($row[$name] ?? null, $defaults[$name])) {
            throw new ToolException('Der Datensatz ist online. Online-Inhalte dürfen auf dieser Website nicht geändert werden, nur Datensätze, die noch nicht sichtbar sind.');
        }
    }

    private function nextPrio(string $tableName, rex_yform_manager_field $field): int
    {
        if (1 == $field->getElement('default')) {
            return 1;
        }

        $sql = rex_sql::factory();
        $max = $sql->getArray('SELECT MAX(' . $sql->escapeIdentifier($field->getName()) . ') AS prio FROM ' . $sql->escapeIdentifier($tableName))[0]['prio'];

        return intval($max) + 1;
    }

    /**
     * @param array<mixed> $args
     */
    private function table(array $args, bool $write = false): rex_yform_manager_table
    {
        $name = $args['table'] ?? null;
        if (!is_string($name) || !isset($this->tables()[$name])) {
            throw new ToolException('Die Tabelle gibt es nicht oder sie ist hier nicht freigegeben.');
        }

        $table = rex_yform_manager_table::get($name);
        if ($write && !Access::table($table, true)) {
            throw Access::denied('diese Tabelle ändern');
        }

        return $table;
    }

    /**
     * Felder mit eigener Datenbankspalte.
     *
     * @return list<rex_yform_manager_field>
     */
    private function fields(rex_yform_manager_table $table): array
    {
        $fields = [];
        foreach ($table->getValueFields() as $field) {
            $dbType = $field->getElement('db_type');
            if (is_string($dbType) && '' !== $dbType && 'none' !== $dbType) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function row(rex_yform_manager_table $table, array $row): array
    {
        $data = ['id' => $row['id']];
        foreach ($this->fields($table) as $field) {
            $value = $row[$field->getName()] ?? null;
            if (null !== $value && '' !== $value) {
                $data[$field->getName()] = $value;
            }
        }

        return $data;
    }

    private function value(rex_yform_manager_field $field, mixed $value): string
    {
        if (is_array($value)) {
            $value = implode(',', $value);
        } elseif (is_bool($value)) {
            $value = $value ? '1' : '0';
        } elseif (null === $value) {
            $value = '';
        } elseif (!is_string($value)) {
            $value = strval($value);
        }

        $name = $field->getName();
        $items = array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item) => '' !== $item));

        switch ($field->getTypeName()) {
            case 'be_media':
                foreach ($items as $file) {
                    if (!rex_media::get($file)) {
                        throw new ToolException($name . ': Die Datei „' . $file . '“ gibt es im Medienpool nicht.');
                    }
                }

                return implode(',', $items);
            case 'be_link':
                foreach ($items as $id) {
                    if (!ctype_digit($id) || !rex_article::get(intval($id))) {
                        throw new ToolException($name . ': Die Seite „' . $id . '“ gibt es nicht.');
                    }
                }

                return implode(',', $items);
            case 'be_manager_relation':
                $target = $field->getElement('table');
                $sql = rex_sql::factory();
                foreach ($items as $id) {
                    if (!ctype_digit($id) || [] === $sql->getArray('SELECT id FROM ' . $sql->escapeIdentifier($target) . ' WHERE id = ?', [$id])) {
                        throw new ToolException($name . ': Den Datensatz „' . $id . '“ gibt es in ' . $target . ' nicht.');
                    }
                }

                return implode(',', $items);
            default:
                return $value;
        }
    }
}
