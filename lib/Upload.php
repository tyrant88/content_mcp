<?php

namespace ContentMcp;

use rex;
use rex_api_exception;
use rex_formatter;
use rex_media;
use rex_media_category;
use rex_media_category_service;
use rex_media_service;
use rex_path;
use rex_response;
use rex_sql;

/**
 * Dateien in den Medienpool hochladen, über eine zeitlich begrenzte Adresse ohne Anmeldung.
 * Werkzeuge bekommen nur Text; die Datei selbst schickt der Chat oder die Person an diese Adresse.
 */
final class Upload
{
    public const PATH = 'upload/';

    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'pdf'];
    private const CATEGORY = 'KI-Uploads';
    private const MAX_BYTES = 20 * 1024 * 1024;
    private const VALID_MINUTES = 30;

    public function __construct(
        private readonly Tools $tools,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        return [
            $this->tools->definition('create_upload_link', 'Liefert eine Adresse, über die sich ' . self::VALID_MINUTES . ' Minuten lang Bilder und PDF-Dateien in den Medienpool hochladen lassen. Hast du eine Umgebung, in der du Befehle ausführen kannst, und liegt die Datei dort vor, lade sie selbst hoch (siehe „command“ in der Antwort). Geht das nicht, gib der Person den Link: Sie öffnet ihn im Browser, wählt die Dateien aus und sagt dir Bescheid; die Dateinamen liest du dann mit list_uploads.', [], [], false),
            $this->tools->definition('list_uploads', 'Über diesen Server hochgeladene Dateien, neueste zuerst (höchstens 30). Mit „filename“ setzt du sie in media-Felder ein.', [], [], true),
            $this->tools->definition('delete_upload', 'Löscht eine über diesen Server hochgeladene Datei endgültig aus dem Medienpool. Geht nur, wenn sie nirgends verwendet wird; lässt sich nicht zurücknehmen.', [
                'filename' => ['type' => 'string'],
            ], ['filename'], false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function createLink(): array
    {
        $this->tools->requireUser();
        $this->requireCategory();

        $token = Token::current();
        $expires = time() + self::VALID_MINUTES * 60;
        // die Person mitgeben, denn der Aufruf der Adresse kommt direkt aus ihrem Browser
        $actor = '' === $token->actor() ? '' : '-' . bin2hex($token->actor());
        $url = Route::url(self::PATH . $token->id . '-' . $expires . '-' . $token->sign('upload|' . $expires . $actor) . $actor);

        return [
            'url' => $url,
            'valid_until' => date('Y-m-d H:i', $expires),
            'extensions' => self::EXTENSIONS,
            'max_size_per_file' => rex_formatter::bytes($this->maxBytes()),
            'command' => 'curl -sS -F "files[]=@/pfad/zur/datei.jpg" "' . $url . '"',
            'note' => 'Nur die Originaldatei hochladen, nichts nachbauen oder neu erzeugen. Einen aussagekräftigen Dateinamen verwenden. Mehrere Dateien: -F mehrfach angeben. Die Antwort nennt die Dateinamen im Medienpool.',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listUploads(): array
    {
        $list = [];
        foreach (History::find(rex::getTable('media'), null, null, 100) as $entry) {
            $media = 'upload_media' === $entry['tool'] ? $this->uploaded($entry['state_after']['filename']) : null;
            if ($media && Access::mediaCategory($media->getCategoryId()) && count($list) < 30) {
                $list[] = ['date' => $entry['createdate']] + $this->describe($media);
            }
        }

        return $list;
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function delete(array $args): array
    {
        $this->tools->requireUser();
        $filename = is_string($args['filename'] ?? null) ? $args['filename'] : '';
        $media = $this->uploaded($filename);
        if (!$media) {
            throw new ToolException('Die Datei „' . $filename . '“ gibt es nicht oder sie wurde nicht über diesen Server hochgeladen.');
        }

        if (!Access::mediaCategory($media->getCategoryId())) {
            throw Access::denied('Dateien in dieser Medienkategorie löschen');
        }

        $before = $this->state($media->getId());
        try {
            rex_media_service::deleteMedia($filename);
        } catch (rex_api_exception $e) {
            throw new ToolException(self::plain($e->getMessage()));
        }

        History::record('delete_upload', rex::getTable('media'), $media->getId(), 0, $before, null);
        $this->tools->log('delete_upload', ['file' => $filename]);

        return ['ok' => true, 'filename' => $filename, 'deleted' => true];
    }

    /**
     * Beantwortet einen Aufruf der Upload-Adresse.
     */
    public function handle(string $key): never
    {
        $browser = str_contains(rex_server('HTTP_ACCEPT', 'string', ''), 'text/html');

        $token = 1 === preg_match('/^(\d{1,10})-(\d{1,12})-([0-9a-f]{64})(-(?:[0-9a-f]{2})+)?$/', $key, $match) ? Token::get(intval($match[1])) : null;
        $actor = $match[4] ?? '';
        if (!$token || !hash_equals($token->sign('upload|' . $match[2] . $actor), $match[3])) {
            $this->respond($browser, rex_response::HTTP_FORBIDDEN, [], ['Dieser Upload-Link ist ungültig.'], false);
        }
        if (intval($match[2]) < time()) {
            $this->respond($browser, rex_response::HTTP_FORBIDDEN, [], ['Dieser Upload-Link ist abgelaufen. Bitte im Chat einen neuen geben lassen.'], false);
        }
        if ($this->tools->textsOnly()) {
            $this->respond($browser, rex_response::HTTP_FORBIDDEN, [], ['Dateien hochzuladen ist auf dieser Website nicht freigegeben.'], false);
        }
        if ('POST' !== rex_server('REQUEST_METHOD', 'string', '')) {
            $this->respond($browser, rex_response::HTTP_OK, [], [], true);
        }

        $token->activate(strval(hex2bin(substr($actor, 1))));
        $uploaded = [];
        $errors = [];
        try {
            $this->tools->requireUser();
            $this->requireCategory();
            $files = $this->files();
            if ([] === $files) {
                $errors[] = 'Keine Datei angekommen. Zulässig sind höchstens ' . rex_formatter::bytes($this->maxBytes()) . ' pro Datei.';
            }
            foreach ($files as $file) {
                try {
                    $uploaded[] = $this->add($file);
                } catch (ToolException $e) {
                    $errors[] = $file['name'] . ': ' . $e->getMessage();
                }
            }
        } catch (ToolException $e) {
            $errors[] = $e->getMessage();
        }

        $this->respond($browser, [] === $uploaded ? rex_response::HTTP_BAD_REQUEST : rex_response::HTTP_OK, $uploaded, $errors, true);
    }

    /**
     * @return list<array{name: string, tmp_name: string, error: int, size: int}>
     */
    private function files(): array
    {
        $input = $_FILES['files'] ?? $_FILES['file'] ?? null;
        if (!is_array($input)) {
            return [];
        }

        $files = [];
        foreach ((array) $input['name'] as $i => $name) {
            $error = ((array) $input['error'])[$i];
            if (is_string($name) && UPLOAD_ERR_NO_FILE !== $error) {
                $files[] = ['name' => $name, 'tmp_name' => ((array) $input['tmp_name'])[$i], 'error' => $error, 'size' => ((array) $input['size'])[$i]];
            }
        }

        return $files;
    }

    /**
     * @param array{name: string, tmp_name: string, error: int, size: int} $file
     * @return array<string, mixed>
     */
    private function add(array $file): array
    {
        if (UPLOAD_ERR_INI_SIZE === $file['error'] || $file['size'] > $this->maxBytes()) {
            throw new ToolException('Die Datei ist zu groß, zulässig sind ' . rex_formatter::bytes($this->maxBytes()) . '.');
        }
        if (UPLOAD_ERR_OK !== $file['error'] || !is_uploaded_file($file['tmp_name'])) {
            throw new ToolException('Die Datei ist nicht vollständig angekommen.');
        }
        if (!in_array(strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
            throw new ToolException('Dieser Dateityp ist nicht zulässig, nur ' . implode(', ', self::EXTENSIONS) . '.');
        }

        try {
            $result = rex_media_service::addMedia([
                'category_id' => $this->findCategory() ?? 0,
                'title' => '',
                'file' => ['name' => $file['name'], 'tmp_name' => $file['tmp_name'], 'error' => $file['error']],
            ], true, self::EXTENSIONS);
        } catch (rex_api_exception $e) {
            throw new ToolException(self::plain($e->getMessage()));
        }

        $media = rex_media::get($result['filename']);
        if (!$media) {
            throw new ToolException('Die Datei ließ sich nicht in den Medienpool übernehmen.');
        }
        History::record('upload_media', rex::getTable('media'), $media->getId(), 0, null, $this->state($media->getId()));
        $this->tools->log('upload_media', ['file' => $media->getFileName(), 'original' => $file['name']]);

        return $this->describe($media);
    }

    private function findCategory(): ?int
    {
        foreach (rex_media_category::getRootCategories() as $category) {
            if (self::CATEGORY === $category->getName()) {
                return intval($category->getId());
            }
        }

        return null;
    }

    /**
     * Legt die Medienkategorie bei Bedarf an; das darf wie im Backend nur, wer alle Medienkategorien hat.
     */
    private function requireCategory(): void
    {
        $id = $this->findCategory();
        if (!Access::mediaCategory($id ?? 0)) {
            throw Access::denied('in die Medienkategorie „' . self::CATEGORY . '“ hochladen' . (null === $id ? ' (sie fehlt noch und muss im Medienpool angelegt werden)' : ''));
        }
        if (null === $id) {
            rex_media_category_service::addCategory(self::CATEGORY, null);
        }
    }

    private function uploaded(string $filename): ?rex_media
    {
        $media = '' === $filename ? null : rex_media::get($filename);

        return $media && History::has('upload_media', rex::getTable('media'), $media->getId()) ? $media : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(rex_media $media): array
    {
        $data = [
            'filename' => $media->getFileName(),
            'original_name' => $media->getOriginalFileName(),
            'size' => rex_formatter::bytes($media->getSize()),
        ];
        if ($media->getWidth() > 0) {
            $data['width'] = intval($media->getWidth());
            $data['height'] = intval($media->getHeight());
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function state(int $mediaId): array
    {
        return rex_sql::factory()->getArray('SELECT * FROM ' . rex::getTable('media') . ' WHERE id = ?', [$mediaId])[0];
    }

    private function maxBytes(): int
    {
        $limits = [self::MAX_BYTES];
        foreach (['upload_max_filesize', 'post_max_size'] as $option) {
            $limit = intval(rex_ini_get($option));
            if ($limit > 0) {
                $limits[] = $limit;
            }
        }

        return min($limits);
    }

    private static function plain(string $html): string
    {
        return trim(html_entity_decode(strip_tags(str_replace(['<br />', '<li>'], ' ', $html)), ENT_QUOTES));
    }

    /**
     * @param list<array<string, mixed>> $uploaded
     * @param list<string> $errors
     */
    private function respond(bool $browser, string $status, array $uploaded, array $errors, bool $form): never
    {
        rex_response::cleanOutputBuffers();
        rex_response::setStatus($status);
        rex_response::setHeader('Cache-Control', 'no-store');
        rex_response::setHeader('Referrer-Policy', 'no-referrer');
        rex_response::setHeader('X-Robots-Tag', 'noindex');

        if (!$browser) {
            rex_response::sendContent(json_encode(['uploaded' => $uploaded, 'errors' => $errors], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), 'application/json');
            exit;
        }

        ob_start();
        require rex_path::addon('content_mcp', 'views/upload.php');
        rex_response::sendContent(ob_get_clean() ?: '', 'text/html');
        exit;
    }
}
