<?php

namespace McpServer;

use rex;
use rex_addon;
use rex_api_exception;
use rex_article;
use rex_article_cache;
use rex_article_service;
use rex_article_slice_history;
use rex_be_controller;
use rex_category;
use rex_category_service;
use rex_clang;
use rex_content_service;
use rex_extension;
use rex_extension_point;
use rex_extension_point_art_content_updated;
use rex_log_file;
use rex_media;
use rex_path;
use rex_plugin;
use rex_sql;
use rex_template;
use rex_user;
use rex_yrewrite;
use stdClass;

/**
 * Die Werkzeuge des Servers für eine REDAXO-Website.
 */
final class Tools
{
    private const FIELDS = ['value' => 20, 'media' => 10, 'medialist' => 10, 'link' => 10, 'linklist' => 10];

    public function __construct(
        private readonly rex_addon $addon,
    ) {}

    public static function logPath(): string
    {
        return rex_path::addonData('mcp_server', 'mcp.log');
    }

    public function instructions(): string
    {
        $lines = [
            'Du arbeitest an der REDAXO-Website „' . rex::getServerName() . '“ (' . rex::getServer() . ').',
            'Eine Seite (Artikel) besteht aus Blöcken (Slices). Jeder Block gehört zu einem Modul, das seine Felder und sein Aussehen festlegt.',
            'Regeln:',
            '- Baue Inhalte nur aus den vorhandenen Modulen. Neue Module, eigenes HTML, CSS oder Skripte sind nicht vorgesehen. Passt kein Modul, sag das, statt zu improvisieren.',
            '- Lies vor dem ersten Einsatz eines Moduls get_module und belege die Felder so wie in den Beispielblöcken (gleiche Feldnamen, gleiche Werteformate, gleiche HTML-Auszeichnung im Fließtext).',
            '- Inhalte sind sprachspezifisch: Jede Sprache hat eigene Blöcke. Ändere nur die Sprache, um die es geht, und weise auf die anderen Sprachen hin.',
            '- Texte, die dir die Person liefert, übernimmst du unverändert. Eigene Texte schreibst du nur, wenn sie darum bittet.',
            '- Bilder und Dateien: nur Dateinamen verwenden, die es im Medienpool schon gibt (du siehst sie in vorhandenen Blöcken). Hochladen geht hier nicht.',
            (new DataTools($this->addon, $this))->statusSwitchable()
                ? '- Neue Seiten sind offline. Online oder offline stellst du eine Seite nur, wenn die Person es für genau diese Seite ausdrücklich verlangt. Schlage es nicht vor und tu es nie nebenbei. Der Status gilt pro Sprache.'
                : '- Neue Seiten sind offline. Online stellen ist nicht deine Aufgabe, das macht die Entwicklung nach Prüfung.',
            '- Nenne nach jeder Änderung den Vorschau-Link der Seite.',
            '- Änderungen lassen sich zurücknehmen: Für Seiten und für Datentabellen mit Verlauf gibt es Werkzeuge, die frühere Stände zeigen und wiederherstellen.',
            '- Sprich mit der Person ohne Technik: keine IDs und Feldnamen, außer sie fragt danach.',
        ];

        if ([] !== (new DataTools($this->addon, $this))->tables()) {
            $lines[] = '- Neben den Seiten gibt es Datentabellen (list_tables), zum Beispiel Produkte oder News. Lies vor dem Anlegen get_table und richte dich nach den Beispieldatensätzen. Felder mit Endung _de/_en sind die Sprachfassungen im selben Datensatz; fülle alle Sprachen oder sag, welche fehlt.';
            $lines[] = (new DataTools($this->addon, $this))->statusSwitchable()
                ? '- Neue Datensätze sind zunächst nicht sichtbar. Sichtbar oder unsichtbar schaltest du einen Datensatz nur, wenn die Person es für genau diesen Datensatz ausdrücklich verlangt. Schlage es nicht vor und tu es nie nebenbei.'
                : '- Neue Datensätze sind zunächst nicht sichtbar. Sichtbar schalten ist nicht deine Aufgabe.';
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $values = [
            'type' => 'object',
            'description' => 'Feldwerte des Blocks. Schlüssel: value1–value20, media1–media10, medialist1–medialist10, link1–link10, linklist1–linklist10. media = Dateiname aus dem Medienpool, link = Artikel-ID, Listen kommagetrennt. Welche Felder ein Modul nutzt, zeigt get_module.',
            'additionalProperties' => true,
        ];
        $clang = ['type' => 'integer', 'description' => 'Sprach-ID aus get_structure. Ohne Angabe die Standardsprache.'];

        $data = new DataTools($this->addon, $this);

        $status = [];
        if ($data->statusSwitchable()) {
            $status[] = $this->definition('set_article_status', 'Stellt eine Seite in einer Sprache online oder offline. Nur verwenden, wenn die Person das für genau diese Seite ausdrücklich verlangt – nie von dir aus und nie als Teil einer anderen Aufgabe.', [
                'article_id' => ['type' => 'integer'],
                'clang_id' => $clang,
                'online' => ['type' => 'boolean'],
            ], ['article_id', 'online'], false);
        }

        $history = [];
        if (rex_plugin::get('structure', 'history')->isAvailable()) {
            $history[] = $this->definition('get_article_history', 'Gespeicherte frühere Stände einer Seite in einer Sprache, neuester zuerst. Jeder Eintrag ist der Stand der ganzen Seite unmittelbar VOR einer Änderung. Um die letzte Änderung zurückzunehmen, den neuesten Eintrag wiederherstellen.', [
                'article_id' => ['type' => 'integer'],
                'clang_id' => $clang,
            ], ['article_id'], true);
            $history[] = $this->definition('restore_article', 'Setzt alle Blöcke einer Seite in einer Sprache auf einen früheren Stand aus get_article_history zurück. Der jetzige Stand wird vorher selbst als Eintrag gesichert. Die Blöcke bekommen dabei neue IDs – danach get_article neu lesen.', [
                'article_id' => ['type' => 'integer'],
                'clang_id' => $clang,
                'date' => ['type' => 'string', 'description' => 'Zeitpunkt des Eintrags, genau wie von get_article_history geliefert.'],
            ], ['article_id', 'date'], false);
        }

        return array_merge([
            $this->definition('get_structure', 'Seitenbaum der Website: Sprachen, Kategorien und Artikel mit ID, Name, Online-Status und Adresse.', [
                'clang_id' => $clang,
            ], [], true),
            $this->definition('list_modules', 'Alle einsetzbaren Module mit ID, Name und Anzahl der Blöcke, die sie nutzen.', [], [], true),
            $this->definition('get_module', 'Ein Modul im Detail: Eingabemaske und Ausgabe (PHP/HTML-Quelltext, daraus ergeben sich die Felder) und Beispielblöcke von der Website.', [
                'module_id' => ['type' => 'integer'],
            ], ['module_id'], true),
            $this->definition('get_article', 'Eine Seite mit allen Blöcken in Reihenfolge: Modul, Feldwerte, Adresse und Vorschau-Link.', [
                'article_id' => ['type' => 'integer'],
                'clang_id' => $clang,
            ], ['article_id'], true),
            $this->definition('update_slice', 'Ändert Felder eines vorhandenen Blocks. Nur die angegebenen Felder werden überschrieben, alle anderen bleiben.', [
                'slice_id' => ['type' => 'integer'],
                'values' => $values,
            ], ['slice_id', 'values'], false),
            $this->definition('add_slice', 'Legt einen neuen Block aus einem vorhandenen Modul auf einer Seite an.', [
                'article_id' => ['type' => 'integer'],
                'clang_id' => $clang,
                'module_id' => ['type' => 'integer'],
                'ctype_id' => ['type' => 'integer', 'description' => 'Inhaltsbereich der Seite, siehe get_article. Standard 1.'],
                'after_slice_id' => ['type' => 'integer', 'description' => 'Der neue Block kommt direkt hinter diesen Block. 0 = an den Anfang. Ohne Angabe ans Ende.'],
                'values' => $values,
            ], ['article_id', 'module_id', 'values'], false),
            $this->definition('move_slice', 'Verschiebt einen Block um eine Position nach oben oder unten.', [
                'slice_id' => ['type' => 'integer'],
                'direction' => ['type' => 'string', 'enum' => ['up', 'down']],
            ], ['slice_id', 'direction'], false),
            $this->definition('delete_slice', 'Löscht einen Block. Nur auf Offline-Seiten.', [
                'slice_id' => ['type' => 'integer'],
            ], ['slice_id'], false),
            $this->definition('create_article', 'Legt eine neue, leere Seite in einer Kategorie an. Sie ist offline und existiert in allen Sprachen.', [
                'category_id' => ['type' => 'integer', 'description' => 'ID der Kategorie, 0 = oberste Ebene.'],
                'name' => ['type' => 'string'],
            ], ['category_id', 'name'], false),
            $this->definition('delete_article', 'Löscht eine Seite samt Blöcken in allen Sprachen, endgültig und ohne Verlauf. Geht nur bei Seiten, die über diesen Server angelegt wurden; alle anderen lassen sich hier nicht löschen.', [
                'article_id' => ['type' => 'integer'],
            ], ['article_id'], false),
        ], $history, $status, [] === $data->tables() ? [] : $data->definitions());
    }

    /**
     * @param array<mixed> $args
     */
    public function call(string $name, array $args): mixed
    {
        return match ($name) {
            'get_structure' => $this->getStructure($args),
            'list_modules' => $this->listModules(),
            'get_module' => $this->getModule($args),
            'get_article' => $this->getArticle($args),
            'update_slice' => $this->updateSlice($args),
            'add_slice' => $this->addSlice($args),
            'move_slice' => $this->moveSlice($args),
            'delete_slice' => $this->deleteSlice($args),
            'create_article' => $this->createArticle($args),
            'delete_article' => $this->deleteArticle($args),
            'set_article_status' => $this->setArticleStatus($args),
            'get_article_history' => $this->getArticleHistory($args),
            'restore_article' => $this->restoreArticle($args),
            default => (new DataTools($this->addon, $this))->call($name, $args),
        };
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    public function definition(string $name, string $description, array $properties, array $required, bool $readOnly): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => [
                'type' => 'object',
                'properties' => [] === $properties ? new stdClass() : $properties,
                'required' => $required,
            ],
            'annotations' => ['readOnlyHint' => $readOnly, 'destructiveHint' => str_starts_with($name, 'delete_'), 'openWorldHint' => false],
        ];
    }

