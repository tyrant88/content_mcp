<?php

rex_sql_table::get(rex::getTable('content_mcp_token'))
    ->ensurePrimaryIdColumn()
    ->ensureColumn(new rex_sql_column('name', 'varchar(191)'))
    ->ensureColumn(new rex_sql_column('token_hash', 'char(64)'))
    ->ensureColumn(new rex_sql_column('user', 'varchar(191)'))
    ->ensureColumn(new rex_sql_column('relay', 'tinyint(1)', false, '0'))
    ->ensureColumn(new rex_sql_column('ips', 'varchar(255)', false, ''))
    ->ensureColumn(new rex_sql_column('createdate', 'datetime'))
    ->ensureColumn(new rex_sql_column('lastused', 'datetime', true))
    ->ensureIndex(new rex_sql_index('token_hash', ['token_hash'], rex_sql_index::UNIQUE))
    ->ensure();

rex_sql_table::get(rex::getTable('content_mcp_history'))
    ->ensurePrimaryIdColumn()
    ->ensureColumn(new rex_sql_column('createdate', 'datetime'))
    ->ensureColumn(new rex_sql_column('user', 'varchar(191)'))
    ->ensureColumn(new rex_sql_column('token_name', 'varchar(191)'))
    ->ensureColumn(new rex_sql_column('tool', 'varchar(50)'))
    ->ensureColumn(new rex_sql_column('object_table', 'varchar(100)'))
    ->ensureColumn(new rex_sql_column('object_id', 'int(10) unsigned'))
    ->ensureColumn(new rex_sql_column('clang_id', 'int(10) unsigned'))
    ->ensureColumn(new rex_sql_column('state_before', 'longtext', true))
    ->ensureColumn(new rex_sql_column('state_after', 'longtext', true))
    ->ensureIndex(new rex_sql_index('object', ['object_table', 'object_id']))
    ->ensure();
