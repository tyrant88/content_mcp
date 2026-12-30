<?php

namespace ContentMcp;

use rex;
use rex_addon;
use rex_api_exception;
use rex_article;
use rex_article_cache;
use rex_article_service;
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
use rex_sql;
use rex_sql_util;
use rex_template;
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
        return rex_path::addonData('content_mcp', 'mcp.log');
    }

    public function instructions(): string
    {
        $lines = [
            'Du arbeitest an der REDAXO-Website „' . rex::getServerName() . '“ (' . rex::getServer() . ').',
            'Eine Seite (Artikel) besteht aus Blöcken (Slices). Jeder Block gehört zu einem Modul, das seine Felder und sein Aussehen festlegt.',
            'Regeln:',
            ...($this->textsOnly() ? ['- Auf dieser Website änderst du nur Texte, die es schon gibt. Einstellungen, Bilder, Links, Blöcke, Seiten und Datensätze bleiben, wie sie sind. In Fließtexten darfst du Absätze, Umbrüche, fett, kursiv und Listen setzen, alles andere HTML bleibt unverändert. Braucht es mehr, sag der Person, dass das im Backend gemacht werden muss.'] : []),
            '- Baue Inhalte nur aus den vorhandenen Modulen. Neue Module, eigenes HTML, CSS oder Skripte sind nicht vorgesehen; Skripte und eingebettete fremde Seiten (iframe) lehnt der Server ab. Passt kein Modul, sag das, statt zu improvisieren.',
            '- Lies vor dem ersten Einsatz eines Moduls get_module und belege die Felder so wie in den Beispielblöcken (gleiche Feldnamen, gleiche Werteformate, gleiche HTML-Auszeichnung im Fließtext).',
            '- Wie ein Block aussieht (Abstand, Farbe, Ausrichtung, Spalten und so weiter), steuern die Einstellungen seines Moduls. Geht es darum, auch bei vorhandenen Blöcken, sieh zuerst in „fields“ von get_module nach und setze bei Auswahlfeldern nur Werte aus „options“. Ist der Wunsch nicht eindeutig, nenne der Person die Möglichkeiten mit ihren Bezeichnungen. Gibt es keine passende Einstellung, sag das.',
            '- Inhalte sind sprachspezifisch: Jede Sprache hat eigene Blöcke. Ändere nur die Sprache, um die es geht, und weise auf die anderen Sprachen hin.',
            '- Texte, die dir die Person liefert, übernimmst du unverändert. Eigene Texte schreibst du nur, wenn sie darum bittet.',
            ...($this->textsOnly() ? [] : ['- Bilder und Dateien: nur Dateinamen verwenden, die es im Medienpool schon gibt (du siehst sie in vorhandenen Blöcken und in list_uploads). Neue Dateien der Person kommen über create_upload_link in den Medienpool: wenn möglich lädst du sie selbst hoch, sonst gibst du ihr den Link. Nur Dateien hochladen, die die Person dir gegeben hat.']),
            (new DataTools($this->addon, $this))->statusSwitchable()
                ? '- Neue Seiten sind offline. Online oder offline stellst du eine Seite nur, wenn die Person es für genau diese Seite ausdrücklich verlangt. Schlage es nicht vor und tu es nie nebenbei. Der Status gilt pro Sprache.'
                : '- Neue Seiten sind offline. Online stellen ist nicht deine Aufgabe, das macht die Entwicklung nach Prüfung.',
            ...($this->articlesCreatable() ? [] : ['- Neue Seiten anzulegen ist auf dieser Website nicht freigegeben. Braucht es eine, sag der Person, dass sie im Backend angelegt werden muss.']),
            ...($this->metaFields()->enabled() ? ['- Angaben zur Seite als Ganzes, etwa Datum, Ort oder Vorschaubild, stehen in Metafeldern: get_article zeigt sie unter „meta“, bei Auswahlfeldern mit den zulässigen Werten.' . ($this->textsOnly() ? ' Du kannst sie nur lesen.' : ' Ändern mit set_article_meta. Sieh dir vor dem Ausfüllen eine ähnliche Seite an und schreib die Angaben in derselben Form. Fehlt der Person eine Angabe, frag nach, statt sie zu erfinden.')] : []),
            ...($this->articlesCreatable() ? [$this->onlineEditable()
                ? '- Änderungen an einer Seite, die online ist, zeigst du der Person zuerst an einer Kopie: neue, entfernte oder verschobene Blöcke, geändertes Aussehen, neue oder umgeschriebene Textabschnitte. Lege dazu mit create_preview_copy eine Vorschau-Kopie an, ändere nur dort und gib der Person den Vorschau-Link der Kopie. Erst nach ihrer Freigabe machst du genau dieselben Änderungen an der Originalseite und löschst danach die Kopie mit delete_article. Direkt an der Originalseite änderst du nur kleine Textkorrekturen, etwa einen Tippfehler oder eine Zahl, oder wenn die Person es ausdrücklich so will. Baue die Kopie nicht aus einzelnen Blöcken nach. Für anderes ist create_preview_copy nicht da: Neue Seiten legst du mit create_article an.'
                : '- Soll sich eine Seite ändern, die online ist: Lege mit create_preview_copy eine Vorschau-Kopie an, ändere dort und gib der Person den Vorschau-Link der Kopie. Die Originalseite kannst du nicht ändern. Sag der Person, dass der freigegebene Stand im Backend übernommen werden muss. Baue die Kopie nicht aus einzelnen Blöcken nach. Für anderes ist create_preview_copy nicht da: Neue Seiten legst du mit create_article an.'] : []),
            '- Nenne nach jeder Änderung den Vorschau-Link der Seite (preview_url), vollständig und unverändert.',
            '- Jede Änderung über diesen Server wird mit dem Stand davor gespeichert und lässt sich mit undo_change zurücknehmen, auch das Löschen. list_changes zeigt die bisherigen Änderungen, auch aus früheren Gesprächen und von anderen Personen („by“ nennt den Zugang). Änderungen eines anderen Zugangs nimmst du nur zurück, wenn die Person das ausdrücklich verlangt. Änderungen, die jemand im Backend gemacht hat, stehen dort nicht.',
            '- Sprich mit der Person ohne Technik: keine IDs und Feldnamen, außer sie fragt danach.',
        ];

        if ([] !== (new DataTools($this->addon, $this))->tables()) {
            if ($this->textsOnly()) {
                $lines[] = '- Neben den Seiten gibt es Datentabellen (list_tables), zum Beispiel Produkte oder News. Du kannst sie nur lesen.';

                return implode("\n", $lines);
            }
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

        $create = [];
        if ($this->articlesCreatable()) {
            $create[] = $this->definition('create_article', 'Legt eine neue, leere Seite in einer Kategorie an. Sie ist offline und existiert in allen Sprachen.', [
                'category_id' => ['type' => 'integer', 'description' => 'ID der Kategorie. Oberste Ebene einer Website: die category_id aus „websites“ in get_structure.'],
                'name' => ['type' => 'string'],
            ], ['category_id', 'name'], false);
            $create[] = $this->definition('create_preview_copy', 'Legt von einer Online-Seite eine Vorschau-Kopie an: offline, in derselben Kategorie, mit allen Blöcken und Metafeldern in allen Sprachen, Name mit dem Zusatz „Kopie“. Nur dafür da, der Person eine Änderung zu zeigen, bevor sie an der Originalseite gemacht wird. Die Kopie lässt sich nicht online stellen und wird nach der Freigabe mit delete_article gelöscht. Nicht geeignet, um neue Seiten nach dem Muster einer vorhandenen anzulegen.', [
                'article_id' => ['type' => 'integer'],
            ], ['article_id'], false);
        }

        $meta = [];
        if ($this->metaFields()->enabled()) {
            $meta[] = $this->definition('set_article_meta', 'Setzt Metafelder einer Seite in einer Sprache. Nur die angegebenen Felder werden überschrieben, alle anderen bleiben. Welche Felder es auf der Seite gibt, zeigt get_article unter „meta“.', [
                'article_id' => ['type' => 'integer'],
                'clang_id' => $clang,
                'values' => [
                    'type' => 'object',
                    'description' => 'Neue Werte, Schlüssel ist „field“ aus „meta“. Auswahlfelder: ein Wert aus „options“, bei „multiple“ eine Liste. media = Dateiname aus dem Medienpool, link = Artikel-ID, Listen kommagetrennt. Leerer Text leert das Feld.',
                    'additionalProperties' => true,
                ],
            ], ['article_id', 'values'], false);
        }

        $status = [];
        if ($data->statusSwitchable()) {
            $status[] = $this->definition('set_article_status', 'Stellt eine Seite in einer Sprache online oder offline. Nur verwenden, wenn die Person das für genau diese Seite ausdrücklich verlangt – nie von dir aus und nie als Teil einer anderen Aufgabe.', [
                'article_id' => ['type' => 'integer'],
                'clang_id' => $clang,
                'online' => ['type' => 'boolean'],
            ], ['article_id', 'online'], false);
        }

        $history = [
            $this->definition('list_changes', 'Bisherige Änderungen über diesen Server, neueste zuerst (höchstens 30), mit dem Inhalt davor und danach. Ohne Angaben alle, sonst nur die einer Seite (article_id) oder eines Datensatzes (table und id). Lange Texte sind gekürzt.', [
                'article_id' => ['type' => 'integer'],
                'clang_id' => ['type' => 'integer', 'description' => 'Nur zusammen mit article_id. Ohne Angabe alle Sprachen.'],
                'table' => ['type' => 'string'],
                'id' => ['type' => 'integer', 'description' => 'Datensatz-ID, nur zusammen mit table.'],
            ], [], true),
            $this->definition('undo_change', 'Nimmt eine einzelne Änderung aus list_changes zurück und lässt alles andere unberührt. Gelöschte Seiten und Datensätze kommen mit derselben ID zurück, aber nicht sichtbar. Mehrere Änderungen nacheinander zurücknehmen, die neueste zuerst. Das Zurücknehmen ist selbst eine Änderung und lässt sich ebenso zurücknehmen. Angelegtes entfernen delete_article und delete_dataset.', [
                'change_id' => ['type' => 'integer'],
                'force' => ['type' => 'boolean', 'description' => 'Auch zurücknehmen, wenn an derselben Stelle inzwischen weitergearbeitet wurde. Nur nach ausdrücklicher Zustimmung der Person.'],
            ], ['change_id'], false),
        ];

        $definitions = array_merge([
            $this->definition('get_structure', 'Seitenbaum der Website: Sprachen, Kategorien und Artikel mit ID, Name, Online-Status und Adresse.', [
                'clang_id' => $clang,
            ], [], true),
            $this->definition('list_modules', 'Alle einsetzbaren Module mit ID, Name und Anzahl der Blöcke, die sie nutzen.', [], [], true),
            $this->definition('get_module', 'Ein Modul im Detail. „fields“ sind die Felder der Eingabemaske, wie sie im Backend stehen: Bezeichnung, Gruppe, Art und bei Auswahlfeldern unter „options“ alle zulässigen Werte mit ihrer Bedeutung, also auch Einstellungen wie Abstand, Farbe oder Ausrichtung. „default“ ist die Vorauswahl im Backend. Hat ein Feld einen „path“, enthält es JSON; path ist die Stelle darin, eine Zahl steht für den laufenden Eintrag einer wiederholbaren Liste. Dazu Beispielblöcke von der Website und, für Administratoren, der Quelltext von Eingabe und Ausgabe.', [
                'module_id' => ['type' => 'integer'],
            ], ['module_id'], true),
            $this->definition('get_article', 'Eine Seite mit allen Blöcken in Reihenfolge: Modul, Feldwerte, Adresse und Vorschau-Link, dazu unter „meta“ die freigegebenen Metafelder.', [
                'article_id' => ['type' => 'integer'],
                'clang_id' => $clang,
            ], ['article_id'], true),
            $this->definition('update_slice', 'Ändert Felder eines vorhandenen Blocks. Nur die angegebenen Felder werden überschrieben, alle anderen bleiben.' . ($this->textsOnly() ? ' Es dürfen sich nur Texte ändern, die schon da sind; ein Feld mit JSON vollständig mitschicken.' : ''), [
                'slice_id' => ['type' => 'integer'],
                'values' => $values,
            ], ['slice_id', 'values'], false),
            $this->definition('add_slice', 'Legt einen neuen Block aus einem vorhandenen Modul auf einer Seite an. Bei Modulen, die ohne Eingaben auskommen, kann values fehlen.', [
                'article_id' => ['type' => 'integer'],
                'clang_id' => $clang,
                'module_id' => ['type' => 'integer'],
                'ctype_id' => ['type' => 'integer', 'description' => 'Inhaltsbereich der Seite, siehe get_article. Standard 1.'],
                'after_slice_id' => ['type' => 'integer', 'description' => 'Der neue Block kommt direkt hinter diesen Block. 0 = an den Anfang. Ohne Angabe ans Ende.'],
                'values' => $values,
            ], ['article_id', 'module_id'], false),
            $this->definition('move_slice', 'Verschiebt einen Block um eine Position nach oben oder unten.', [
                'slice_id' => ['type' => 'integer'],
                'direction' => ['type' => 'string', 'enum' => ['up', 'down']],
            ], ['slice_id', 'direction'], false),
            $this->definition('delete_slice', 'Löscht einen Block. Nur auf Offline-Seiten.', [
                'slice_id' => ['type' => 'integer'],
            ], ['slice_id'], false),
            ...$create,
            ...$meta,
            $this->definition('delete_article', 'Löscht eine Seite samt Blöcken in allen Sprachen. Geht nur bei Seiten, die über diesen Server angelegt wurden; alle anderen lassen sich hier nicht löschen.', [
                'article_id' => ['type' => 'integer'],
            ], ['article_id'], false),
        ], (new Upload($this))->definitions(), $history, $status, [] === $data->tables() ? [] : $data->definitions());

        if ($this->textsOnly()) {
            $definitions = array_values(array_filter($definitions, static fn (array $definition) => 'list_uploads' !== $definition['name']
                && ($definition['annotations']['readOnlyHint'] || in_array($definition['name'], ['update_slice', 'undo_change'], true))));
        }

        return $definitions;
    }

    /**
     * @param array<mixed> $args
     */
    public function call(string $name, array $args): mixed
    {
        if ($this->textsOnly() && !in_array($name, array_column($this->definitions(), 'name'), true)) {
            throw new ToolException('Auf dieser Website dürfen nur vorhandene Texte geändert werden, „' . $name . '“ ist nicht freigegeben.');
        }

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
            'create_preview_copy' => $this->createPreviewCopy($args),
            'set_article_meta' => $this->setArticleMeta($args),
            'delete_article' => $this->deleteArticle($args),
            'set_article_status' => $this->setArticleStatus($args),
            'list_changes' => $this->listChanges($args),
            'undo_change' => $this->undoChange($args),
            'create_upload_link' => (new Upload($this))->createLink(),
            'list_uploads' => (new Upload($this))->listUploads(),
            'delete_upload' => (new Upload($this))->delete($args),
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
            if (!Access::clang($clang->getId())) {
                continue;
            }
            $languages[] = ['id' => $clang->getId(), 'code' => $clang->getCode(), 'name' => $clang->getName(), 'online' => $clang->isOnline()];
        }

        $categories = [];
        foreach (rex_category::getRootCategories(false, $clangId) as $category) {
            array_push($categories, ...$this->categoryNodes($category));
        }

        $articles = [];
        foreach (Access::category(0) ? rex_article::getRootArticles(false, $clangId) : [] as $article) {
            $articles[] = $this->articleNode($article);
        }

        return [
            'languages' => $languages,
            'clang_id' => $clangId,
            'websites' => $this->websites(),
            'note' => 'Eine Kategorie ist zugleich eine Seite (ihr Startartikel) mit derselben ID. „websites“ nennt je Domain die Kategorie, unter der ihre Seiten liegen; die oberste Ebene der Website ist diese Kategorie (0 = ganz oben).',
            'articles' => $articles,
            'categories' => $categories,
        ];
    }

    /**
     * Die Kategorie selbst oder, wenn der Benutzer sie nicht sehen darf, die erlaubten darunter.
     *
     * @return list<array<string, mixed>>
     */
    private function categoryNodes(rex_category $category): array
    {
        $children = [];
        foreach ($category->getChildren(false) as $child) {
            array_push($children, ...$this->categoryNodes($child));
        }
        if (!Access::category($category->getId())) {
            return $children;
        }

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

        if ([] !== $children) {
            $node['categories'] = $children;
        }

        return [$node];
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
            'SELECT * FROM ' . rex::getTable('article_slice') . ' WHERE module_id = ? AND revision = 0 ORDER BY updatedate DESC LIMIT 50',
            [$module['id']],
        );

        $examples = [];
        foreach ($rows as $row) {
            $article = rex_article::get($row['article_id'], $row['clang_id']);
            if (count($examples) >= 3) {
                break;
            }
            if (!$article || !Access::article($article) || !Access::clang(intval($row['clang_id']))) {
                continue;
            }
            $examples[] = [
                'slice_id' => $row['id'],
                'article_id' => $row['article_id'],
                'clang_id' => $row['clang_id'],
                'article' => $article->getName(),
                'url' => $this->url($article),
                'values' => $this->sliceValues($row),
            ];
        }

        $fields = ModuleForm::fields($module, $examples[0]['article_id'] ?? rex_article::getSiteStartArticleId(), $examples[0]['clang_id'] ?? rex_clang::getStartId());
        $source = Access::moduleSource();

        $result = [
            'id' => $module['id'],
            'name' => $module['name'],
            'fields' => $fields ?? 'Die Eingabemaske ließ sich nicht auslesen. ' . ($source ? 'Felder und Auswahlwerte ergeben sich aus „input“.' : 'Richte dich nach den Beispielblöcken.'),
        ];
        if ($source) {
            // wie im Backend: den Quelltext sehen nur Administratoren
            $result['input'] = $module['input'];
            $result['output'] = $module['output'];
        }
        $result['examples'] = $examples;

        return $result;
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
            ...($this->metaFields()->enabled() ? ['meta' => $this->metaFields()->read($article)] : []),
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
        $module = $this->module($slice['module_id']);
        $this->requireTemplateModule($article, intval($slice['ctype_id']), intval($slice['module_id']));
        $values = $this->values($args, $slice);
        if ($this->textsOnly()) {
            $textOnly = $this->textOnly($module, $article);
            foreach ($values as $field => $value) {
                $textOnly->check($field, $slice[$field], $value);
            }
        }

        $before = $this->state($article->getId(), $article->getClangId());
        $this->writeSlice($slice, $article, $values);
        $changeId = $this->record('update_slice', $article, $before);
        $this->log('update_slice', ['slice' => $slice['id'], 'article' => $article->getId(), 'clang' => $article->getClangId(), 'fields' => array_keys($values)]);

        return ['ok' => true, 'slice_id' => $slice['id'], 'change_id' => $changeId, 'preview_url' => $this->previewUrl($article)];
    }

    /**
     * @param array<string, mixed> $slice
     * @param array<string, string|int|null> $values
     */
    private function writeSlice(array $slice, rex_article $article, array $values): void
    {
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
        $this->requireTemplateModule($article, $ctypeId, intval($module['id']));
        // manche Module zeigen nur etwas an und haben nichts einzugeben
        $data = [] === ($args['values'] ?? []) ? [] : $this->values($args);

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

        $state = $this->state($article->getId(), $article->getClangId());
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
        $changeId = $this->record('add_slice', $article, $state);
        $this->log('add_slice', ['slice' => $sliceId, 'article' => $article->getId(), 'clang' => $article->getClangId(), 'module' => $module['name']]);

        return ['ok' => true, 'slice_id' => $sliceId, 'change_id' => $changeId, 'preview_url' => $this->previewUrl($article)];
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
        $this->module($slice['module_id']);
        Access::require('moveSlice[]', 'Blöcke verschieben');
        $direction = $args['direction'] ?? null;
        if ('up' !== $direction && 'down' !== $direction) {
            throw new ToolException('direction muss „up“ oder „down“ sein.');
        }

        $before = $this->state($article->getId(), $article->getClangId());
        // nicht über rex_content_service::moveSlice(): Das sortiert nach updatedate und verschiebt
        // deshalb nur zufällig, wenn beide Blöcke in derselben Sekunde geändert wurden
        $ids = array_column(array_filter($before['slices'], static fn (array $row) => $row['ctype_id'] == $slice['ctype_id']), 'id');
        $position = array_search($slice['id'], $ids);
        $neighbour = $ids[$position + ('up' === $direction ? -1 : 1)] ?? null;
        if (null === $neighbour) {
            throw new ToolException('Der Block steht schon ganz ' . ('up' === $direction ? 'oben' : 'unten') . '.');
        }
        $slices = array_column($before['slices'], null, 'id');
        $this->writeOrder($article, [
            $slice['id'] => intval($slices[$neighbour]['priority']),
            $neighbour => intval($slices[$slice['id']]['priority']),
        ], $slices, 'move' . $direction);

        $this->touchArticle($article);
        $changeId = $this->record('move_slice', $article, $before);
        $this->log('move_slice', ['slice' => $slice['id'], 'article' => $article->getId(), 'clang' => $article->getClangId(), 'direction' => $direction]);

        return ['ok' => true, 'change_id' => $changeId, 'preview_url' => $this->previewUrl($article)];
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

        $before = $this->state($article->getId(), $article->getClangId());
        rex_content_service::deleteSlice($slice['id']);

        $this->touchArticle($article);
        $changeId = $this->record('delete_slice', $article, $before);
        $this->log('delete_slice', ['slice' => $slice['id'], 'article' => $article->getId(), 'clang' => $article->getClangId()]);

        return ['ok' => true, 'change_id' => $changeId, 'preview_url' => $this->previewUrl($article)];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function createArticle(array $args): array
    {
        if (!$this->articlesCreatable()) {
            throw new ToolException('Neue Seiten anzulegen ist auf dieser Website nicht freigegeben. Sie müssen im Backend angelegt werden.');
        }

        $this->requireUser();
        $categoryId = $this->int($args, 'category_id');
        $name = is_string($args['name'] ?? null) ? trim($args['name']) : '';
        if ('' === $name) {
            throw new ToolException('name fehlt.');
        }
        if (0 !== $categoryId && !rex_category::get($categoryId)) {
            throw new ToolException('Die Kategorie ' . $categoryId . ' gibt es nicht.');
        }
        Access::require('addArticle[]', 'Seiten anlegen');
        if (!Access::category($categoryId)) {
            throw Access::denied('in dieser Kategorie arbeiten');
        }
        $this->requireReachable($categoryId);

        $newId = null;
        rex_extension::register('ART_ADDED', static function (rex_extension_point $ep) use (&$newId) {
            $newId = $ep->getParam('id');
        });

        try {
            rex_article_service::addArticle(['name' => $name, 'category_id' => $categoryId, 'priority' => 10000, 'template_id' => $this->templateId($categoryId)]);
        } catch (rex_api_exception $e) {
            throw new ToolException($e->getMessage());
        }

        if (class_exists(rex_yrewrite::class)) {
            // yrewrite erneuert seine Pfade bei neuen Artikeln nur im Backend
            rex_yrewrite::generatePathFile([]);
        }

        $article = $this->article($newId, rex_clang::getStartId(), false);
        History::record('create_article', rex::getTable('article'), $article->getId(), 0, null, $this->state($article->getId(), 0));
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
    private function createPreviewCopy(array $args): array
    {
        if (!$this->articlesCreatable()) {
            throw new ToolException('Neue Seiten anzulegen ist auf dieser Website nicht freigegeben, das gilt auch für Kopien.');
        }

        $this->requireUser();
        $source = $this->article($this->int($args, 'article_id'), rex_clang::getStartId(), false);
        if (!$source->isOnline()) {
            throw new ToolException('Die Seite „' . $source->getName() . '“ ist offline. Eine Vorschau-Kopie gibt es nur von Online-Seiten, Offline-Seiten änderst du direkt.');
        }
        $categoryId = $source->getCategoryId();
        Access::require('copyArticle[]', 'Seiten kopieren');
        if (!Access::category($categoryId)) {
            throw Access::denied('in dieser Kategorie arbeiten');
        }
        try {
            $this->requireReachable($categoryId);
        } catch (ToolException) {
            throw new ToolException('Die Seite liegt außerhalb der Websites, eine Kopie daneben wäre nicht aufrufbar.');
        }

        $newId = rex_article_service::copyArticle($source->getId(), $categoryId);
        if (false === $newId) {
            throw new ToolException('Die Seite ließ sich nicht kopieren.');
        }

        if (class_exists(rex_yrewrite::class)) {
            // yrewrite erneuert seine Pfade bei neuen Artikeln nur im Backend
            rex_yrewrite::generatePathFile([]);
        }

        $article = $this->article($newId, rex_clang::getStartId(), false);
        $changeId = History::record('create_preview_copy', rex::getTable('article'), $article->getId(), 0, null, $this->state($article->getId(), 0));
        $this->log('create_preview_copy', ['article' => $article->getId(), 'source' => $source->getId(), 'name' => $article->getName()]);

        return [
            'ok' => true,
            'article_id' => $article->getId(),
            'source_article_id' => $source->getId(),
            'name' => $article->getName(),
            'online' => false,
            'note' => 'Die Vorschau-Kopie ist offline und enthält alle Blöcke und Metafelder des Originals in allen Sprachen. Sie lässt sich nicht online stellen. Nach der Freigabe mit delete_article löschen.',
            'change_id' => $changeId,
            'preview_url' => $this->previewUrl($article),
        ];
    }

    /**
     * Wie die Vorauswahl im Backend: das Template der Kategorie, sonst das Standard-Template.
     * Ist es dort nicht zugelassen, nimmt rex_article_service das erste erlaubte.
     */
    private function templateId(int $categoryId): int
    {
        $templateId = intval(rex_category::get($categoryId, rex_clang::getStartId())?->getTemplateId());

        return isset(rex_template::getTemplatesForCategory($categoryId)[$templateId]) ? $templateId : intval(rex_template::getDefaultId());
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function setArticleMeta(array $args): array
    {
        if (!$this->metaFields()->enabled()) {
            throw new ToolException('Auf dieser Website sind keine Metafelder freigegeben.');
        }

        $this->requireUser();
        $article = $this->writableArticle($this->int($args, 'article_id'), $this->clang($args));
        $values = $this->metaFields()->values($article, $args['values'] ?? null);

        $before = $this->state($article->getId(), $article->getClangId());
        $this->writeMeta($article, $values);
        $changeId = $this->record('set_article_meta', $article, $before);
        $this->log('set_article_meta', ['article' => $article->getId(), 'clang' => $article->getClangId(), 'fields' => array_keys($values)]);

        return ['ok' => true, 'article_id' => $article->getId(), 'clang_id' => $article->getClangId(), 'change_id' => $changeId, 'preview_url' => $this->previewUrl($article)];
    }

    /**
     * @param array<string, string|null> $values
     */
    private function writeMeta(rex_article $article, array $values): void
    {
        $sql = rex_sql::factory();
        $sql->setTable(rex::getTable('article'));
        $sql->setWhere(['id' => $article->getId(), 'clang_id' => $article->getClangId()]);
        foreach ($values as $name => $value) {
            $sql->setValue($name, $value);
        }
        $sql->addGlobalUpdateFields();
        $sql->update();
        rex_article_cache::delete($article->getId(), $article->getClangId());

        $item = rex_sql::factory();
        $item->setQuery('SELECT * FROM ' . rex::getTable('article') . ' WHERE id = ? AND clang_id = ?', [$article->getId(), $article->getClangId()]);
        rex_extension::registerPoint(new rex_extension_point('ART_META_UPDATED', '', [
            'id' => $article->getId(),
            'clang' => $article->getClangId(),
            'article' => $item,
            'activeItem' => $item,
        ]));
    }

    private function metaFields(): MetaFields
    {
        return new MetaFields($this->addon, $this);
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function deleteArticle(array $args): array
    {
        $this->requireUser();
        Access::require('deleteArticle[]', 'Seiten löschen');
        $article = $this->article($this->int($args, 'article_id'), rex_clang::getStartId(), false);
        if ($article->isStartArticle()) {
            throw new ToolException('Kategorien lassen sich hier nicht löschen.');
        }

        if (!$this->createdHere($article, ['create_article', 'create_preview_copy'])) {
            throw new ToolException('Diese Seite wurde nicht über diesen Server angelegt und lässt sich hier nicht löschen.');
        }

        $before = $this->state($article->getId(), 0);
        try {
            rex_article_service::deleteArticle($article->getId());
        } catch (rex_api_exception $e) {
            throw new ToolException($e->getMessage());
        }

        if (class_exists(rex_yrewrite::class)) {
            // yrewrite erneuert seine Pfade beim Löschen nur im Backend
            rex_yrewrite::generatePathFile([]);
        }

        $changeId = History::record('delete_article', rex::getTable('article'), $article->getId(), 0, $before, null);
        $this->log('delete_article', ['article' => $article->getId(), 'name' => $article->getName()]);

        return ['ok' => true, 'article_id' => $article->getId(), 'deleted' => true, 'change_id' => $changeId];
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
        $this->requireStatusPerm($article);
        $status = $args['online'] ? 1 : 0;
        if (1 === $status && $this->createdHere($article, ['create_preview_copy'])) {
            throw new ToolException('Diese Seite ist eine Vorschau-Kopie und geht nicht online. Mach die freigegebenen Änderungen an der Originalseite.');
        }

        $before = $this->state($article->getId(), $article->getClangId());
        $this->writeStatus($article, $status);
        $changeId = $this->record('set_article_status', $article, $before);
        $this->log('set_article_status', ['article' => $article->getId(), 'clang' => $article->getClangId(), 'from' => $article->isOnline() ? 1 : 0, 'to' => $status]);

        return ['ok' => true, 'article_id' => $article->getId(), 'clang_id' => $article->getClangId(), 'online' => 1 === $status, 'change_id' => $changeId, 'url' => $this->url($article)];
    }

    /**
     * Ob die Seite über diesen Server angelegt wurde. REDAXO vergibt die ID einer gelöschten Seite neu,
     * deshalb zählt nur ein Eintrag im Verlauf, dessen Anlagedatum zu dieser Seite passt.
     *
     * @param list<string> $tools
     */
    private function createdHere(rex_article $article, array $tools): bool
    {
        $created = $this->state($article->getId(), 0)['articles'][0]['createdate'] ?? null;
        foreach (History::creations($tools, rex::getTable('article'), $article->getId()) as $entry) {
            if (null !== $created && $created === ($entry['state_after']['articles'][0]['createdate'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Einstellung „Neue Seiten anlegen“, voreingestellt aus.
     */
    public function articlesCreatable(): bool
    {
        return !$this->textsOnly() && 1 == $this->addon->getConfig('create_articles');
    }

    /**
     * Umfang „nur Texte“: Die KI ändert vorhandene Texte in Blöcken, sonst nichts.
     */
    public function textsOnly(): bool
    {
        return 'texts' === $this->addon->getConfig('edit_scope');
    }

    /**
     * @param array<string, mixed> $module
     */
    private function textOnly(array $module, rex_article $article): TextOnly
    {
        $fields = ModuleForm::fields($module, $article->getId(), $article->getClangId());
        if (null === $fields) {
            throw new ToolException('Die Eingabemaske dieses Moduls ließ sich nicht auslesen. Texte darin lassen sich nur im Backend ändern.');
        }

        return new TextOnly($fields);
    }

    /**
     * Mit yrewrite ist nur aufrufbar, was unter dem Einstiegspunkt einer Domain liegt.
     */
    private function requireReachable(int $categoryId): void
    {
        $websites = $this->websites();
        $mountIds = array_column($websites, 'category_id');
        if ([] === $websites || in_array(0, $mountIds, true)) {
            return;
        }

        $category = 0 === $categoryId ? null : rex_category::get($categoryId);
        while ($category) {
            if (in_array($category->getId(), $mountIds, true)) {
                return;
            }
            $category = $category->getParent();
        }

        throw new ToolException('Dort angelegte Seiten wären nicht aufrufbar. Lege die Seite in oder unter einer dieser Kategorien an: ' . implode(', ', array_map(static fn (array $website) => $website['category_id'] . ' (' . $website['domain'] . ')', $websites)) . '.');
    }

    /**
     * @return list<array{domain: string, category_id: int}>
     */
    private function websites(): array
    {
        $websites = [];
        if (class_exists(rex_yrewrite::class)) {
            foreach (rex_yrewrite::getDomains() as $name => $domain) {
                if ('default' !== $name) {
                    $websites[] = ['domain' => $domain->getHost(), 'category_id' => intval($domain->getMountId())];
                }
            }
        }

        return $websites;
    }

    private function requireStatusPerm(rex_article $article): void
    {
        Access::require($article->isStartArticle() ? 'publishCategory[]' : 'publishArticle[]', 'Seiten online oder offline stellen');
    }

    private function writeStatus(rex_article $article, int $status): void
    {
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
    }

    // ----- Verlauf

    /**
     * Stand einer Seite, wie ihn der Verlauf speichert.
     *
     * @param int $clangId 0 = alle Sprachen
     * @return array<string, mixed>
     */
    private function state(int $articleId, int $clangId): array
    {
        $articleWhere = 'id = ?';
        $sliceWhere = 'article_id = ?';
        $params = [$articleId];
        if (0 !== $clangId) {
            $articleWhere .= ' AND clang_id = ?';
            $sliceWhere .= ' AND clang_id = ? AND revision = 0';
            $params[] = $clangId;
        }

        return [
            'articles' => rex_sql::factory()->getArray('SELECT * FROM ' . rex::getTable('article') . ' WHERE ' . $articleWhere . ' ORDER BY clang_id', $params),
            'slices' => rex_sql::factory()->getArray('SELECT * FROM ' . rex::getTable('article_slice') . ' WHERE ' . $sliceWhere . ' ORDER BY clang_id, ctype_id, priority', $params),
        ];
    }

    /**
     * @param array<string, mixed> $before
     */
    private function record(string $tool, rex_article $article, array $before): int
    {
        return History::record($tool, rex::getTable('article'), $article->getId(), $article->getClangId(), $before, $this->state($article->getId(), $article->getClangId()));
    }

    /**
     * @param array<mixed> $args
     * @return list<array<string, mixed>>
     */
    private function listChanges(array $args): array
    {
        $articleTable = rex::getTable('article');
        $data = new DataTools($this->addon, $this);

        if (isset($args['article_id'])) {
            $entries = History::find($articleTable, $this->int($args, 'article_id'), isset($args['clang_id']) ? $this->clang($args) : null, 30);
        } elseif (isset($args['table'])) {
            $table = is_string($args['table']) ? $args['table'] : '';
            if (!isset($data->tables()[$table])) {
                throw new ToolException('Die Tabelle gibt es nicht oder sie ist hier nicht freigegeben.');
            }
            $entries = History::find($table, isset($args['id']) ? $this->int($args, 'id') : null, null, 30);
        } else {
            $entries = History::find(null, null, null, 100);
        }

        $list = [];
        foreach ($entries as $entry) {
            $item = ['change_id' => $entry['id'], 'date' => $entry['createdate'], 'by' => '' !== $entry['token_name'] ? $entry['token_name'] : $entry['user'], 'tool' => $entry['tool']];
            if ($articleTable === $entry['object_table']) {
                $state = $entry['state_after'] ?? $entry['state_before'];
                $row = $state['articles'][0] ?? null;
                if (!$row || !Access::category(intval(1 == $row['startarticle'] ? $row['id'] : $row['parent_id'])) || (0 != $entry['clang_id'] && !Access::clang(intval($entry['clang_id'])))) {
                    continue;
                }
                $item['article_id'] = $entry['object_id'];
                $item['article'] = $state['articles'][0]['name'] ?? null;
                if (0 != $entry['clang_id']) {
                    $item['clang_id'] = $entry['clang_id'];
                }
                $item += $this->describe($entry);
            } elseif (rex::getTable('media') === $entry['object_table']) {
                $media = $entry['state_after'] ?? $entry['state_before'];
                if (!Access::mediaCategory(intval($media['category_id']))) {
                    continue;
                }
                $item['filename'] = $media['filename'];
                $item['change'] = null === $entry['state_after'] ? 'Datei gelöscht' : 'Datei hochgeladen';
            } elseif (isset($data->tables()[$entry['object_table']])) {
                $item['table'] = $entry['object_table'];
                $item['id'] = $entry['object_id'];
                $item += $data->describe($entry);
            } else {
                continue;
            }
            $list[] = $item;
            if (30 === count($list)) {
                break;
            }
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $entry Eintrag aus dem Verlauf
     * @return array<string, mixed>
     */
    private function describe(array $entry): array
    {
        $before = $entry['state_before'];
        $after = $entry['state_after'];
        if (null === $before) {
            return ['change' => match ($entry['tool']) {
                'undo_change' => 'gelöschte Seite zurückgeholt',
                'create_preview_copy' => 'Vorschau-Kopie angelegt',
                default => 'Seite angelegt',
            }];
        }
        if (null === $after) {
            return ['change' => 'Seite gelöscht'];
        }

        $result = [];
        if (!History::same($before['articles'][0]['status'], $after['articles'][0]['status'])) {
            $result['online'] = ['before' => 1 == $before['articles'][0]['status'], 'after' => 1 == $after['articles'][0]['status']];
        }
        foreach (MetaFields::changed($before['articles'][0], $after['articles'][0]) as $name) {
            if ($this->metaFields()->isReleased($name)) {
                $result['meta'][$name] = ['before' => self::shorten($before['articles'][0][$name]), 'after' => self::shorten($after['articles'][0][$name])];
            }
        }

        $old = array_column($before['slices'], null, 'id');
        $new = array_column($after['slices'], null, 'id');
        $moved = [];
        foreach ($old + $new as $id => $row) {
            if ($this->isBlocked($row['module_id'])) {
                continue;
            }
            if (!isset($old[$id])) {
                $result['added_slices'][] = ['slice_id' => $id, 'values' => array_map(self::shorten(...), $this->sliceValues($row))];
            } elseif (!isset($new[$id])) {
                $result['deleted_slices'][] = ['slice_id' => $id, 'values' => array_map(self::shorten(...), $this->sliceValues($row))];
            } else {
                $fields = [];
                foreach ($this->changedFields($old[$id], $new[$id]) as $field) {
                    $fields[$field] = ['before' => self::shorten($old[$id][$field]), 'after' => self::shorten($new[$id][$field])];
                }
                if ([] !== $fields) {
                    $result['changed_slices'][] = ['slice_id' => $id, 'fields' => $fields];
                }
                if ($old[$id]['priority'] != $new[$id]['priority']) {
                    $moved[] = $id;
                }
            }
        }
        if ([] !== $moved && !isset($result['added_slices']) && !isset($result['deleted_slices'])) {
            $result['moved_slices'] = $moved;
        }

        return $result;
    }

    public static function shorten(mixed $value): string
    {
        $value = strval($value ?? '');

        return mb_strlen($value) > 200 ? mb_substr($value, 0, 200) . ' …' : $value;
    }

    /**
     * Inhaltsfelder, in denen sich zwei Stände eines Blocks unterscheiden.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return list<string>
     */
    private function changedFields(array $a, array $b): array
    {
        $fields = [];
        foreach (self::FIELDS as $prefix => $count) {
            for ($i = 1; $i <= $count; ++$i) {
                if (!History::same($a[$prefix . $i] ?? null, $b[$prefix . $i] ?? null)) {
                    $fields[] = $prefix . $i;
                }
            }
        }

        return $fields;
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private function undoChange(array $args): array
    {
        $this->requireUser();
        $entry = History::get($this->int($args, 'change_id'));
        if (null === $entry) {
            throw new ToolException('Diese Änderung gibt es nicht.');
        }
        if (null === $entry['state_before']) {
            throw new ToolException('Hier wurde etwas angelegt. Zum Entfernen delete_article, delete_dataset oder delete_upload verwenden.');
        }
        if (rex::getTable('media') === $entry['object_table']) {
            throw new ToolException('Gelöschte Dateien lassen sich nicht zurückholen, sie müssen neu hochgeladen werden.');
        }
        if ($this->textsOnly() && (rex::getTable('article') !== $entry['object_table'] || null === $entry['state_after'])) {
            throw new ToolException('Auf dieser Website lassen sich nur Textänderungen zurücknehmen.');
        }
        $force = true === ($args['force'] ?? false);

        if (rex::getTable('article') !== $entry['object_table']) {
            $result = (new DataTools($this->addon, $this))->undo($entry, $force);
        } elseif (null === $entry['state_after']) {
            $result = $this->undoDeleteArticle($entry);
        } else {
            $result = $this->undoArticleChange($entry, $force);
        }

        $this->log('undo_change', ['change' => $entry['id'], 'tool' => $entry['tool'], 'table' => $entry['object_table'], 'id' => $entry['object_id']]);

        return $result;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function undoArticleChange(array $entry, bool $force): array
    {
        $article = $this->article($entry['object_id'], $entry['clang_id']);
        $state = $this->state($article->getId(), $article->getClangId());
        $before = array_column($entry['state_before']['slices'], null, 'id');
        $after = array_column($entry['state_after']['slices'], null, 'id');
        $current = array_column($state['slices'], null, 'id');
        $conflicts = [];

        $status = null;
        $oldStatus = $entry['state_before']['articles'][0]['status'];
        $newStatus = $entry['state_after']['articles'][0]['status'];
        if (!History::same($oldStatus, $newStatus)) {
            if (!(new DataTools($this->addon, $this))->statusSwitchable()) {
                throw new ToolException('Online und offline schalten ist hier nicht freigegeben.');
            }
            $this->requireStatusPerm($article);
            if (!History::same($state['articles'][0]['status'], $newStatus)) {
                $conflicts[] = 'Online-Status';
            }
            $status = intval($oldStatus);
        }

        $meta = [];
        $names = MetaFields::changed($entry['state_before']['articles'][0], $entry['state_after']['articles'][0]);
        if ([] !== $names) {
            $this->metaFields()->requireReleased($article, $names);
            foreach ($names as $name) {
                if (!History::same($state['articles'][0][$name], $entry['state_after']['articles'][0][$name])) {
                    $conflicts[] = 'Metafeld ' . $name;
                }
                if (!History::same($state['articles'][0][$name], $entry['state_before']['articles'][0][$name])) {
                    $meta[$name] = $entry['state_before']['articles'][0][$name];
                }
            }
        }

        $remove = [];
        $insert = [];
        $update = [];
        foreach ($before + $after as $id => $row) {
            if (!isset($before[$id])) {
                if (isset($current[$id])) {
                    $remove[] = $id;
                    if ([] !== $this->changedFields($after[$id], $current[$id])) {
                        $conflicts[] = 'Block ' . $id;
                    }
                }
            } elseif (!isset($after[$id])) {
                if (!isset($current[$id])) {
                    $insert[] = $row;
                }
            } else {
                $fields = $this->changedFields($before[$id], $after[$id]);
                if ([] !== $fields && !isset($current[$id])) {
                    throw new ToolException('Den geänderten Block ' . $id . ' gibt es nicht mehr. Wurde er über diesen Server gelöscht, zuerst das Löschen zurücknehmen.');
                }
                foreach ($fields as $field) {
                    if (!History::same($current[$id][$field], $after[$id][$field])) {
                        $conflicts[] = 'Block ' . $id . ' ' . $field;
                    }
                    $update[$id][$field] = $before[$id][$field];
                }
            }
        }

        // Reihenfolge nur, wenn verschoben wurde; beim Anlegen und Löschen verschieben sich die Positionen von selbst
        $order = [];
        if ([] === array_diff_key($before, $after) && [] === array_diff_key($after, $before)) {
            $positions = static fn (array $slices) => array_map(static fn (array $slice) => intval($slice['priority']), $slices);
            if ($positions($before) != $positions($after)) {
                $order = array_intersect_key($positions($before), $current);
                if ($positions($current) != $positions($after)) {
                    $conflicts[] = 'Reihenfolge der Blöcke';
                }
            }
        }

        if (null === $status && [] === $meta && [] === $remove && [] === $insert && [] === $update && [] === $order) {
            throw new ToolException('Diese Änderung ist bereits zurückgenommen.');
        }
        if ([] !== $order) {
            Access::require('moveSlice[]', 'Blöcke verschieben');
        }
        if ([] !== $meta || [] !== $remove || [] !== $insert || [] !== $update || [] !== $order) {
            $this->writableArticle($article->getId(), $article->getClangId());
        }
        foreach ([...$insert, ...array_intersect_key($current, $update + array_flip($remove))] as $row) {
            $this->module($row['module_id']);
        }
        foreach ([...$insert, ...array_intersect_key($current, $update)] as $row) {
            $this->requireTemplateModule($article, intval($row['ctype_id']), intval($row['module_id']));
        }
        if ($this->textsOnly()) {
            if (null !== $status || [] !== $meta || [] !== $remove || [] !== $insert || [] !== $order) {
                throw new ToolException('Auf dieser Website lassen sich nur Textänderungen zurücknehmen.');
            }
            foreach ($update as $id => $values) {
                $textOnly = $this->textOnly($this->module($current[$id]['module_id']), $article);
                foreach ($values as $field => $value) {
                    $textOnly->check($field, $value, $current[$id][$field]);
                }
            }
        }
        History::requireNoConflict($conflicts, $force);

        foreach ($remove as $id) {
            rex_content_service::deleteSlice($id);
        }
        foreach ($insert as $row) {
            rex_extension::registerPoint(new rex_extension_point('SLICE_ADD', '', [
                'article_id' => $article->getId(),
                'clang_id' => $article->getClangId(),
                'slice_revision' => 0,
            ]));
            $data = ['id' => $row['id'], 'priority' => $row['priority'], 'status' => $row['status']];
            foreach (self::FIELDS as $prefix => $count) {
                for ($i = 1; $i <= $count; ++$i) {
                    $data[$prefix . $i] = $row[$prefix . $i];
                }
            }
            rex_content_service::addSlice($article->getId(), $article->getClangId(), $row['ctype_id'], $row['module_id'], $data);
        }
        foreach ($update as $id => $values) {
            $this->writeSlice($current[$id], $article, $values);
        }
        if ([] !== $order) {
            $this->writeOrder($article, $order, $current);
        }
        if ([] !== $meta) {
            $this->writeMeta($article, $meta);
        }
        if (null !== $status) {
            $this->writeStatus($article, $status);
        }

        $this->touchArticle($article);

        return [
            'ok' => true,
            'article_id' => $article->getId(),
            'clang_id' => $article->getClangId(),
            'change_id' => $this->record('undo_change', $article, $state),
            'preview_url' => $this->previewUrl($article),
        ];
    }

    /**
     * @param array<int, int> $order Position je Block-ID
     * @param array<int, array<string, mixed>> $slices
     */
    private function writeOrder(rex_article $article, array $order, array $slices, string $direction = ''): void
    {
        $id = array_key_first($order);
        rex_extension::registerPoint(new rex_extension_point('SLICE_MOVE', '', [
            'direction' => $direction,
            'slice_id' => $id,
            'article_id' => $article->getId(),
            'clang_id' => $article->getClangId(),
            'slice_revision' => 0,
        ]));

        foreach ($order as $id => $priority) {
            $sql = rex_sql::factory();
            $sql->setTable(rex::getTable('article_slice'));
            $sql->setWhere(['id' => $id]);
            $sql->setValue('priority', $priority);
            $sql->update();
        }
        foreach (array_unique(array_column($slices, 'ctype_id')) as $ctypeId) {
            rex_sql_util::organizePriorities(
                rex::getTable('article_slice'),
                'priority',
                'article_id=' . $article->getId() . ' AND clang_id=' . $article->getClangId() . ' AND ctype_id=' . intval($ctypeId) . ' AND revision=0',
                'priority, id',
            );
        }

        rex_extension::registerPoint(new rex_extension_point_art_content_updated($article, 'slice_moved', ''));
    }

    /**
     * Holt eine gelöschte Seite mit ihren ursprünglichen IDs zurück, immer offline.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function undoDeleteArticle(array $entry): array
    {
        $articleId = $entry['object_id'];
        if ([] !== $this->state($articleId, 0)['articles']) {
            throw new ToolException('Die Seite ' . $articleId . ' gibt es schon (wieder).');
        }

        $path = '|';
        $parentId = $entry['state_before']['articles'][0]['parent_id'];
        if (0 != $parentId) {
            $parent = rex_category::get($parentId);
            if (!$parent) {
                throw new ToolException('Die Kategorie, in der die Seite lag, gibt es nicht mehr.');
            }
            $path = $parent->getPath() . $parent->getId() . '|';
        }
        Access::require('addArticle[]', 'Seiten anlegen');
        if (!Access::category(intval($parentId))) {
            throw Access::denied('in dieser Kategorie arbeiten');
        }

        foreach ($entry['state_before']['articles'] as $row) {
            if (!rex_clang::exists($row['clang_id'])) {
                continue;
            }
            unset($row['pid']);
            $row['path'] = $path;
            $row['status'] = 0;
            $this->insertRow(rex::getTable('article'), $row);
            rex_article_service::newArtPrio($parentId, $row['clang_id'], 0, $row['priority'], $articleId);
        }
        foreach ($entry['state_before']['slices'] as $row) {
            if (rex_clang::exists($row['clang_id'])) {
                $this->insertRow(rex::getTable('article_slice'), $row);
            }
        }
        rex_article_cache::delete($articleId);
        rex_article_cache::deleteLists($parentId);

        foreach ($entry['state_before']['articles'] as $row) {
            if (rex_clang::exists($row['clang_id'])) {
                rex_extension::registerPoint(new rex_extension_point('ART_ADDED', '', [
                    'id' => $articleId,
                    'clang' => $row['clang_id'],
                    'status' => 0,
                    'name' => $row['name'],
                    'parent_id' => $parentId,
                    'priority' => $row['priority'],
                    'path' => $path,
                    'template_id' => $row['template_id'],
                    'data' => ['name' => $row['name'], 'category_id' => $parentId, 'priority' => $row['priority'], 'template_id' => $row['template_id']],
                ]));
            }
        }
        if (class_exists(rex_yrewrite::class)) {
            rex_yrewrite::generatePathFile([]);
        }

        $article = $this->article($articleId, rex_clang::getStartId(), false);

        return [
            'ok' => true,
            'article_id' => $articleId,
            'online' => false,
            'note' => 'Die Seite ist mit allen Blöcken wieder da, aber offline.',
            'change_id' => History::record('undo_change', rex::getTable('article'), $articleId, 0, null, $this->state($articleId, 0)),
            'preview_url' => $this->previewUrl($article),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertRow(string $table, array $row): void
    {
        $columns = array_column(rex_sql::showColumns($table), 'name');
        $sql = rex_sql::factory();
        $sql->setTable($table);
        foreach ($row as $column => $value) {
            if (in_array($column, $columns, true)) {
                $sql->setValue($column, $value);
            }
        }
        $sql->insert();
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
            foreach ([rex_clang::getStartId(), ...rex_clang::getAllIds()] as $clangId) {
                if (Access::clang($clangId)) {
                    return $clangId;
                }
            }
            throw Access::denied('in einer der Sprachen arbeiten');
        }

        $clangId = $this->int($args, 'clang_id');
        if (!rex_clang::exists($clangId)) {
            throw new ToolException('Die Sprache ' . $clangId . ' gibt es nicht.');
        }
        if (!Access::clang($clangId)) {
            throw Access::denied('in dieser Sprache arbeiten');
        }

        return $clangId;
    }

    /**
     * @param bool $checkClang false, wenn es um die Seite in allen Sprachen geht
     */
    private function article(int $articleId, int $clangId, bool $checkClang = true): rex_article
    {
        $article = rex_article::get($articleId, $clangId);
        if (!$article) {
            throw new ToolException('Die Seite ' . $articleId . ' gibt es in der Sprache ' . $clangId . ' nicht.');
        }
        if (!Access::article($article) || ($checkClang && !Access::clang($clangId))) {
            throw Access::denied('mit dieser Seite arbeiten');
        }

        return $article;
    }

    /**
     * Einstellung „Online-Inhalte ändern“, gilt für Seiten und Datensätze.
     */
    public function onlineEditable(): bool
    {
        return 1 == $this->addon->getConfig('online_edit');
    }

    private function writableArticle(int $articleId, int $clangId): rex_article
    {
        $article = $this->article($articleId, $clangId);
        Access::requireLiveVersion();
        if ($article->isOnline() && !$this->onlineEditable()) {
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
        if (!Access::module($moduleId)) {
            return true;
        }

        $blocked = $this->addon->getConfig('blocked_modules', []);
        if (is_string($blocked)) {
            $blocked = array_filter(explode('|', $blocked), static fn (string $id) => '' !== $id);
        }

        return is_array($blocked) && in_array($moduleId, array_map('intval', $blocked), true);
    }

    /**
     * Wie im Backend: Den Inhaltsbereich gibt es im Template der Seite, und das Modul ist dort zugelassen.
     */
    private function requireTemplateModule(rex_article $article, int $ctypeId, int $moduleId): void
    {
        $attributes = rex_sql::factory()->getArray('SELECT attributes FROM ' . rex::getTable('template') . ' WHERE id = ?', [$article->getTemplateId()])[0]['attributes'] ?? null;
        $attributes = is_string($attributes) ? json_decode($attributes, true) : null;
        $attributes = is_array($attributes) ? $attributes : [];

        // Inhaltsbereich 1 gibt es wie im Backend immer
        if (1 !== $ctypeId && !array_key_exists($ctypeId, (array) ($attributes['ctype'] ?? []))) {
            throw new ToolException('Den Inhaltsbereich ' . $ctypeId . ' gibt es im Template dieser Seite nicht. Welche es gibt, steht in get_article unter „ctypes“.');
        }
        if (!rex_template::hasModule($attributes, $ctypeId, $moduleId)) {
            throw new ToolException('Das Modul ' . $moduleId . ' ist im Template dieser Seite für diesen Inhaltsbereich nicht zugelassen.');
        }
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
     * @param array<string, mixed> $old bisheriger Block beim Ändern
     * @return array<string, string|int|null>
     */
    private function values(array $args, array $old = []): array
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
            Script::check($field, $value, $old[$field] ?? null);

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
    public function listItems(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item) => '' !== $item));
    }

    public function mediaValue(string $field, string $file): string
    {
        if ('' !== $file && !rex_media::get($file)) {
            throw new ToolException($field . ': Die Datei „' . $file . '“ gibt es im Medienpool nicht.');
        }

        return $file;
    }

    public function linkValue(string $field, string $id): ?int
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
        $user = Token::current()->user;
        if (!$user) {
            throw new ToolException('Mit diesem Zugang ist nur Lesen möglich (kein Benutzer für Änderungen eingestellt).');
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

        return rtrim(rex::getServer(), '/') . '/' . ltrim(rex_getUrl($article->getId(), $article->getClangId(), [], '&'), './');
    }

    private function previewUrl(rex_article $article): string
    {
        return (new Preview($this))->url($article);
    }

    /**
     * Adresse der Seite mit dem eingestellten Vorschau-Parameter.
     */
    public function pageUrl(rex_article $article): string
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
    public function log(string $tool, array $detail, ?Token $token = null): void
    {
        rex_log_file::factory(self::logPath(), 2_000_000)->add([
            $tool,
            json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ($token ?? Token::current())->label(),
        ]);
    }
}