    // ----- Lesen

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function getStructure(array $args): array
    {
        $clangId = $this->clang($args);

        $languages = [];
        foreach (rex_clang::getAll() as $clang) {
            $languages[] = ['id' => $clang->getId(), 'code' => $clang->getCode(), 'name' => $clang->getName(), 'online' => $clang->isOnline()];
        }

        $categories = [];
        foreach (rex_category::getRootCategories(false, $clangId) as $category) {
            $categories[] = $this->categoryNode($category);
        }

        $articles = [];
        foreach (rex_article::getRootArticles(false, $clangId) as $article) {
            $articles[] = $this->articleNode($article);
        }

        return [
            'languages' => $languages,
            'clang_id' => $clangId,
            'note' => 'Eine Kategorie ist zugleich eine Seite (ihr Startartikel) mit derselben ID.',
            'articles' => $articles,
            'categories' => $categories,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function categoryNode(rex_category $category): array
    {
        $node = $this->articleNode($category->getStartArticle());
        $node['name'] = $category->getName();

        $articles = [];
        foreach ($category->getArticles(false) as $article) {
            if (!$article->isStartArticle()) {
                $articles[] = $this->articleNode($article);
            }
        }
        if ([] !== $articles) {
            $node['articles'] = $articles;
        }

        $children = [];
        foreach ($category->getChildren(false) as $child) {
            $children[] = $this->categoryNode($child);
        }
        if ([] !== $children) {
            $node['categories'] = $children;
        }

        return $node;
    }

    /**
     * @return array<string, mixed>
     */
    private function articleNode(rex_article $article): array
    {
        return [
            'id' => $article->getId(),
            'name' => $article->getName(),
            'online' => $article->isOnline(),
            'url' => $this->url($article),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listModules(): array
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT m.id, m.name, COUNT(s.id) AS slices
               FROM ' . rex::getTable('module') . ' m
               LEFT JOIN ' . rex::getTable('article_slice') . ' s ON s.module_id = m.id AND s.revision = 0
              GROUP BY m.id, m.name
              ORDER BY m.name',
        );

        $modules = [];
        foreach ($rows as $row) {
            if (!$this->isBlocked($row['id'])) {
                $modules[] = ['id' => $row['id'], 'name' => $row['name'], 'slices' => $row['slices']];
            }
        }

        return $modules;
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function getModule(array $args): array
    {
        $module = $this->module($this->int($args, 'module_id'));

        $rows = rex_sql::factory()->getArray(
            'SELECT * FROM ' . rex::getTable('article_slice') . ' WHERE module_id = ? AND revision = 0 ORDER BY updatedate DESC LIMIT 3',
            [$module['id']],
        );

        $examples = [];
        foreach ($rows as $row) {
            $article = rex_article::get($row['article_id'], $row['clang_id']);
            $examples[] = [
                'slice_id' => $row['id'],
                'article_id' => $row['article_id'],
                'clang_id' => $row['clang_id'],
                'article' => $article?->getName(),
                'url' => $article ? $this->url($article) : null,
                'values' => $this->sliceValues($row),
            ];
        }

        return [
            'id' => $module['id'],
            'name' => $module['name'],
            'input' => $module['input'],
            'output' => $module['output'],
            'examples' => $examples,
        ];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function getArticle(array $args): array
    {
        $article = $this->article($this->int($args, 'article_id'), $this->clang($args));

        $names = [];
        foreach (rex_sql::factory()->getArray('SELECT id, name FROM ' . rex::getTable('module')) as $row) {
            $names[$row['id']] = $row['name'];
        }

        $rows = rex_sql::factory()->getArray(
            'SELECT * FROM ' . rex::getTable('article_slice') . ' WHERE article_id = ? AND clang_id = ? AND revision = 0 ORDER BY ctype_id, priority',
            [$article->getId(), $article->getClangId()],
        );

        $slices = [];
        foreach ($rows as $row) {
            if ($this->isBlocked($row['module_id'])) {
                $slices[] = ['slice_id' => $row['id'], 'ctype_id' => $row['ctype_id'], 'note' => 'Block eines gesperrten Moduls, nicht änderbar.'];
                continue;
            }
            $slices[] = [
                'slice_id' => $row['id'],
                'ctype_id' => $row['ctype_id'],
                'module_id' => $row['module_id'],
                'module' => $names[$row['module_id']] ?? null,
                'online' => 1 == $row['status'],
                'values' => $this->sliceValues($row),
            ];
        }

        $ctypes = [];
        foreach ((new rex_template($article->getTemplateId()))->getCtypes() as $ctype) {
            $ctypes[$ctype->getId()] = $ctype->getName();
        }

        return [
            'id' => $article->getId(),
            'clang_id' => $article->getClangId(),
            'name' => $article->getName(),
            'online' => $article->isOnline(),
            'category_id' => $article->getCategoryId(),
            'url' => $this->url($article),
            'preview_url' => $this->previewUrl($article),
            'ctypes' => [] === $ctypes ? [1 => 'Standard'] : $ctypes,
            'slices' => $slices,
        ];
    }

    // ----- Schreiben

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function updateSlice(array $args): array
    {
        $this->requireUser();
        $slice = $this->slice($this->int($args, 'slice_id'));
        $article = $this->writableArticle($slice['article_id'], $slice['clang_id']);
        $this->module($slice['module_id']);
        $values = $this->values($args);

        $sql = rex_sql::factory();
        $sql->setTable(rex::getTable('article_slice'));
        $sql->setWhere(['id' => $slice['id']]);
        foreach ($values as $field => $value) {
            $sql->setValue($field, $value);
        }
        $sql->addGlobalUpdateFields();

        rex_extension::registerPoint(new rex_extension_point('SLICE_UPDATE', '', [
            'slice_id' => $slice['id'],
            'article_id' => $slice['article_id'],
            'clang_id' => $slice['clang_id'],
            'slice_revision' => 0,
        ]));

        $sql->update();

        rex_extension::registerPoint(new rex_extension_point('SLICE_UPDATED', '', [
            'article_id' => $slice['article_id'],
            'clang' => $slice['clang_id'],
            'function' => 'edit',
            'slice_id' => $slice['id'],
            'page' => rex_be_controller::getCurrentPage(),
            'ctype' => $slice['ctype_id'],
            'category_id' => $article->getCategoryId(),
            'module_id' => $slice['module_id'],
            'article_revision' => 0,
            'slice_revision' => 0,
        ]));
        rex_extension::registerPoint(new rex_extension_point_art_content_updated($article, 'slice_updated', ''));

        $this->touchArticle($article);
        $this->log('update_slice', ['slice' => $slice['id'], 'article' => $article->getId(), 'clang' => $article->getClangId(), 'fields' => array_keys($values)]);

        return ['ok' => true, 'slice_id' => $slice['id'], 'preview_url' => $this->previewUrl($article)];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function addSlice(array $args): array
    {
        $this->requireUser();
        $article = $this->writableArticle($this->int($args, 'article_id'), $this->clang($args));
        $module = $this->module($this->int($args, 'module_id'));
        $ctypeId = isset($args['ctype_id']) ? $this->int($args, 'ctype_id') : 1;
        $data = $this->values($args);

        if (isset($args['after_slice_id'])) {
            $afterId = $this->int($args, 'after_slice_id');
            if (0 === $afterId) {
                $data['priority'] = 1;
            } else {
                $after = $this->slice($afterId);
                if ($after['article_id'] != $article->getId() || $after['clang_id'] != $article->getClangId() || $after['ctype_id'] != $ctypeId) {
                    throw new ToolException('after_slice_id gehört nicht zu dieser Seite, Sprache und diesem Inhaltsbereich.');
                }
                $data['priority'] = $after['priority'] + 1;
            }
        }

        rex_extension::registerPoint(new rex_extension_point('SLICE_ADD', '', [
            'article_id' => $article->getId(),
            'clang_id' => $article->getClangId(),
            'slice_revision' => 0,
        ]));

        $before = rex_sql::factory()->getArray('SELECT MAX(id) AS id FROM ' . rex::getTable('article_slice'))[0]['id'] ?? 0;
        rex_content_service::addSlice($article->getId(), $article->getClangId(), $ctypeId, $module['id'], $data);
        $row = rex_sql::factory()->getArray(
            'SELECT id FROM ' . rex::getTable('article_slice') . ' WHERE article_id = ? AND clang_id = ? AND id > ? ORDER BY id DESC LIMIT 1',
            [$article->getId(), $article->getClangId(), $before ?? 0],
        );
        $sliceId = $row[0]['id'] ?? null;

        $this->touchArticle($article);
        $this->log('add_slice', ['slice' => $sliceId, 'article' => $article->getId(), 'clang' => $article->getClangId(), 'module' => $module['name']]);

        return ['ok' => true, 'slice_id' => $sliceId, 'preview_url' => $this->previewUrl($article)];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function moveSlice(array $args): array
    {
        $this->requireUser();
        $slice = $this->slice($this->int($args, 'slice_id'));
        $article = $this->writableArticle($slice['article_id'], $slice['clang_id']);
        $direction = $args['direction'] ?? null;
        if ('up' !== $direction && 'down' !== $direction) {
            throw new ToolException('direction muss „up“ oder „down“ sein.');
        }

        try {
            rex_content_service::moveSlice($slice['id'], $slice['clang_id'], 'move' . $direction);
        } catch (rex_api_exception $e) {
            throw new ToolException($e->getMessage());
        }

        $this->touchArticle($article);
        $this->log('move_slice', ['slice' => $slice['id'], 'article' => $article->getId(), 'clang' => $article->getClangId(), 'direction' => $direction]);

        return ['ok' => true, 'preview_url' => $this->previewUrl($article)];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function deleteSlice(array $args): array
    {
        $this->requireUser();
        $slice = $this->slice($this->int($args, 'slice_id'));
        $article = $this->writableArticle($slice['article_id'], $slice['clang_id']);
        $this->module($slice['module_id']);

        if ($article->isOnline()) {
            throw new ToolException('Blöcke lassen sich nur auf Offline-Seiten löschen. Diese Seite ist online.');
        }

        rex_content_service::deleteSlice($slice['id']);

        $this->touchArticle($article);
        $this->log('delete_slice', ['slice' => $slice['id'], 'article' => $article->getId(), 'clang' => $article->getClangId()]);

        return ['ok' => true, 'preview_url' => $this->previewUrl($article)];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function createArticle(array $args): array
    {
        $this->requireUser();
        $categoryId = $this->int($args, 'category_id');
        $name = is_string($args['name'] ?? null) ? trim($args['name']) : '';
        if ('' === $name) {
            throw new ToolException('name fehlt.');
        }
        if (0 !== $categoryId && !rex_category::get($categoryId)) {
            throw new ToolException('Die Kategorie ' . $categoryId . ' gibt es nicht.');
        }

        $newId = null;
        rex_extension::register('ART_ADDED', static function (rex_extension_point $ep) use (&$newId) {
            $newId = $ep->getParam('id');
        });

        try {
            rex_article_service::addArticle(['name' => $name, 'category_id' => $categoryId, 'priority' => 10000, 'template_id' => 0]);
        } catch (rex_api_exception $e) {
            throw new ToolException($e->getMessage());
        }

        if (class_exists(rex_yrewrite::class)) {
            // yrewrite erneuert seine Pfade bei neuen Artikeln nur im Backend
            rex_yrewrite::generatePathFile([]);
        }

        $article = $this->article($newId, rex_clang::getStartId());
        $this->log('create_article', ['article' => $article->getId(), 'category' => $categoryId, 'name' => $name]);

        return [
            'ok' => true,
            'article_id' => $article->getId(),
            'online' => false,
            'note' => 'Die Seite ist offline und existiert in allen Sprachen, noch ohne Blöcke.',
            'preview_url' => $this->previewUrl($article),
        ];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function deleteArticle(array $args): array
    {
        $this->requireUser();
        $article = $this->article($this->int($args, 'article_id'), rex_clang::getStartId());
        if ($article->isStartArticle()) {
            throw new ToolException('Kategorien lassen sich hier nicht löschen.');
        }

        $login = rex::requireUser()->getLogin();
        foreach (rex_sql::factory()->getArray('SELECT createuser FROM ' . rex::getTable('article') . ' WHERE id = ?', [$article->getId()]) as $row) {
            if ($row['createuser'] !== $login) {
                throw new ToolException('Diese Seite wurde nicht über diesen Server angelegt und lässt sich hier nicht löschen.');
            }
        }

        try {
            rex_article_service::deleteArticle($article->getId());
        } catch (rex_api_exception $e) {
            throw new ToolException($e->getMessage());
        }

        if (class_exists(rex_yrewrite::class)) {
            // yrewrite erneuert seine Pfade beim Löschen nur im Backend
            rex_yrewrite::generatePathFile([]);
        }

        $this->log('delete_article', ['article' => $article->getId(), 'name' => $article->getName()]);

        return ['ok' => true, 'article_id' => $article->getId(), 'deleted' => true];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function setArticleStatus(array $args): array
    {
        if (!(new DataTools($this->addon, $this))->statusSwitchable()) {
            throw new ToolException('Unbekanntes Werkzeug: set_article_status');
        }

        $this->requireUser();
        $article = $this->article($this->int($args, 'article_id'), $this->clang($args));
        if (!is_bool($args['online'] ?? null)) {
            throw new ToolException('online muss true oder false sein.');
        }
        $status = $args['online'] ? 1 : 0;

        try {
            if ($article->isStartArticle()) {
                rex_category_service::categoryStatus($article->getId(), $article->getClangId(), $status);
            } else {
                rex_article_service::articleStatus($article->getId(), $article->getClangId(), $status);
            }
        } catch (rex_api_exception $e) {
            throw new ToolException($e->getMessage());
        }

        if (class_exists(rex_yrewrite::class)) {
            // yrewrite erneuert seine Pfade bei Statuswechseln nur im Backend
            rex_yrewrite::generatePathFile([]);
        }

        $this->log('set_article_status', ['article' => $article->getId(), 'clang' => $article->getClangId(), 'from' => $article->isOnline() ? 1 : 0, 'to' => $status]);

        return ['ok' => true, 'article_id' => $article->getId(), 'clang_id' => $article->getClangId(), 'online' => 1 === $status, 'url' => $this->url($article)];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function getArticleHistory(array $args): array
    {
        $this->requireHistory();
        $article = $this->article($this->int($args, 'article_id'), $this->clang($args));

        $snapshots = [];
        foreach (rex_article_slice_history::getSnapshots($article->getId(), $article->getClangId()) as $row) {
            $snapshots[] = ['date' => $row['history_date'], 'before' => $row['history_type'], 'user' => $row['history_user']];
        }

        return [
            'article_id' => $article->getId(),
            'clang_id' => $article->getClangId(),
            'note' => 'Jeder Eintrag ist der Stand vor der unter „before“ genannten Änderung. Ein Stand ohne Blöcke (leere Seite) wird nicht gespeichert.',
            'snapshots' => $snapshots,
        ];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function restoreArticle(array $args): array
    {
        $this->requireHistory();
        $this->requireUser();
        $article = $this->writableArticle($this->int($args, 'article_id'), $this->clang($args));
        $date = is_string($args['date'] ?? null) ? $args['date'] : '';

        if (!rex_article_slice_history::restoreSnapshot($date, $article->getId(), $article->getClangId())) {
            throw new ToolException('Zu diesem Zeitpunkt gibt es für die Seite keinen gespeicherten Stand.');
        }

        $this->touchArticle($article);
        $this->log('restore_article', ['article' => $article->getId(), 'clang' => $article->getClangId(), 'date' => $date]);

        return ['ok' => true, 'note' => 'Die Blöcke haben neue IDs.', 'preview_url' => $this->previewUrl($article)];
    }

    private function requireHistory(): void
    {
        if (!rex_plugin::get('structure', 'history')->isAvailable()) {
            throw new ToolException('Auf dieser Website gibt es keinen Verlauf für Seiten.');
        }
    }

    // ----- Helfer

    /**
     * @param array<mixed> $args
     */
    public function int(array $args, string $key): int
    {
        $value = $args[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return intval($value);
        }

        throw new ToolException($key . ' fehlt oder ist keine ganze Zahl.');
    }

    /**
     * @param array<mixed> $args
     */
    private function clang(array $args): int
    {
        if (!isset($args['clang_id'])) {
            return rex_clang::getStartId();
        }

        $clangId = $this->int($args, 'clang_id');
        if (!rex_clang::exists($clangId)) {
            throw new ToolException('Die Sprache ' . $clangId . ' gibt es nicht.');
        }

        return $clangId;
    }

    private function article(int $articleId, int $clangId): rex_article
    {
        $article = rex_article::get($articleId, $clangId);
        if (!$article) {
            throw new ToolException('Die Seite ' . $articleId . ' gibt es in der Sprache ' . $clangId . ' nicht.');
        }

        return $article;
    }

    private function writableArticle(int $articleId, int $clangId): rex_article
    {
        $article = $this->article($articleId, $clangId);
        if ($article->isOnline() && 1 != $this->addon->getConfig('online_edit')) {
            throw new ToolException('Die Seite „' . $article->getName() . '“ ist online. Online-Seiten dürfen auf dieser Website nicht geändert werden, nur Offline-Seiten.');
        }

        return $article;
    }

    /**
     * @return array<string, mixed>
     */
    private function slice(int $sliceId): array
    {
        $rows = rex_sql::factory()->getArray('SELECT * FROM ' . rex::getTable('article_slice') . ' WHERE id = ? AND revision = 0', [$sliceId]);
        if ([] === $rows) {
            throw new ToolException('Den Block ' . $sliceId . ' gibt es nicht.');
        }

        return $rows[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function module(int $moduleId): array
    {
        $rows = rex_sql::factory()->getArray('SELECT id, name, input, output FROM ' . rex::getTable('module') . ' WHERE id = ?', [$moduleId]);
        if ([] === $rows || $this->isBlocked($moduleId)) {
            throw new ToolException('Das Modul ' . $moduleId . ' gibt es nicht oder es ist hier nicht freigegeben.');
        }

        return $rows[0];
    }

    private function isBlocked(int $moduleId): bool
    {
        $blocked = $this->addon->getConfig('blocked_modules', []);
        if (is_string($blocked)) {
            $blocked = array_filter(explode('|', $blocked), static fn (string $id) => '' !== $id);
        }

        return is_array($blocked) && in_array($moduleId, array_map('intval', $blocked), true);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function sliceValues(array $row): array
    {
        $values = [];
        foreach (self::FIELDS as $prefix => $count) {
            for ($i = 1; $i <= $count; ++$i) {
                $value = $row[$prefix . $i] ?? null;
                if (null !== $value && '' !== $value) {
                    $values[$prefix . $i] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * @param array<mixed> $args
     * @return array<string, string|int|null>
     */
    private function values(array $args): array
    {
        $input = $args['values'] ?? null;
        if (!is_array($input) || [] === $input) {
            throw new ToolException('values fehlt oder ist leer.');
        }

        $values = [];
        foreach ($input as $field => $value) {
            if (!is_string($field) || 1 !== preg_match('/^(value|medialist|media|linklist|link)(\d+)$/', $field, $match) || $match[2] < 1 || $match[2] > self::FIELDS[$match[1]]) {
                throw new ToolException('Unbekanntes Feld: ' . $field);
            }

            if (is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            } elseif (is_bool($value)) {
                $value = $value ? '1' : '0';
            } elseif (null === $value) {
                $value = '';
            } elseif (!is_string($value)) {
                $value = strval($value);
            }

            $values[$field] = match ($match[1]) {
                'media' => $this->mediaValue($field, $value),
                'medialist' => implode(',', array_map(fn (string $file) => $this->mediaValue($field, $file), $this->listItems($value))),
                'link' => $this->linkValue($field, $value),
                'linklist' => implode(',', array_map(fn (string $id) => $this->linkValue($field, $id), $this->listItems($value))),
                default => $value,
            };
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private function listItems(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item) => '' !== $item));
    }

    private function mediaValue(string $field, string $file): string
    {
        if ('' !== $file && !rex_media::get($file)) {
            throw new ToolException($field . ': Die Datei „' . $file . '“ gibt es im Medienpool nicht.');
        }

        return $file;
    }

    private function linkValue(string $field, string $id): ?int
    {
        if ('' === $id) {
            return null;
        }
        if (!ctype_digit($id) || !rex_article::get(intval($id))) {
            throw new ToolException($field . ': Die Seite „' . $id . '“ gibt es nicht.');
        }

        return intval($id);
    }

    public function requireUser(): void
    {
        $login = $this->addon->getConfig('user');
        $user = is_string($login) && '' !== $login ? rex_user::forLogin($login) : null;
        if (!$user) {
            throw new ToolException('Auf dieser Website ist nur Lesen freigegeben (kein Benutzer für Änderungen eingestellt).');
        }

        rex::setProperty('user', $user);
    }

    private function touchArticle(rex_article $article): void
    {
        $sql = rex_sql::factory();
        $sql->setTable(rex::getTable('article'));
        $sql->setWhere(['id' => $article->getId(), 'clang_id' => $article->getClangId()]);
        $sql->addGlobalUpdateFields();
        $sql->update();

        rex_article_cache::delete($article->getId(), $article->getClangId());
    }

    private function url(rex_article $article): string
    {
        if (class_exists(rex_yrewrite::class)) {
            return rex_yrewrite::getFullUrlByArticleId($article->getId(), $article->getClangId(), [], '&');
        }

        return rtrim(rex::getServer(), '/') . '/' . ltrim(rex_getUrl($article->getId(), $article->getClangId(), [], '&'), '/');
    }

    private function previewUrl(rex_article $article): string
    {
        $url = $this->url($article);
        $query = trim($this->addon->getConfig('preview_query', ''), '?& ');
        if ('' === $query) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . $query;
    }

    /**
     * @param array<string, mixed> $detail
     */
    public function log(string $tool, array $detail): void
    {
        rex_log_file::factory(self::logPath(), 2_000_000)->add([
            $tool,
            json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
