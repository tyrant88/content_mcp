<?php

use McpServer\Endpoint;
use McpServer\Preview;
use McpServer\Tools;
use McpServer\Upload;

if (rex::isFrontend()) {
    // EARLY: vor dem maintenance-Addon, das den Aufruf sonst umleitet; dank „load: late“ trotzdem nach yrewrite
    rex_extension::register('PACKAGES_INCLUDED', static function () {
        $addon = rex_addon::get('mcp_server');
        if (Endpoint::matches()) {
            (new Endpoint($addon))->handle();
        }

        $path = parse_url(rex_server('REQUEST_URI', 'string', ''), PHP_URL_PATH);
        if (is_string($path) && str_starts_with($path, Upload::PATH)) {
            (new Upload(new Tools($addon)))->handle(substr($path, strlen(Upload::PATH)));
        }
        if (is_string($path) && str_starts_with($path, Preview::PATH)) {
            (new Preview(new Tools($addon)))->handle(substr($path, strlen(Preview::PATH)));
        }
    }, rex_extension::EARLY);
}
