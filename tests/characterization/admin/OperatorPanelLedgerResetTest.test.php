<?php
//
// strict_types is off on purpose: eval'd code inherits the calling file's setting, and the lifted function runs as on the page.

use PHPUnit\Framework\TestCase;

/**
 * SST-1181: «Nulstil regnskab» could not be reached from the operator panel (Administrationspanelet).
 *
 * The reset was moved to the classic admin panel (admin/admin_panel.php, action reset_ledger, SD-828 / PR #1131), but
 * that page sends Saldi staff on to admin/operator_panel.php for every GET, and the operator panel had no reset. Only a
 * hand-typed &klassisk=1 reached the button. The operator panel's overview also described «Slet regnskab»
 * (operator_slet.php, which only deletes closed accounts) as «Slet eller nulstil et regnskab».
 *
 * Pins:
 * - the account card's Indstillinger tab in the operator panel has a «Nulstil regnskab» form that posts the same fields
 *   as the classic card (action reset_ledger, regnskab_id, keep_accounts, keep_items, confirm_name, csrf_token) to
 *   admin_panel.php, with return_to=operator_panel, so the same reset, name check, CSRF check and audit log run there;
 * - admin_panel.php sends such a post back to the operator panel's Indstillinger tab for the same account with the
 *   message as the panel's own note, whether the reset ran or was refused, and before the classic success redirect;
 *   the URL is built from the account id only;
 * - the overview no longer says that «Slet regnskab» resets.
 *
 * The pages are scripts (session, includes, output), so the function and the blocks are lifted out of their source
 * rather than loaded with them, as in LedgerResetRedirectTest.
 *
 * History:
 * 20261219 CL/MMR Created (SST-1181).
 * 20261219 CL/MMR Codex round 1: admin_panel_reset_target() decides the redirect; the missing-account page shows the note.
 */
final class OperatorPanelLedgerResetTest extends TestCase
{
    private const ADMIN_PANEL = __DIR__ . '/../../../admin/admin_panel.php';
    private const OPERATOR_PANEL = __DIR__ . '/../../../admin/operator_panel.php';
    private const OPERATOR_OVERVIEW = __DIR__ . '/../../../admin/operator_overblik.php';

    private static function source(string $file): string
    {
        $source = file_get_contents($file);
        self::assertNotFalse($source, 'could not read ' . basename($file));
        return $source;
    }

