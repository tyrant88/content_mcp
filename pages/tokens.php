<?php

use ContentMcp\Route;
use ContentMcp\Token;

$addon = rex_addon::get('content_mcp');
$csrfToken = rex_csrf_token::factory('content_mcp_token');

$func = rex_request('func', 'string');
$name = trim(rex_post('name', 'string'));
$login = rex_post('user', 'string');
$relay = 1 === rex_post('relay', 'int');
$ips = Token::splitIps(rex_post('ips', 'string'));
$invalidIps = array_filter($ips, static fn (string $ip) => !Token::isIp($ip));

if (in_array($func, ['create', 'delete'], true) && !$csrfToken->isValid()) {
    echo rex_view::error(rex_i18n::msg('csrf_token_invalid'));
    $func = '';
} elseif ('delete' === $func) {
    Token::delete(rex_get('id', 'int'));
    echo rex_view::success($addon->i18n('token_deleted'));
    $func = '';
} elseif ('create' === $func) {
    if ('' === $name) {
        echo rex_view::error($addon->i18n('token_name_missing'));
        $func = 'add';
    } elseif ([] !== $invalidIps || mb_strlen(implode(', ', $ips)) > 255) {
        echo rex_view::error($addon->i18n('token_ips_invalid', implode(', ', $invalidIps ?: $ips)));
        $func = 'add';
    } else {
        $token = Token::create($name, $login, $relay, implode(', ', $ips));
        echo rex_view::success($addon->i18n('token_created', $name) . '<br><code id="content-mcp-token">' . rex_escape($token) . '</code><br><clipboard-copy for="content-mcp-token" class="btn btn-copy btn-primary">' . rex_i18n::msg('copy_to_clipboard') . '</clipboard-copy>');
        $func = '';
    }
}

if ('add' === $func) {
    $select = new rex_select();
    $select->setName('user');
    $select->setId('content-mcp-token-user');
    $select->setAttribute('class', 'form-control');
    $select->setSize(1);
    $select->addOption($addon->i18n('user_none'), '');
    foreach (rex_sql::factory()->getArray('SELECT login, name FROM ' . rex::getTable('user') . ' WHERE status = 1 ORDER BY login') as $row) {
        $select->addOption($row['login'] . ('' !== strval($row['name']) ? ' – ' . $row['name'] : ''), $row['login']);
    }
    $select->setSelected($login);

    $type = new rex_select();
    $type->setName('relay');
    $type->setId('content-mcp-token-relay');
    $type->setAttribute('class', 'form-control');
    $type->setSize(1);
    $type->addOption($addon->i18n('token_relay_no'), 0);
    $type->addOption($addon->i18n('token_relay_yes'), 1);
    $type->setSelected($relay ? 1 : 0);

    $fragment = new rex_fragment();
    $fragment->setVar('elements', [
        [
            'label' => '<label for="content-mcp-token-name">' . $addon->i18n('token_name') . '</label>',
            'field' => '<input class="form-control" type="text" id="content-mcp-token-name" name="name" value="' . rex_escape($name) . '" maxlength="191" required autofocus>',
            'note' => $addon->i18n('token_name_note'),
        ],
        [
            'label' => '<label for="content-mcp-token-user">' . $addon->i18n('user') . '</label>',
            'field' => $select->get(),
            'note' => $addon->i18n('user_note'),
        ],
        [
            'label' => '<label for="content-mcp-token-relay">' . $addon->i18n('token_relay') . '</label>',
            'field' => $type->get(),
            'note' => $addon->i18n('token_relay_note'),
        ],
        [
            'label' => '<label for="content-mcp-token-ips">' . $addon->i18n('token_ips') . '</label>',
            'field' => '<input class="form-control" type="text" id="content-mcp-token-ips" name="ips" value="' . rex_escape(implode(', ', $ips)) . '" maxlength="255">',
            'note' => $addon->i18n('token_ips_note'),
        ],
    ], false);
    $body = $fragment->parse('core/form/form.php');

    $fragment = new rex_fragment();
    $fragment->setVar('elements', [
        ['field' => '<a class="btn btn-abort" href="' . rex_url::currentBackendPage() . '">' . rex_i18n::msg('form_abort') . '</a>'],
        ['field' => '<button class="btn btn-save rex-form-aligned" type="submit">' . $addon->i18n('token_add') . '</button>'],
    ], false);
    $buttons = $fragment->parse('core/form/submit.php');

    $fragment = new rex_fragment();
    $fragment->setVar('class', 'edit', false);
    $fragment->setVar('title', $addon->i18n('token_add'));
    $fragment->setVar('body', $body, false);
    $fragment->setVar('buttons', $buttons, false);

    echo '<form action="' . rex_url::currentBackendPage() . '" method="post"><input type="hidden" name="func" value="create">' . $csrfToken->getHiddenField() . $fragment->parse('core/page/section.php') . '</form>';

    return;
}

