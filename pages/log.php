<?php

use ContentMcp\Tools;

$addon = rex_addon::get('content_mcp');

$rows = '';
if (is_file(Tools::logPath())) {
    $count = 0;
    foreach (rex_log_file::factory(Tools::logPath()) as $entry) {
        $data = $entry->getData();
        $rows .= '<tr><td>' . rex_escape(rex_formatter::intlDateTime($entry->getTimestamp(), [IntlDateFormatter::SHORT, IntlDateFormatter::MEDIUM])) . '</td><td>' . rex_escape($data[2] ?? '') . '</td><td>' . rex_escape($data[0] ?? '') . '</td><td>' . rex_escape($data[1] ?? '') . '</td></tr>';
        if (++$count >= 50) {
            break;
        }
    }
}

if ('' === $rows) {
    $content = '<p>' . rex_escape($addon->i18n('log_empty')) . '</p>';
    $fragment = new rex_fragment();
    $fragment->setVar('title', $addon->i18n('log'), false);
    $fragment->setVar('body', $content, false);
} else {
    $content = '<table class="table table-striped"><thead><tr><th>' . rex_escape($addon->i18n('log_time')) . '</th><th>' . rex_escape($addon->i18n('log_token')) . '</th><th>' . rex_escape($addon->i18n('log_tool')) . '</th><th>' . rex_escape($addon->i18n('log_detail')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    $fragment = new rex_fragment();
    $fragment->setVar('title', $addon->i18n('log'), false);
    $fragment->setVar('content', $content, false);
}
echo $fragment->parse('core/page/section.php');
