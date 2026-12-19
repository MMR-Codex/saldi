<?php
// tests/characterization/admin/OperatorPanelLedgerResetFlowTest.test.php
//
// SST-1181: «Nulstil regnskab» from the operator panel (Administrationspanelet), run through the real pages.
//
// The operator panel's Indstillinger tab posts the reset to admin/admin_panel.php (action reset_ledger,
// return_to=operator_panel). admin_panel.php runs the same reset as its own card and sends the browser back to the
// operator panel's tab with the message in the address. The address cannot be read from a CLI child (header() keeps
// nothing there), so each test posts the reset, checks that the page answered with no HTML of its own (it redirected
// and exited) and what happened to the ledger, and then opens the operator panel with the address
// admin_panel_reset_operator_url() builds for that answer, as the browser would after the 303.
//
// 1. The tab shows the form for the class tenant.
// 2. An account that does not exist: nothing is reset, and the operator panel shows «Regnskab ikke fundet. Intet er
//    nulstillet.» (before the fix the missing-account page dropped the note).
// 3. The wrong name: nothing is reset, the tab shows the warning and the form again.
// 4. No session token: refused with 403, nothing is reset.
// 5. The right name, keeping debitors: the postings are gone, the debitor and its PBS flag stay, the tab says so.
//
// The admin panel runs in the master database, so the test adds its own master user with the admin flag and an
// `online` row for it, and the session's CSRF token in the session file. tearDown() removes all three. The ledger is
// the class's own tenant (made-up data), released by TestDatabase. The operator panel needs its master tables
// (index/install.php creates them on a new install).
//
// Requires the docker-compose stack (or SALDI_CHAR_* for a host install) - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR Created (SST-1181).
// 20261219 CL/MMR Codex round 2: the session file is removed without hiding a failure, after the master rows.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../../TestCredentials.php';

final class OperatorPanelLedgerResetFlowTest extends CharacterizationTestCase
{
    private string $sessionId = '';
    private string $user = '';
    private string $token = '';
    private ?int $userId = null;
    private int $tenantId = 0;
    private string $tenantName = '';

    protected function setUp(): void
    {
        $hex = bin2hex(random_bytes(11));
        $this->sessionId = 'sst1181' . $hex;
        $this->user = 'sst1181_' . $hex;
        $this->token = bin2hex(random_bytes(32));
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            $ready = CharacterizationEnv::one($master, "SELECT var_value FROM settings WHERE var_grp = 'system' AND var_name = 'operator_panel_schema'");
            $this->assertNotNull($ready, 'the test master has the operator panel tables (index/install.php creates them)');
            $this->userId = (int) CharacterizationEnv::one(
                $master,
                "INSERT INTO brugere (brugernavn, kode, rettigheder) VALUES ($1, $2, 'on,on,on,*') RETURNING id",
                [$this->user, md5(TestCredentials::password('operator_panel_reset'))]
            )['id'];
            CharacterizationEnv::rows(
                $master,
                'INSERT INTO online (session_id, brugernavn, db, dbuser, rettigheder, regnskabsaar, logtime, language_id)
                 VALUES ($1, $2, $3, $4, $5, 0, $6, 0)',
                [$this->sessionId, $this->user, CharacterizationEnv::masterDb(), CharacterizationEnv::pgUser(), '', (string) time()]
            );
            $tenant = CharacterizationEnv::one($master, 'SELECT id, regnskab FROM regnskab WHERE db = $1', [CharacterizationEnv::testDb()]);
            $this->assertNotNull($tenant, 'the class tenant has a regnskab row');
            $this->tenantId = (int) $tenant['id'];
            $this->tenantName = trim((string) $tenant['regnskab']);
        } finally {
            pg_close($master);
        }
        // The token admin_panel.php checks (perm_require_post_csrf()), in the session file the runner's page opens.
        file_put_contents($this->sessionFile(), 'csrf_token|' . serialize($this->token));

