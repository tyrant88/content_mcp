<?php

namespace ContentMcp;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use rex;
use rex_article_content_editor;
use rex_login;
use rex_sql;
use Throwable;

/**
 * Liest die Felder eines Moduls aus seiner gerenderten Eingabemaske, so wie sie im Backend erscheint.
 * Dadurch ist egal, ob die Maske aus HTML, MForm oder MBlock besteht.
 */
final class ModuleForm
{
    private const MAX_OPTIONS = 50;

    private readonly DOMXPath $xpath;

    private function __construct(string $html)
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $this->xpath = new DOMXPath($document);
    }

    /**
     * @param array<string, mixed> $module
     * @return list<array<string, mixed>>|null null, wenn sich die Maske nicht auslesen lässt
     */
    public static function fields(array $module, int $articleId, int $clangId): ?array
    {
        if ('' === trim(strval($module['input']))) {
            return [];
        }

        $level = ob_get_level();
        $user = rex::getUser();
        try {
            if (PHP_SESSION_NONE === session_status()) {
                // manche Widgets brauchen eine Session
                rex_login::startSession();
            }
            rex::setProperty('user', Token::current()->user);

            return (new self(self::render($module, $articleId, $clangId)))->read();
        } catch (Throwable) {
            return null;
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            rex::setProperty('user', $user);
            if (PHP_SESSION_ACTIVE === session_status()) {
                // war nur für diese Maske da
                session_destroy();
                header_remove('Set-Cookie');
            }
        }
    }

    /**
     * @param array<string, mixed> $module
     */
    private static function render(array $module, int $articleId, int $clangId): string
    {
        $sql = rex_sql::factory();
        $sql->setValue('module_id', $module['id']);
        $sql->setValue('ctype_id', 1);

        $content = new class($articleId, $clangId) extends rex_article_content_editor {
            public function renderInput(rex_sql $sql, int $moduleId, string $input): string
            {
                $this->mode = 'edit';
                $this->function = 'add';
                $this->eval = true;

                return $this->getStreamOutput('module/' . $moduleId . '/input', $this->replaceVars($sql, $input));
            }
        };

        return $content->renderInput($sql, intval($module['id']), $module['input']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function read(): array
    {
        $fields = [];
        foreach ($this->xpath->query('//input | //select | //textarea') ?: [] as $element) {
            if (!$element instanceof DOMElement || 1 !== preg_match('/^REX_INPUT_(VALUE|MEDIALIST|MEDIA|LINKLIST|LINK)\[(\d+)\](.*)$/', $element->getAttribute('name'), $match)) {
                continue;
            }

            $kind = strtolower($match[1]);
            $type = 'input' === $element->nodeName ? (strtolower($element->getAttribute('type')) ?: 'text') : $element->nodeName;
            $choice = 'radio' === $type || 'checkbox' === $type;
            $multiple = str_ends_with($match[3], '[]') || $element->hasAttribute('multiple');
            $path = preg_replace('/\[\]$/', '', $match[3]);
            $key = $kind . $match[2] . $path;
            if (1 === preg_match('/REX_(?:INPUT_)?(MEDIALIST|MEDIA|LINKLIST|LINK)_/', $path, $widget)) {
                // Datei- oder Linkfeld in einer wiederholbaren Liste
                $type = strtolower($widget[1]);
            }

            if (isset($fields[$key]) && !$choice) {
                continue;
            }
            if (!isset($fields[$key])) {
                $fields[$key] = array_filter([
                    'field' => $kind . $match[2],
                    'path' => $path,
                    'label' => $this->label($element, $choice),
                    'group' => $this->text($this->xpath->query('ancestor::fieldset[legend][1]/legend', $element)->item(0)),
                    'type' => 'value' === $kind ? $type : $kind,
                    'multiple' => $multiple,
                    'hint' => $this->hint($element),
                ]);
            }

            if ($choice) {
                $value = $element->hasAttribute('value') ? $element->getAttribute('value') : 'on';
                $fields[$key]['options'][] = ['value' => $value, 'label' => $this->text($this->ownLabel($element))];
                if ($element->hasAttribute('checked')) {
                    $fields[$key]['default'] = $value;
                }
            } elseif ('select' === $type) {
                $fields[$key] += $this->options($element, $multiple);
            } elseif ('value' === $kind) {
                $default = 'textarea' === $type ? $element->textContent : $element->getAttribute('value');
                if ('' !== $default) {
                    $fields[$key]['default'] = $default;
                }
            }
        }

        return array_values($fields);
    }

    /**
     * @return array<string, mixed>
     */
    private function options(DOMElement $select, bool $multiple): array
    {
        $options = [];
        $default = null;
        foreach ($this->xpath->query('.//option', $select) ?: [] as $option) {
            if (!$option instanceof DOMElement) {
                continue;
            }
            $label = $this->text($option);
            $value = $option->hasAttribute('value') ? $option->getAttribute('value') : $label;
            $options[] = ['value' => $value, 'label' => $label];
            if ($option->hasAttribute('selected')) {
                $default = $value;
            }
        }

        $result = ['options' => array_slice($options, 0, self::MAX_OPTIONS)];
        if (count($options) > self::MAX_OPTIONS) {
            $result['more_options'] = count($options) - self::MAX_OPTIONS;
        }
        if (null === $default && !$multiple && [] !== $options) {
            $default = $options[0]['value'];
        }
        if (null !== $default) {
            $result['default'] = $default;
        }

        return $result;
    }

    private function ownLabel(DOMElement $element): ?DOMElement
    {
        $id = $element->getAttribute('id');
        if ('' !== $id) {
            foreach ($this->xpath->query('//label[@for]') ?: [] as $label) {
                if ($label instanceof DOMElement && $label->getAttribute('for') === $id) {
                    return $label;
                }
            }
        }
        $label = $this->xpath->query('ancestor::label[1]', $element)->item(0);

        return $label instanceof DOMElement ? $label : null;
    }

    private function label(DOMElement $element, bool $choice): string
    {
        $own = $this->ownLabel($element);
        $text = $this->text($own);
        if (!$choice && '' !== $text) {
            return $text;
        }

        // ohne Verknüpfung: die letzte Bezeichnung, die in derselben Zeile vor dem Feld steht
        $node = $element;
        while ($node instanceof DOMElement && !$this->isRow($node)) {
            foreach ($this->xpath->query('preceding-sibling::*', $node) ?: [] as $sibling) {
                $labels = $this->xpath->query('descendant-or-self::label', $sibling);
                $label = $labels->item($labels->length - 1);
                if ($label && (null === $own || !$label->isSameNode($own)) && !$this->labelsChoice($label)) {
                    $found = $this->text($label);
                }
            }
            if (isset($found) && '' !== $found) {
                return $found;
            }
            $node = $node->parentNode;
        }

        return $text;
    }

    /**
     * Beschriftet das Label eine einzelne Auswahl (Radio, Checkbox) statt eines ganzen Feldes?
     */
    private function labelsChoice(DOMElement $label): bool
    {
        $query = 'descendant::input[@type="radio" or @type="checkbox"]';
        if ($this->xpath->query($query, $label)->length > 0) {
            return true;
        }
        $for = $label->getAttribute('for');
        foreach ('' === $for ? [] : $this->xpath->query('//input[@type="radio" or @type="checkbox"]') as $input) {
            if ($input instanceof DOMElement && $input->getAttribute('id') === $for) {
                return true;
            }
        }

        return false;
    }

    private function hint(DOMElement $element): string
    {
        $row = $element->parentNode;
        while ($row instanceof DOMElement && 'body' !== $row->nodeName) {
            if ($this->xpath->query('.//*[starts-with(@name, "REX_INPUT_")]', $row)->length > 1) {
                // ab hier könnte der Hinweis zu einem anderen Feld gehören
                return '';
            }
            $help = $this->xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " help-block ")]', $row);
            if ($help->length > 0) {
                return $this->text($help->item(0));
            }
            $row = $row->parentNode;
        }

        return '';
    }

    private function isRow(DOMElement $element): bool
    {
        return in_array($element->nodeName, ['body', 'fieldset', 'form'], true)
            || str_contains(' ' . $element->getAttribute('class') . ' ', ' form-group ');
    }

    private function text(?DOMNode $node): string
    {
        return null === $node ? '' : trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
    }
}
