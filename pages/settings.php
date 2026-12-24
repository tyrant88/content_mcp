<?php

use ContentMcp\MetaFields;

$addon = rex_addon::get('content_mcp');

$form = rex_config_form::factory('content_mcp');

$field = $form->addSelectField('edit_scope');
$field->setLabel($addon->i18n('edit_scope'));
$field->setNotice($addon->i18n('edit_scope_note'));
$select = $field->getSelect();
$select->addOption($addon->i18n('edit_scope_all'), '');
$select->addOption($addon->i18n('edit_scope_texts'), 'texts');

$field = $form->addSelectField('online_edit');
$field->setLabel($addon->i18n('online_edit'));
$field->setNotice($addon->i18n('online_edit_note'));
$select = $field->getSelect();
$select->addOption($addon->i18n('online_edit_no'), 0);
$select->addOption($addon->i18n('online_edit_yes'), 1);

$field = $form->addSelectField('create_articles');
$field->setLabel($addon->i18n('create_articles'));
$field->setNotice($addon->i18n('create_articles_note'));
$select = $field->getSelect();
$select->addOption($addon->i18n('create_articles_no'), 0);
$select->addOption($addon->i18n('create_articles_yes'), 1);

$field = $form->addSelectField('status_switch');
$field->setLabel($addon->i18n('status_switch'));
$field->setNotice($addon->i18n('status_switch_note'));
$select = $field->getSelect();
$select->addOption($addon->i18n('status_switch_no'), 0);
$select->addOption($addon->i18n('status_switch_yes'), 1);

$metaFields = MetaFields::available();
if ([] !== $metaFields) {
    $field = $form->addSelectField('meta_fields');
    $field->setLabel($addon->i18n('meta_fields'));
    $field->setNotice($addon->i18n('meta_fields_note'));
    $select = $field->getSelect();
    $select->setMultiple();
    $select->setSize(min(8, count($metaFields)));
    foreach ($metaFields as $name => $label) {
        $select->addOption($label . ' (' . $name . ')', $name);
    }
}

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

$fragment = new rex_fragment();
$fragment->setVar('class', 'edit', false);
$fragment->setVar('title', $addon->i18n('settings'), false);
$fragment->setVar('body', $form->get(), false);
echo $fragment->parse('core/page/section.php');
