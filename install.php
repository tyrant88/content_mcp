<?php

$addon = rex_addon::get('mcp_server');

if (!$addon->hasConfig('token')) {
    $addon->setConfig('token', bin2hex(random_bytes(32)));
}
