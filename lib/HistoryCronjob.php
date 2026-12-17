<?php

namespace ContentMcp;

use rex_addon;
use rex_cronjob;

/**
 * Löscht alte Einträge aus dem Verlauf.
 */
final class HistoryCronjob extends rex_cronjob
{
    private const DEFAULT_DAYS = 180;

    public function execute()
    {
        $days = intval($this->getParam('days', self::DEFAULT_DAYS));
        if ($days < 1) {
            $this->setMessage(rex_addon::get('content_mcp')->i18n('cronjob_days_invalid'));

            return false;
        }

        $this->setMessage(rex_addon::get('content_mcp')->i18n('cronjob_deleted', strval(History::deleteOlderThan($days))));

        return true;
    }

    public function getTypeName()
    {
        return rex_addon::get('content_mcp')->i18n('cronjob_title');
    }

    public function getParamFields()
    {
        return [[
            'label' => rex_addon::get('content_mcp')->i18n('cronjob_days'),
            'name' => 'days',
            'type' => 'text',
            'default' => strval(self::DEFAULT_DAYS),
            'notice' => rex_addon::get('content_mcp')->i18n('cronjob_days_note'),
        ]];
    }
}
