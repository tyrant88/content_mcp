<?php

rex_sql_table::get(rex::getTable('content_mcp_history'))->drop();
rex_sql_table::get(rex::getTable('content_mcp_token'))->drop();