    /** The source of one function in admin/admin_panel.php, from `function` to its closing brace. */
    private static function functionSource(string $name): string
    {
        $tokens = token_get_all(self::source(self::ADMIN_PANEL));
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_FUNCTION) {
                continue;
            }
            $j = $i + 1;
            while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $name) {
                continue;
            }
            $depth = 0;
            for ($k = $j; $k < count($tokens); $k++) {
                $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                if ($text === '{' || (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif ($text === '}') {
                    $depth--;
                    if ($depth === 0) {
                        return implode('', array_map(static fn($t) => is_array($t) ? $t[1] : $t, array_slice($tokens, $i, $k - $i + 1)));
                    }
                }
            }
        }
        self::fail("function $name() is not in admin/admin_panel.php");
    }

    /** The `if ($action === 'reset_ledger') { ... }` block of admin/admin_panel.php. */
    private static function resetBlock(): string
    {
        $source = self::source(self::ADMIN_PANEL);
        $start = strpos($source, "if (\$action === 'reset_ledger') {");
        self::assertNotFalse($start, 'the reset_ledger action is gone from admin/admin_panel.php');
        $depth = 0;
        for ($k = $start + strlen("if (\$action === 'reset_ledger') "); $k < strlen($source); $k++) {
            if ($source[$k] === '{') {
                $depth++;
            } elseif ($source[$k] === '}' && --$depth === 0) {
                return substr($source, $start, $k - $start + 1);
            }
        }
        self::fail('the reset_ledger block does not close');
    }

    /** The operator panel's Indstillinger tab: from its `elseif ($tab == 'indstillinger')` to the Log tab's `else`. */
    private static function settingsTab(): string
    {
        $source = self::source(self::OPERATOR_PANEL);
        $start = strpos($source, "} elseif (\$tab == 'indstillinger') {");
        self::assertNotFalse($start, 'the operator panel has no Indstillinger tab');
        $end = strpos($source, "\t} else {\n", $start);
        self::assertNotFalse($end, 'the Indstillinger tab does not end where the Log tab starts');
        return substr($source, $start, $end - $start);
    }

    public function test_the_operator_panel_settings_tab_has_a_reset_form_posting_to_the_classic_reset(): void
    {
        $tab = self::settingsTab();
        $this->assertStringContainsString("vr_t('Nulstil regnskab','Reset account')", $tab, 'the Indstillinger tab has a «Nulstil regnskab» section');
        $this->assertMatchesRegularExpression('/<form method=\\\\"post\\\\" action=\\\\"admin_panel\.php\?regnskab_id=\$rid\\\\"/', $tab, 'the form posts to the classic reset for this account');
        foreach ([
            'name=\"action\" value=\"reset_ledger\"',
            'name=\"regnskab_id\" value=\"$rid\"',
            'name=\"return_to\" value=\"operator_panel\"',
            'name=\"csrf_token\" value=\"".vr_h($_SESSION[\'csrf_token\'])."\"',
            'name=\"keep_accounts\" value=\"1\"',
            'name=\"keep_items\" value=\"1\"',
            'name=\"confirm_name\"',
        ] as $field) {
            $this->assertStringContainsString($field, $tab, "the form sends $field like the classic card");
        }
        $this->assertStringContainsString("if (\$reg['db'] && \$reg['db'] != \$sqdb)", $tab, 'never offered for the master database itself');
        $this->assertStringContainsString("if (empty(\$_SESSION['csrf_token'])) \$_SESSION['csrf_token'] = bin2hex(random_bytes(32));", $tab, 'the session has the token admin_panel.php checks, also when the classic page was never opened');
    }

    public function test_a_post_from_the_operator_panel_goes_back_there_whether_the_reset_ran_or_not(): void
    {
        $block = self::resetBlock();
        $read = strpos($block, "\$reset_to_operator_panel = (ifset(\$_POST, 'return_to', '') === 'operator_panel');");
        $this->assertNotFalse($read, 'return_to is read with the other inputs');
        $this->assertLessThan(strpos($block, 'resetAccount('), $read, 'before anything is reset');
        $this->assertStringContainsString('admin_panel_reset_target($regnskab_id, $message, $message_type, $reset_to_operator_panel)', $block);
        $this->assertStringContainsString('perm_require_post_csrf(false);', $block, 'the reset still needs the session token');

        foreach (['admin_panel_reset_redirect_url', 'admin_panel_reset_operator_url', 'admin_panel_reset_target'] as $name) {
            if (!function_exists($name)) {
                eval(self::functionSource($name));
            }
        }
        $done = admin_panel_reset_target(42, 'Regnskabet Test er nulstillet (3 posteringer slettet).', 'success', true);
        $refused = admin_panel_reset_target(42, 'Regnskab ikke fundet. Intet er nulstillet.', 'error', true);
        $this->assertStringStartsWith('operator_panel.php?regnskab_id=42&tab=indstillinger&', (string) $done, 'a reset from the operator panel goes back there');
        $this->assertStringStartsWith('operator_panel.php?regnskab_id=42&tab=indstillinger&', (string) $refused, 'and so does a refusal');
        $this->assertStringContainsString('mk=warn', (string) $refused);
    }

    public function test_an_account_that_does_not_exist_still_shows_the_note(): void
    {
        $source = self::source(self::OPERATOR_PANEL);
        $this->assertMatchesRegularExpression(
            "/if \(!\\\$reg\) \{\s*vr_open\([^;]*\);\s*vr_note\(\\\$notes, vr_flash_kind\(\)\);[^\n]*\n\s*vr_close\(\);/",
            $source,
            'the page for a missing account draws the note the redirect carried («Regnskab ikke fundet. Intet er nulstillet.»)'
        );
    }

    public function test_the_way_back_is_the_same_accounts_settings_tab_with_the_message(): void
    {
        if (!function_exists('admin_panel_reset_operator_url')) {
            eval(self::functionSource('admin_panel_reset_operator_url'));
        }

        $url = admin_panel_reset_operator_url('42 or 1=1', 'Regnskabet Test er nulstillet (3 posteringer slettet).', 'success');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('operator_panel.php', parse_url($url, PHP_URL_PATH));
        $this->assertSame('nulstil', parse_url($url, PHP_URL_FRAGMENT));
        $this->assertSame(['regnskab_id' => '42', 'tab' => 'indstillinger', 'msg' => ['Regnskabet Test er nulstillet (3 posteringer slettet).']], $query, 'the account id as a number, the Indstillinger tab and the message, nothing else');

        $url = admin_panel_reset_operator_url(42, 'Navnet passer ikke med regnskabets navn. Intet er nulstillet.', 'error');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('warn', $query['mk'] ?? null, 'a refusal is shown as a warning');
        $this->assertSame(['Navnet passer ikke med regnskabets navn. Intet er nulstillet.'], $query['msg']);
    }

    public function test_the_overview_no_longer_says_that_slet_regnskab_resets(): void
    {
        $source = self::source(self::OPERATOR_OVERVIEW);
        $this->assertStringNotContainsString('Slet eller nulstil et regnskab', $source);
        $this->assertMatchesRegularExpression("/'operator_slet\.php'\s*=> vr_t\('Slet et lukket regnskab\./", $source, 'the entry says it deletes a closed account');
    }
}
