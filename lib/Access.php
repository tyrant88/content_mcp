<?php

namespace ContentMcp;

use rex;
use rex_article;
use rex_clang;
use rex_plugin;
use rex_user;
use rex_yform_manager_table;
use rex_yform_manager_table_authorization;

/**
 * Rechte des Benutzers, unter dem ein Zugang arbeitet: dieselben wie im Backend.
 * Zugänge ohne Benutzer dürfen nur lesen, dafür alles, was in den Einstellungen freigegeben ist.
 */
final class Access
{
    public static function category(int $categoryId): bool
    {
        $user = self::user();

        return !$user || $user->getComplexPerm('structure')->hasCategoryPerm($categoryId);
    }

    public static function article(rex_article $article): bool
    {
        return self::category(intval($article->getCategoryId()));
    }

    public static function clang(int $clangId): bool
    {
        $user = self::user();

        return !$user || rex_clang::count() <= 1 || $user->getComplexPerm('clang')->hasPerm($clangId);
    }

    public static function module(int $moduleId): bool
    {
        $user = self::user();

        return !$user || $user->getComplexPerm('modules')->hasPerm($moduleId);
    }

    /**
     * Quelltext von Modulen sehen im Backend nur Administratoren; Zugänge ohne Benutzer lesen alles.
     */
    public static function moduleSource(): bool
    {
        $user = self::user();

        return !$user || $user->isAdmin();
    }

    public static function mediaCategory(int $categoryId): bool
    {
        $user = self::user();

        return !$user || $user->getComplexPerm('media')->hasCategoryPerm($categoryId);
    }

    public static function table(rex_yform_manager_table $table, bool $write = false): bool
    {
        $user = self::user();

        return !$user || rex_yform_manager_table_authorization::onAttribute($write ? 'EDIT' : 'VIEW', $table, $user);
    }

    /**
     * @param string $perm z. B. „addArticle[]“
     * @param string $action was nicht erlaubt ist, für die Meldung
     */
    public static function require(string $perm, string $action): void
    {
        if (!rex::requireUser()->hasPerm($perm)) {
            throw self::denied($action);
        }
    }

    /**
     * Geschrieben wird immer die Liveversion; mit dem Versions-Plugin braucht das ein eigenes Recht.
     */
    public static function requireLiveVersion(): void
    {
        if (rex_plugin::get('structure', 'version')->isAvailable()) {
            self::require('version[live_version]', 'die Liveversion von Seiten ändern');
        }
    }

    public static function denied(string $action): ToolException
    {
        return new ToolException('Nicht erlaubt: Der REDAXO-Benutzer dieses Zugangs darf nicht ' . $action . '. Das regelt seine Rolle im Backend.');
    }

    private static function user(): ?rex_user
    {
        return Token::current()->user;
    }
}
