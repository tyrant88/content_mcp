<?php

use McpServer\Endpoint;

if (rex::isFrontend()) {
    // EARLY: vor dem maintenance-Addon, das den Aufruf sonst umleitet; dank „load: late“ trotzdem nach yrewrite
    rex_extension::register('PACKAGES_INCLUDED', static function () {
        if (Endpoint::matches()) {
            (new Endpoint(rex_addon::get('mcp_server')))->handle();
        }
    }, rex_extension::EARLY);
}
