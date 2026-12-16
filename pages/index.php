<?php

echo rex_view::title(rex_addon::get('mcp_server')->i18n('title'));

rex_be_controller::includeCurrentPageSubPath();
