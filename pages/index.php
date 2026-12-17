<?php

echo rex_view::title(rex_addon::get('content_mcp')->i18n('title'));

rex_be_controller::includeCurrentPageSubPath();
