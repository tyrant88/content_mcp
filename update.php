<?php

$addon = rex_addon::get('mcp_server');

$addon->includeFile(__DIR__ . '/install.php');

// bis 0.7.0 gab es genau einen Token, im Klartext in der Konfiguration
$token = $addon->getConfig('token');
if (is_string($token) && '' !== $token) {
    $sql = rex_sql::factory();
    $sql->setTable(rex::getTable('mcp_server_token'));
    $sql->setValue('name', 'Bisheriger Token');
    $sql->setValue('token_hash', hash('sha256', $token));
    $sql->setValue('user', $addon->getConfig('user', ''));
    $sql->setValue('createdate', rex_sql::datetime());
    $sql->insertOrUpdate();
}
$addon->removeConfig('token');
$addon->removeConfig('user');
