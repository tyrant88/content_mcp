<?php

namespace McpServer;

use rex_addon;
use rex_article;
use rex_login;
use rex_response;
use rex_yrewrite;

/**
 * Vorschau-Links. Sperrt das maintenance-Addon die Website, führt der Link über eine signierte,
 * zeitlich begrenzte Adresse, die dem Besucher Durchlass gibt, ohne dessen Secret preiszugeben.
 */
final class Preview
{
    public const PATH = '/mcp/preview/';

    private const VALID_HOURS = 24;

    public function __construct(
        private readonly Tools $tools,
    ) {}

    public function url(rex_article $article): string
    {
        if (!self::isLocked($article) || '' === self::secret()) {
            return $this->tools->pageUrl($article);
        }

        $token = Token::current();
        $data = (time() + self::VALID_HOURS * 3600) . '-' . $article->getId() . '-' . $article->getClangId();

        return $this->tools->baseUrl() . self::PATH . $token->id . '-' . $data . '-' . $token->sign('preview|' . $data);
    }

    /**
     * Beantwortet einen Aufruf der Vorschau-Adresse.
     */
    public function handle(string $key): never
    {
        rex_response::cleanOutputBuffers();
        rex_response::setHeader('Cache-Control', 'no-store');
        rex_response::setHeader('Referrer-Policy', 'no-referrer');
        rex_response::setHeader('X-Robots-Tag', 'noindex');

        $token = 1 === preg_match('/^(\d{1,10})-((\d{1,12})-(\d{1,10})-(\d{1,10}))-([0-9a-f]{64})$/', $key, $match) ? Token::get(intval($match[1])) : null;
        if (!$token || !hash_equals($token->sign('preview|' . $match[2]), $match[6])) {
            $this->refuse(rex_response::HTTP_FORBIDDEN, 'Dieser Vorschau-Link ist ungültig.');
        }
        if (intval($match[3]) < time()) {
            $this->refuse(rex_response::HTTP_FORBIDDEN, 'Dieser Vorschau-Link ist abgelaufen. Bitte im Chat einen neuen geben lassen.');
        }
        $article = rex_article::get(intval($match[4]), intval($match[5]));
        if (!$article) {
            $this->refuse(rex_response::HTTP_NOT_FOUND, 'Diese Seite gibt es nicht mehr.');
        }

        $secret = self::secret();
        if ('' !== $secret) {
            // so merkt sich das maintenance-Addon selbst, dass jemand mit dessen Secret gekommen ist
            rex_login::startSession();
            rex_set_session('maintenance_secret', $secret);
        }

        rex_response::sendRedirect($this->tools->pageUrl($article));
    }

    private static function isLocked(rex_article $article): bool
    {
        $maintenance = rex_addon::get('maintenance');
        if (!$maintenance->isAvailable() || $maintenance->getConfig('silent_mode')) {
            return false;
        }
        if ($maintenance->getConfig('block_frontend') || $maintenance->getConfig('all_domains_locked')) {
            return true;
        }
        if (!class_exists(rex_yrewrite::class)) {
            return false;
        }

        $domain = rex_yrewrite::getDomainByArticleId($article->getId(), $article->getClangId())->getName();

        return !empty(((array) $maintenance->getConfig('domain_status', []))[$domain]);
    }

    private static function secret(): string
    {
        $maintenance = rex_addon::get('maintenance');

        return $maintenance->isAvailable() ? strval($maintenance->getConfig('maintenance_secret', '')) : '';
    }

    private function refuse(string $status, string $message): never
    {
        rex_response::setStatus($status);
        rex_response::sendContent($message, 'text/plain; charset=utf-8');
        exit;
    }
}
