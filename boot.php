<?php

use ContentMcp\Endpoint;
use ContentMcp\HistoryCronjob;
use ContentMcp\Preview;
use ContentMcp\Route;
use ContentMcp\Tools;
use ContentMcp\Upload;

if (rex_addon::get('cronjob')->isAvailable() && !rex::isSafeMode()) {
    rex_cronjob_manager::registerType(HistoryCronjob::class);
}

if (rex::isFrontend()) {
    // EARLY: vor dem maintenance-Addon, das den Aufruf sonst umleitet; dank „load: late“ trotzdem nach yrewrite
    rex_extension::register('PACKAGES_INCLUDED', static function () {
        $path = Route::current();
        if (null === $path) {
            return;
        }

        $addon = rex_addon::get('content_mcp');
        if ('' === $path) {
            (new Endpoint($addon))->handle();
        }
        if (str_starts_with($path, Upload::PATH)) {
            (new Upload(new Tools($addon)))->handle(substr($path, strlen(Upload::PATH)));
        }
        if (str_starts_with($path, Preview::PATH)) {
            (new Preview(new Tools($addon)))->handle(substr($path, strlen(Preview::PATH)));
        }
    }, rex_extension::EARLY);
}
