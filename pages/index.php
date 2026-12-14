<?php

use McpServer\Tools;

$addon = rex_addon::get('mcp_server');

echo rex_view::title($addon->i18n('title'));

$endpoint = rtrim(rex::getServer(), '/') . '/mcp';

$fragment = new rex_fragment();
$fragment->setVar('title', $addon->i18n('endpoint'), false);
$fragment->setVar('body', '<p><code>' . rex_escape($endpoint) . '</code></p><p>' . rex_escape($addon->i18n('endpoint_note')) . '</p>', false);
echo $fragment->parse('core/page/section.php');

$form = rex_config_form::factory('mcp_server');

$field = $form->addTextField('token');
$field->setLabel($addon->i18n('token'));

$field = $form->addSelectField('user');
$field->setLabel($addon->i18n('user'));
$field->setNotice($addon->i18n('user_note'));
$select = $field->getSelect();
$select->addOption($addon->i18n('user_none'), '');
foreach (rex_sql::factory()->getArray('SELECT login, name FROM ' . rex::getTable('user') . ' WHERE status = 1 ORDER BY login') as $row) {
    $select->addOption($row['login'] . ('' !== (string) $row['name'] ? ' – ' . $row['name'] : ''), $row['login']);
}

$field = $form->addSelectField('online_edit');
$field->setLabel($addon->i18n('online_edit'));
$select = $field->getSelect();
$select->addOption($addon->i18n('online_edit_no'), 0);
$select->addOption($addon->i18n('online_edit_yes'), 1);

$field = $form->addSelectField('blocked_modules');
$field->setLabel($addon->i18n('blocked_modules'));
$field->setNotice($addon->i18n('blocked_modules_note'));
$select = $field->getSelect();
$select->setMultiple();
$select->setSize(8);
foreach (rex_sql::factory()->getArray('SELECT id, name FROM ' . rex::getTable('module') . ' ORDER BY name') as $row) {
    $select->addOption($row['name'], $row['id']);
}

$field = $form->addTextField('preview_query');
$field->setLabel($addon->i18n('preview_query'));
$field->setNotice($addon->i18n('preview_query_note'));

$field = $form->addTextAreaField('yform_tables');
$field->setLabel($addon->i18n('yform_tables'));
$field->setNotice($addon->i18n('yform_tables_note'));

$field = $form->addSelectField('status_switch');
$field->setLabel($addon->i18n('status_switch'));
$field->setNotice($addon->i18n('status_switch_note'));
$select = $field->getSelect();
$select->addOption($addon->i18n('status_switch_no'), 0);
$select->addOption($addon->i18n('status_switch_yes'), 1);

$fragment = new rex_fragment();
$fragment->setVar('class', 'edit', false);
$fragment->setVar('title', $addon->i18n('settings'), false);
$fragment->setVar('body', $form->get(), false);
echo $fragment->parse('core/page/section.php');

$rows = '';
if (is_file(Tools::logPath())) {
    $count = 0;
    foreach (rex_log_file::factory(Tools::logPath()) as $entry) {
        $data = $entry->getData();
        $rows .= '<tr><td>' . rex_escape(rex_formatter::intlDateTime($entry->getTimestamp(), [IntlDateFormatter::SHORT, IntlDateFormatter::MEDIUM])) . '</td><td>' . rex_escape($data[0] ?? '') . '</td><td>' . rex_escape($data[1] ?? '') . '</td></tr>';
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
    $content = '<table class="table table-striped"><thead><tr><th>' . rex_escape($addon->i18n('log_time')) . '</th><th>' . rex_escape($addon->i18n('log_tool')) . '</th><th>' . rex_escape($addon->i18n('log_detail')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    $fragment = new rex_fragment();
    $fragment->setVar('title', $addon->i18n('log'), false);
    $fragment->setVar('content', $content, false);
}
echo $fragment->parse('core/page/section.php');
