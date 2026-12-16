<?php

rex_sql_table::get(rex::getTable('mcp_server_history'))->drop();
rex_sql_table::get(rex::getTable('mcp_server_token'))->drop();
