<?php

$addon = rex_addon::get('mcp_server');

if (!$addon->hasConfig('token')) {
    $addon->setConfig('token', bin2hex(random_bytes(32)));
}

rex_sql_table::get(rex::getTable('mcp_server_history'))
    ->ensurePrimaryIdColumn()
    ->ensureColumn(new rex_sql_column('createdate', 'datetime'))
    ->ensureColumn(new rex_sql_column('user', 'varchar(191)'))
    ->ensureColumn(new rex_sql_column('tool', 'varchar(50)'))
    ->ensureColumn(new rex_sql_column('object_table', 'varchar(100)'))
    ->ensureColumn(new rex_sql_column('object_id', 'int(10) unsigned'))
    ->ensureColumn(new rex_sql_column('clang_id', 'int(10) unsigned'))
    ->ensureColumn(new rex_sql_column('state_before', 'longtext', true))
    ->ensureColumn(new rex_sql_column('state_after', 'longtext', true))
    ->ensureIndex(new rex_sql_index('object', ['object_table', 'object_id']))
    ->ensure();