        CharacterizationEnv::rows(self::$tenant, 'DELETE FROM transaktioner');
        CharacterizationEnv::rows(self::$tenant, "DELETE FROM adresser WHERE art IS NULL OR art != 'S'");
        CharacterizationEnv::rows(self::$tenant, "INSERT INTO adresser (firmanavn, kontonr, art, pbs, pbs_nr) VALUES ('Testkunde Alfa', '1000', 'D', 'on', '12345')");
        CharacterizationEnv::rows(
            self::$tenant,
            "INSERT INTO transaktioner (kontonr, bilag, transdate, beskrivelse, debet, kredit, logdate) VALUES
             (1010, 1, '2026-01-05', 'Testpost', 100, 0, '2026-01-05'), (5820, 1, '2026-01-05', 'Testpost', 0, 100, '2026-01-05')"
        );
    }

    protected function tearDown(): void
    {
        try {
            $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
            try {
                CharacterizationEnv::rows($master, 'DELETE FROM online WHERE session_id = $1', [$this->sessionId]);
                if ($this->userId !== null) {
                    CharacterizationEnv::rows($master, 'DELETE FROM brugere WHERE id = $1 AND brugernavn = $2', [$this->userId, $this->user]);
                }
            } finally {
                pg_close($master);
            }
        } finally {
            // After the rows, so they go even when the file cannot. A file that is already gone is fine; one that
            // cannot be removed fails the test (and PHP's own warning is reported, not hidden).
            $file = $this->sessionFile();
            if (file_exists($file)) {
                $this->assertTrue(unlink($file), "the test session file $file could not be removed");
            }
        }
    }

    private function sessionFile(): string
    {
        return rtrim(sys_get_temp_dir(), '/') . '/sess_' . $this->sessionId;
    }

    /** @return array{status:int, html:string, warnings:list<string>} */
    private function page(string $page, string $query, string $body = ''): array
    {
        return $this->runChildJson('run_admin_page.php', [$page, $query, $body, $this->sessionId]);
    }

    /** @return array{status:int, html:string, warnings:list<string>} The admin panel's answer to a reset post from the operator panel. */
    private function postReset(int $id, string $name, bool $withToken = true): array
    {
        $fields = ['action' => 'reset_ledger', 'regnskab_id' => $id, 'return_to' => 'operator_panel', 'keep_accounts' => '1', 'confirm_name' => $name];
        if ($withToken) {
            $fields['csrf_token'] = $this->token;
        }
        return $this->page('admin_panel.php', 'regnskab_id=' . $id, http_build_query($fields));
    }

    /** The operator panel at the address admin_panel_reset_operator_url() builds for this answer (the 303's Location). */
    private function follow(int $id, string $message, bool $warn): array
    {
        $query = ['regnskab_id' => $id, 'tab' => 'indstillinger', 'msg' => [$message]] + ($warn ? ['mk' => 'warn'] : []);
        return $this->page('operator_panel.php', http_build_query($query));
    }

    /**
     * The admin panel answered with its redirect and exit: none of its own page (its cards, its message box) was drawn.
     * The page header that includes/online.php buffered before the reset is still in the CLI output; a browser that
     * follows the 303 never shows it.
     */
    private function assertRedirectedWithoutDrawing(array $post): void
    {
        $this->assertSame(303, $post['status'], 'a 303, so the browser goes on with a GET');
        $this->assertStringNotContainsString('class="card-header"', $post['html'], 'the classic page was not drawn');
        $this->assertStringNotContainsString('Intet er nulstillet', $post['html'], 'the message goes to the operator panel, not into this page');
        $this->assertStringNotContainsString('er nulstillet (', $post['html'], 'the message goes to the operator panel, not into this page');
    }

    private function postings(): int
    {
        return (int) CharacterizationEnv::one(self::$tenant, 'SELECT count(*) AS n FROM transaktioner')['n'];
    }

    /** Warnings raised on the lines this change touches (the pages' older warnings are not this test's business). */
    private static function ownWarnings(array $res): array
    {
        return array_values(array_filter($res['warnings'], static fn(string $w): bool => str_contains($w, 'return_to') || str_contains($w, 'csrf_token') || str_contains($w, 'rsName')));
    }

    public function test_the_settings_tab_shows_the_reset_form_for_the_account(): void
    {
        $res = $this->page('operator_panel.php', 'regnskab_id=' . $this->tenantId . '&tab=indstillinger');

        $this->assertSame(200, $res['status'], $res['html']);
        $this->assertStringContainsString('id="nulstil"', $res['html'], 'the tab has the reset section');
        $this->assertStringContainsString('action="admin_panel.php?regnskab_id=' . $this->tenantId . '"', $res['html']);
        $this->assertStringContainsString('name="return_to" value="operator_panel"', $res['html']);
        $this->assertStringContainsString('name="csrf_token" value="' . $this->token . '"', $res['html'], 'the token from the session, which admin_panel.php checks');
        $this->assertStringContainsString(htmlspecialchars($this->tenantName), $res['html']);
        $this->assertSame([], self::ownWarnings($res));
    }

    public function test_an_account_that_does_not_exist_is_not_reset_and_the_panel_says_so(): void
    {
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            $missing = (int) CharacterizationEnv::one($master, 'SELECT COALESCE(MAX(id), 0) + 100000 AS id FROM regnskab')['id'];
        } finally {
            pg_close($master);
        }

        $post = $this->postReset($missing, 'Hvad som helst');
        $this->assertRedirectedWithoutDrawing($post);
        $this->assertSame([], self::ownWarnings($post));
        $this->assertSame(2, $this->postings(), 'nothing was reset');

        $res = $this->follow($missing, 'Regnskab ikke fundet. Intet er nulstillet.', true);
        $this->assertSame(200, $res['status']);
        $this->assertStringContainsString('Regnskabet findes ikke', $res['html']);
        $this->assertStringContainsString('vr-note vr-note-warn', $res['html']);
        $this->assertStringContainsString('Regnskab ikke fundet. Intet er nulstillet.', $res['html'], 'the refusal is shown, not dropped');
    }

    public function test_the_wrong_name_resets_nothing_and_the_tab_shows_the_warning(): void
    {
        $post = $this->postReset($this->tenantId, 'Forkert navn');
        $this->assertRedirectedWithoutDrawing($post);
        $this->assertSame(2, $this->postings(), 'nothing was reset');

        $res = $this->follow($this->tenantId, 'Navnet passer ikke med regnskabets navn. Intet er nulstillet.', true);
        $this->assertStringContainsString('vr-note vr-note-warn', $res['html']);
        $this->assertStringContainsString('Navnet passer ikke med regnskabets navn. Intet er nulstillet.', $res['html']);
        $this->assertStringContainsString('id="nulstil"', $res['html'], 'the form is there to try again');
    }

    public function test_a_post_without_the_session_token_is_refused(): void
    {
        $post = $this->postReset($this->tenantId, $this->tenantName, false);
        $this->assertSame(403, $post['status']);
        $this->assertSame(2, $this->postings(), 'nothing was reset');
    }

    public function test_the_right_name_resets_the_account_and_the_tab_says_so(): void
    {
        $post = $this->postReset($this->tenantId, $this->tenantName);
        $this->assertRedirectedWithoutDrawing($post);
        $this->assertSame([], self::ownWarnings($post));
        $this->assertSame(0, $this->postings(), 'the postings are gone');
        $debitor = CharacterizationEnv::one(self::$tenant, "SELECT pbs, pbs_nr FROM adresser WHERE art = 'D' AND kontonr = '1000'");
        $this->assertSame(['pbs' => 'on', 'pbs_nr' => '12345'], $debitor, 'the debitor is kept with its PBS flag and agreement number');

        $res = $this->follow($this->tenantId, 'Regnskabet ' . $this->tenantName . ' er nulstillet (2 posteringer slettet).', false);
        $this->assertStringContainsString('vr-note vr-note-ok', $res['html']);
        $this->assertStringContainsString(htmlspecialchars('Regnskabet ' . $this->tenantName . ' er nulstillet (2 posteringer slettet).'), $res['html']);
    }
}