$fragment = new rex_fragment();
$fragment->setVar('title', $addon->i18n('endpoint'));
$fragment->setVar('body', '<p><code>' . rex_escape(Route::url()) . '</code></p><p>' . $addon->i18n('endpoint_note') . '</p>', false);
echo $fragment->parse('core/page/section.php');

$list = rex_list::factory('SELECT id, name, user, relay, ips, createdate, lastused FROM ' . Token::table() . ' ORDER BY name, id', 50, 'content_mcp_token');
$list->addTableAttribute('class', 'table-striped table-hover');
$list->setNoRowsMessage($addon->i18n('token_none'));

$thIcon = '<a class="rex-link-expanded" href="' . $list->getUrl(['func' => 'add']) . '" title="' . $addon->i18n('token_add') . '"><i class="rex-icon rex-icon-add"></i></a>';
$list->addColumn($thIcon, '<i class="rex-icon fa-key"></i>', 0, ['<th class="rex-table-icon">###VALUE###</th>', '<td class="rex-table-icon">###VALUE###</td>']);

$list->removeColumn('id');
$list->setColumnLabel('name', $addon->i18n('token_name'));
$list->setColumnLabel('user', $addon->i18n('user'));
$list->setColumnFormat('user', 'custom', static function () use ($list, $addon) {
    $login = strval($list->getValue('user'));
    if ('' === $login) {
        return $addon->i18n('user_none');
    }
    $user = rex_user::forLogin($login);

    return $user && 1 == $user->getValue('status') ? rex_escape($login) : $addon->i18n('token_user_locked', $login);
});
$list->setColumnLabel('relay', $addon->i18n('token_relay'));
$list->setColumnFormat('relay', 'custom', static fn () => 1 == $list->getValue('relay') ? $addon->i18n('token_relay_yes_short') : $addon->i18n('token_relay_no'));
$list->setColumnLabel('ips', $addon->i18n('token_ips'));
$list->setColumnFormat('ips', 'custom', static fn () => '' === $list->getValue('ips') ? $addon->i18n('token_ips_all') : rex_escape($list->getValue('ips')));
$list->setColumnLabel('createdate', $addon->i18n('token_createdate'));
$list->setColumnFormat('createdate', 'intlDateTime');
$list->setColumnLabel('lastused', $addon->i18n('token_lastused'));
$list->setColumnFormat('lastused', 'custom', static function () use ($list, $addon) {
    $lastused = $list->getValue('lastused');

    return null === $lastused ? $addon->i18n('token_never') : rex_escape(rex_formatter::intlDateTime($lastused));
});

$list->addColumn('delete', '<i class="rex-icon rex-icon-delete"></i> ' . rex_i18n::msg('delete'), -1, ['<th class="rex-table-action">' . $addon->i18n('token_function') . '</th>', '<td class="rex-table-action">###VALUE###</td>']);
$list->setColumnParams('delete', ['func' => 'delete', 'id' => '###id###'] + $csrfToken->getUrlParams());
$list->addLinkAttribute('delete', 'data-confirm', $addon->i18n('token_delete_confirm'));

$fragment = new rex_fragment();
$fragment->setVar('title', $addon->i18n('tokens'));
$fragment->setVar('content', $list->get(), false);
echo $fragment->parse('core/page/section.php');
