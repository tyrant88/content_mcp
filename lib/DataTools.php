<?php

namespace McpServer;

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
            if (null === $name || !rex_yform_manager_table::get($name)) {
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

        $definitions[] = $this->tools->definition('get_dataset_history', 'Gespeicherte Stände eines Datensatzes, neuester zuerst (nur bei Tabellen mit Verlauf). Jeder Eintrag ist der Stand NACH einer Änderung; der neueste entspricht also dem jetzigen Stand. Um die letzte Änderung zurückzunehmen, den zweitneuesten Eintrag wiederherstellen.', [
            'table' => $table,
            'id' => ['type' => 'integer'],
        ], ['table', 'id'], true);
        $definitions[] = $this->tools->definition('restore_dataset', 'Setzt die Felder eines Datensatzes auf einen Stand aus get_dataset_history zurück. Die Sichtbarkeit bleibt, wie sie ist.', [
            'table' => $table,
            'id' => ['type' => 'integer'],
            'snapshot_id' => ['type' => 'integer'],
        ], ['table', 'id', 'snapshot_id'], false);

        $definitions[] = $this->tools->definition('delete_dataset', 'Löscht einen Datensatz. Geht nur bei Datensätzen, die über diesen Server angelegt wurden (laut Verlauf); alle anderen lassen sich hier nicht löschen.', [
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
        return 1 == $this->addon->getConfig('status_switch');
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
            'get_dataset_history' => $this->getHistory($args),
            'restore_dataset' => $this->restore($args),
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
            $list[] = ['table' => $name, 'name' => rex_i18n::translate($table->getName()), 'datasets' => $count];
        }

        return $list;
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
            $info = ['name' => $name, 'label' => rex_i18n::translate($field->getLabel()), 'type' => $field->getTypeName()];

            foreach (['choices', 'notice'] as $element) {
                $value = $field->getElement($element);
                if (is_string($value) && '' !== $value) {
                    $info[$element] = $value;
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
            'name' => rex_i18n::translate($table->getName()),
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
        $table = $this->table($args);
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
            $this->baseline($table, $dataset);
        } else {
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

            $dataset->setValue($name, $this->value($fields[$name], $value));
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

        $this->tools->log($update ? 'update_dataset' : 'create_dataset', ['table' => $tableName, 'id' => $dataset->getId(), 'fields' => array_keys($input)]);

        $result = ['ok' => true, 'table' => $tableName, 'id' => $dataset->getId()];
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
        $table = $this->table($args);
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

        $this->baseline($table, $dataset);
        $old = $dataset->getValue($name);
        $dataset->setValue($name, $status);
        if (!$dataset->save()) {
            throw new ToolException('Nicht gespeichert: ' . implode(' / ', array_map('strip_tags', $dataset->getMessages())));
        }

        $this->tools->log('set_dataset_status', ['table' => $tableName, 'id' => $id, 'field' => $name, 'from' => $old, 'to' => $status]);

        return ['ok' => true, 'table' => $tableName, 'id' => $id, $name => $status];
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
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function getHistory(array $args): array
    {
        $table = $this->historyTable($args);
        $id = $this->tools->int($args, 'id');

        $snapshots = [];
        foreach ($this->snapshots($table->getTableName(), $id) as $row) {
            $snapshots[] = ['snapshot_id' => $row['id'], 'after' => $row['action'], 'user' => $row['user'], 'date' => $row['timestamp']];
        }

        return [
            'table' => $table->getTableName(),
            'id' => $id,
            'note' => 'Jeder Eintrag ist der Stand nach der unter „after“ genannten Änderung; der neueste entspricht dem jetzigen Stand.',
            'snapshots' => $snapshots,
        ];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function restore(array $args): array
    {
        $this->tools->requireUser();
        $table = $this->historyTable($args);
        $tableName = $table->getTableName();
        $id = $this->tools->int($args, 'id');
        $snapshotId = $this->tools->int($args, 'snapshot_id');

        $dataset = rex_yform_manager_dataset::get($id, $tableName);
        if (!$dataset) {
            throw new ToolException('Den Datensatz ' . $id . ' gibt es in ' . $tableName . ' nicht.');
        }
        if (!in_array($snapshotId, array_map('intval', array_column($this->snapshots($tableName, $id), 'id')), true)) {
            throw new ToolException('Der Stand ' . $snapshotId . ' gehört nicht zu diesem Datensatz.');
        }

        $defaults = $this->tables()[$tableName];
        $values = [];
        foreach (rex_sql::factory()->getArray('SELECT field, value FROM ' . rex::getTable('yform_history_field') . ' WHERE history_id = ?', [$snapshotId]) as $row) {
            $values[$row['field']] = $row['value'];
        }
        foreach ($this->fields($table) as $field) {
            $name = $field->getName();
            if (isset($values[$name]) && !array_key_exists($name, $defaults) && !in_array($field->getTypeName(), self::AUTO_TYPES, true)) {
                $dataset->setValue($name, $values[$name]);
            }
        }

        if (!$dataset->save()) {
            throw new ToolException('Nicht gespeichert: ' . implode(' / ', array_map('strip_tags', $dataset->getMessages())));
        }

        $this->tools->log('restore_dataset', ['table' => $tableName, 'id' => $id, 'snapshot' => $snapshotId]);

        return ['ok' => true, 'table' => $tableName, 'id' => $id];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function delete(array $args): array
    {
        $this->tools->requireUser();
        $table = $this->historyTable($args);
        $tableName = $table->getTableName();
        $id = $this->tools->int($args, 'id');

        $dataset = rex_yform_manager_dataset::get($id, $tableName);
        if (!$dataset) {
            throw new ToolException('Den Datensatz ' . $id . ' gibt es in ' . $tableName . ' nicht.');
        }

        // ältester Verlaufseintrag: angelegt vom Benutzer dieses Servers?
        $snapshots = $this->snapshots($tableName, $id);
        $first = [] === $snapshots ? null : $snapshots[array_key_last($snapshots)];
        if (null === $first || rex_yform_manager_dataset::ACTION_CREATE !== $first['action'] || $first['user'] !== rex::requireUser()->getLogin()) {
            throw new ToolException('Dieser Datensatz wurde nicht über diesen Server angelegt und lässt sich hier nicht löschen.');
        }

        if (!$dataset->delete()) {
            throw new ToolException('Der Datensatz ließ sich nicht löschen.');
        }

        $this->tools->log('delete_dataset', ['table' => $tableName, 'id' => $id]);

        return ['ok' => true, 'table' => $tableName, 'id' => $id, 'deleted' => true];
    }

    /**
     * @param array<mixed> $args
     */
    private function historyTable(array $args): rex_yform_manager_table
    {
        $table = $this->table($args);
        if (!$table->hasHistory()) {
            throw new ToolException('Für ' . $table->getTableName() . ' gibt es keinen Verlauf.');
        }

        return $table;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function snapshots(string $tableName, int $id): array
    {
        return rex_sql::factory()->getArray(
            'SELECT id, action, user, timestamp FROM ' . rex::getTable('yform_history') . ' WHERE table_name = ? AND dataset_id = ? ORDER BY id DESC',
            [$tableName, $id],
        );
    }

    /**
     * YForm sichert den Stand nach dem Speichern. Hat ein Datensatz noch keinen Eintrag,
     * wird der Ausgangsstand vorab gesichert, sonst ließe sich die erste Änderung nicht zurücknehmen.
     */
    private function baseline(rex_yform_manager_table $table, rex_yform_manager_dataset $dataset): void
    {
        if ($table->hasHistory() && [] === $this->snapshots($table->getTableName(), $dataset->getId())) {
            $dataset->makeSnapshot(rex_yform_manager_dataset::ACTION_UPDATE);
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
    private function table(array $args): rex_yform_manager_table
    {
        $name = $args['table'] ?? null;
        if (!is_string($name) || !isset($this->tables()[$name])) {
            throw new ToolException('Die Tabelle gibt es nicht oder sie ist hier nicht freigegeben.');
        }

        return rex_yform_manager_table::get($name);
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
