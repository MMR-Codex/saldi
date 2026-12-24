<?php
// tests/characterization/support/AccountCardForm.php
//
// The fields a browser posts when a button of a drawn page form is pressed, in form order, and the query string of the
// form's action, for tests that save the debtor or creditor card through support/run_account_card_page.php.
// Like AccountCardStaleSaveTest::formOf(), for any form name and button: every named, enabled input of the form (also
// one outside it with form='<its id>'), the ticked boxes, the selected (or first) option of each select and each
// textarea; scripts and comments are left out, and an attribute value is read as a browser reads it (entities decoded).
// Also the value of a named input as a browser shows it (DOMDocument).
//
// History:
// 20261224 CL/MMR SST-1236 Created for CreditorCardDoubleQuoteTest and DebitorkortDoubleQuoteTest.

final class AccountCardForm
{
    /**
     * @return array{query:string, fields:list<array{0:string, 1:string}>}
     */
    public static function fields(string $html, string $formName, string $button = 'submit'): array
    {
        $html = preg_replace(['#<script\b.*?</script\s*>#is', '#<!--.*?-->#s'], '', $html);
        $attr = '((?:[^>"\']|"[^"]*"|\'[^\']*\')*)';
        preg_match_all("#<form\\b$attr>|</form\\s*>|<input\\b$attr>|<textarea\\b$attr>(.*?)</textarea\\s*>|<select\\b$attr>(.*?)</select\\s*>#is", $html, $tags, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $current = null;
        $formId = null;
        $action = null;
        $fields = [];
        $pressed = null;
        foreach ($tags as $tag) {
            $start = strtolower(substr($tag[0], 0, 6));
            if (str_starts_with($start, '<form')) {
                $attrs = self::attributes((string)$tag[1]);
                $current = $attrs['name'] ?? '';
                if ($current === $formName && $action === null) {
                    $formId = $attrs['id'] ?? null;
                    $action = $attrs['action'] ?? '';
                }
                continue;
            }
            if (str_starts_with($start, '</form')) {
                $current = null;
                continue;
            }
            $attrs = self::attributes((string)($tag[2] ?? $tag[3] ?? $tag[5]));
            $owner = isset($attrs['form']) ? ($formId !== null && $attrs['form'] === $formId) : ($current === $formName);
            $name = $attrs['name'] ?? '';
            if (!$owner || $name === '' || isset($attrs['disabled'])) {
                continue;
            }
            if ($start === '<input') {
                $type = strtolower($attrs['type'] ?? 'text');
                if (in_array($type, ['submit', 'image', 'button', 'reset', 'file'], true)) {
                    if ($type === 'submit' && $name === $button && $pressed === null) {
                        $pressed = [$name, $attrs['value'] ?? ''];
                    }
                    continue;
                }
                if (in_array($type, ['checkbox', 'radio'], true) && !isset($attrs['checked'])) {
                    continue;
                }
                $fields[] = [$name, $attrs['value'] ?? (in_array($type, ['checkbox', 'radio'], true) ? 'on' : '')];
            } elseif (str_starts_with($start, '<texta')) {
                $fields[] = [$name, preg_replace('/^\r?\n/', '', html_entity_decode((string)$tag[4], ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
            } else {
                preg_match_all("#<option\\b$attr>(.*?)(?=<option\\b|</optgroup|$)#is", (string)$tag[6], $options, PREG_SET_ORDER);
                $chosen = null;
                foreach ($options as $option) {
                    $optionAttrs = self::attributes($option[1]);
                    $value = $optionAttrs['value'] ?? trim(html_entity_decode(strip_tags($option[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    if ($chosen === null || isset($optionAttrs['selected'])) {
                        $chosen = $value;
                    }
                }
                if ($chosen !== null) {
                    $fields[] = [$name, $chosen];
                }
            }
        }
        if ($action === null) {
            throw new RuntimeException("the page draws no form named $formName");
        }
        if ($pressed === null) {
            throw new RuntimeException("the $formName form has no $button button");
        }
        $fields[] = $pressed;
        return ['query' => (string)parse_url(html_entity_decode($action, ENT_QUOTES | ENT_HTML5, 'UTF-8'), PHP_URL_QUERY), 'fields' => $fields];
    }

    /**
     * The value of each named input as a browser shows it, or null where the page draws no such input.
     *
     * @param list<string> $names
     * @return array<string, string|null>
     */
    public static function shownValues(string $html, array $names): array
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        $xpath = new DOMXPath($doc);
        $out = [];
        foreach ($names as $name) {
            $node = $xpath->query('//input[@name=' . self::xpathLiteral($name) . ']')->item(0);
            $out[$name] = $node instanceof DOMElement ? $node->getAttribute('value') : null;
        }
        return $out;
    }

    private static function xpathLiteral(string $text): string
    {
        return strpos($text, "'") === false ? "'$text'" : 'concat(\'' . str_replace("'", "', \"'\", '", $text) . '\')';
    }

    /** @return array<string, string> a tag's attributes, lower-case names, the first of a repeated name */
    private static function attributes(string $text): array
    {
        preg_match_all('#([^\s=/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?#s', $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $attrs = [];
        foreach ($matches as $match) {
            $name = strtolower($match[1]);
            if (!array_key_exists($name, $attrs)) {
                $attrs[$name] = html_entity_decode((string)($match[2] ?? $match[3] ?? $match[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $attrs;
    }
}
