<?php
// tests/characterization/finans/KassekladdeFinanceLookupReturnTest.test.php
//
// SST-1212: account numbers typed on several journal lines (not saved yet) were lost after the Finansopslag page.
//
// Part of an account name typed in Debet or Kredit (e.g. «el») is looked up when the journal is saved (Enter or Gem).
// When more than one account matches, kontroller() opened Finansopslag in the middle of the save, before the lines
// after it were checked, and the way back (an account, or Tilbage) saved nothing: the lines typed without Gem were
// empty again, and the chosen account was not on the line either. Tilbage with the classic menu and menu S came back
// with only fokus and kladde_id, so the Opslag button lost the typed lines the same way.
//
// Pins: the save checks every line first and then opens Finansopslag for the line with the name; the account picked
// there and every typed line are saved; Tilbage saves the typed lines and leaves the searched field as it was saved;
// a second line with an ambiguous name gets its own Finansopslag right after the first; a line the save refuses opens
// no lookup and keeps the typed name; and the Opslag button's Tilbage saves the typed lines. A line marked "-" is deleted
// only when the last Finansopslag comes back (not while it is on screen, not when it is left, not on a refused save),
// and a name in Kredit is looked up also when Debet holds one. A EUR line's rate, too, is stored only when the last
// Finansopslag comes back, and texts with apostrophes come back from the Opslag button unchanged.
//
// Requires the docker-compose stack (or the local PostgreSQL the env points at) - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR Created (SST-1212).

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KassekladdeFinanceLookupReturnTest extends CharacterizationTestCase
{
    /** Two open finance accounts whose names both contain NAME, so typing it matches more than one account. */
    private const ACCOUNT_A = 991201;
    private const ACCOUNT_B = 991202;
    private const NAME = 'Sst1212 el';
    /** An open account whose name UNIQUE matches alone. */
    private const ACCOUNT_C = 991203;
    private const UNIQUE = 'Sst1212 enkelt';

    /** @var list<int> The plain accounts the journal lines are credited to; the typed debit accounts. */
    private array $plain = [];

    /** @var list<array{id:string, box3:?string}> The session user's menu setting (grupper USET box3) before setMenu(); restored in tearDown(). */
    private array $menus = [];

    protected function setUp(): void
    {
        self::rows('DELETE FROM kontoplan WHERE kontonr IN ($1, $2, $3) AND regnskabsaar = $4', [self::ACCOUNT_A, self::ACCOUNT_B, self::ACCOUNT_C, self::$regnaar]);
        foreach ([self::ACCOUNT_A => self::NAME . 'forbrug', self::ACCOUNT_B => self::NAME . 'afgift', self::ACCOUNT_C => self::UNIQUE . 'e konto'] as $kontonr => $name) {
            self::rows(
                "INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, moms, lukket, primo, saldo, regnskabsaar, genvej)
                 VALUES ($1, $2, 'D', '', '', 0, 0, $3, '')",
                [$kontonr, $name, self::$regnaar]
            );
        }
        $this->plain = self::$fx->plainAccounts(4);
        $this->menus = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->menus as $row) {
            self::rows('UPDATE grupper SET box3 = $1 WHERE id = $2', [$row['box3'], $row['id']]);
        }
        self::rows('DELETE FROM kontoplan WHERE kontonr IN ($1, $2, $3) AND regnskabsaar = $4', [self::ACCOUNT_A, self::ACCOUNT_B, self::ACCOUNT_C, self::$regnaar]);
    }

    /** An open journal with $count lines: Kredit filled in (the bank's control account), Debet empty, 100.00 each. */
    private function journal(int $count): int
    {
        $lines = [];
        for ($i = 1; $i <= $count; $i++) {
            $lines[] = ['bilag' => $i, 'amount' => 100.0, 'debet' => null, 'kredit' => $this->plain[0], 'tekst' => "SST-1212 line $i"];
        }
        $kladdeId = self::$fx->kladde($lines);
        self::rows("UPDATE kladdeliste SET bogfort = '-' WHERE id = $1", [$kladdeId]); // open, as kassekladde.php creates it
        return $kladdeId;
    }

    /**
     * The journal's lines by voucher number: [debit account, credit account].
     *
     * @return array<int, array{0:int, 1:int}>
     */
    private function lines(int $kladdeId): array
    {
        $lines = [];
        foreach (self::rows('SELECT bilag, debet, kredit FROM kassekladde WHERE kladde_id = $1 ORDER BY bilag, id', [$kladdeId]) as $r) {
            $lines[(int)$r['bilag']] = [(int)$r['debet'], (int)$r['kredit']];
        }
        return $lines;
    }

    /** @return array{0:string, 1:string} [html, stderr] of a GET of finans/kassekladde.php */
    private function get(string $query): array
    {
        $htmlFile = (string)tempnam(sys_get_temp_dir(), 'chartest-kk1212-');
        try {
            $res = self::runChild('run_kassekladde_page.php', [$query, CharacterizationEnv::sessionId(), $htmlFile]);
            $html = (string)file_get_contents($htmlFile);
        } finally {
            @unlink($htmlFile);
        }
        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page ran to its end.\nstderr: {$res['stderr']}");
        $this->assertFalse(str_contains($html, 'Uforudset h'), 'the page shows no database error');
        return [$html, (string)$res['stderr']];
    }

    /** @param array<string, string> $fields */
    private function post(array $fields): string
    {
        $htmlFile = (string)tempnam(sys_get_temp_dir(), 'chartest-kk1212-');
        try {
            $res = self::runChild('run_kassekladde_save_page.php', [http_build_query($fields), CharacterizationEnv::sessionId(), $htmlFile]);
            $html = (string)file_get_contents($htmlFile);
        } finally {
            @unlink($htmlFile);
        }
        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page ran to its end.\nstderr: {$res['stderr']}");
        $this->assertFalse(str_contains($html, 'Uforudset h'), 'the page shows no database error');
        return $html;
    }

    /**
     * The journal form's fields as a browser submits them (text and hidden inputs, checked boxes, selects, textareas).
     *
     * @return array<string, string>
     */
    private static function formFields(string $html): array
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        $xpath = new DOMXPath($doc);
        $form = null;
        foreach ($xpath->query('//form') as $candidate) {
            if ($xpath->query(".//input[@name='save']", $candidate)->length > 0) {
                $form = $candidate;
                break;
            }
        }
        if ($form === null) {
            throw new RuntimeException('the journal form (with Gem) was not found');
        }
        $fields = [];
        foreach ($xpath->query('.//input|.//select|.//textarea', $form) as $el) {
            $name = $el->getAttribute('name');
            if ($name === '') {
                continue;
            }
            $tag = strtolower($el->nodeName);
            $type = strtolower($el->getAttribute('type'));
            if ($tag === 'input') {
                if (in_array($type, ['submit', 'button', 'image', 'file', 'reset'], true)) {
                    continue;
                }
                if (in_array($type, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked')) {
                    continue;
                }
                $fields[$name] = $el->hasAttribute('value') ? $el->getAttribute('value') : (in_array($type, ['checkbox', 'radio'], true) ? 'on' : '');
            } elseif ($tag === 'select') {
                $value = null;
                foreach ($xpath->query('.//option', $el) as $opt) {
                    if ($value === null || $opt->hasAttribute('selected')) {
                        $value = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
                        if ($opt->hasAttribute('selected')) {
                            break;
                        }
                    }
                }
                $fields[$name] = (string)$value;
            } else {
                $fields[$name] = $el->textContent;
            }
        }
        return $fields;
    }

    /** The journal form's row number (debe<n>) of the line with voucher $bilag. */
    private static function rowOf(array $fields, int $bilag): int
    {
        foreach ($fields as $name => $value) {
            if (preg_match('/^bila(\d+)$/', $name, $m) && (int)$value === $bilag) {
                return (int)$m[1];
            }
        }
        throw new RuntimeException("no form row has voucher $bilag");
    }

    /** The open journal's form, with the voucher => debit account values typed in (not saved). */
    private function typedForm(int $kladdeId, array $debitByBilag): array
    {
        [$html] = $this->get("kladde_id=$kladdeId");
        $fields = self::formFields($html);
        foreach ($debitByBilag as $bilag => $debit) {
            $fields['debe' . self::rowOf($fields, $bilag)] = (string)$debit;
        }
        return $fields;
    }

    private static function isFinanceLookup(string $html): bool
    {
        return str_contains($html, 'Finansopslag') && str_contains($html, 'debet=' . self::ACCOUNT_A);
    }

    /** The query string of the Finansopslag link that puts $kontonr in Debet. */
    private static function accountLink(string $html, int $kontonr): string
    {
        if (!preg_match("/href='kassekladde\\.php\\?([^']*&debet=$kontonr&[^']*)'/", $html, $m)) {
            throw new RuntimeException("Finansopslag has no link for account $kontonr");
        }
        return html_entity_decode($m[1], ENT_QUOTES);
    }

    /** The query string of the Finansopslag link that puts $kontonr in Kredit. */
    private static function creditLink(string $html, int $kontonr): string
    {
        if (!preg_match("/href='kassekladde\\.php\\?([^']*&kredit=$kontonr&[^']*)'/", $html, $m)) {
            throw new RuntimeException("Finansopslag has no Kredit link for account $kontonr");
        }
        return html_entity_decode($m[1], ENT_QUOTES);
    }

    /** The query string of Finansopslag's Tilbage link (accesskey L). */
    private static function backLink(string $html): string
    {
        if (!preg_match("/href='kassekladde\\.php\\?([^']*)'[^>]*accesskey=L/", $html, $m)) {
            throw new RuntimeException('Finansopslag has no Tilbage link');
        }
        return html_entity_decode($m[1], ENT_QUOTES);
    }

    public function test_an_account_picked_in_finansopslag_saves_it_and_the_typed_lines(): void
    {
        $kladdeId = $this->journal(3);
        $fields = $this->typedForm($kladdeId, [1 => $this->plain[1], 2 => $this->plain[2], 3 => self::NAME]);
        $fields['fokus'] = 'debe' . self::rowOf($fields, 3);
        $fields['save'] = 'Gem';

        $lookup = $this->post($fields);
        $this->assertTrue(self::isFinanceLookup($lookup), 'the name matches two accounts: Finansopslag opens');

        $this->get(self::accountLink($lookup, self::ACCOUNT_B));

        $this->assertSame(
            [1 => [$this->plain[1], $this->plain[0]], 2 => [$this->plain[2], $this->plain[0]], 3 => [self::ACCOUNT_B, $this->plain[0]]],
            $this->lines($kladdeId),
            'the typed accounts are saved, and the account picked in Finansopslag is on the line'
        );
    }

    /**
     * The session user's menu (grupper USET box3): 'T' top menu, 'S', or '' the classic one. includes/online.php creates the
     * user's settings row on the first page of a fresh tenant, so a journal page is opened first; the row belongs to the
     * user's brugere.id, or to -1 for a session online.php treats as an auditor's.
     */
    private function setMenu(string $menu): void
    {
        $this->get('kladde_id=' . $this->journal(1));
        $kodenr = ['-1'];
        $user = self::one("SELECT id FROM brugere WHERE brugernavn = 'chartest'");
        if ($user !== null) {
            $kodenr[] = (string)$user['id'];
        }
        $this->menus = self::rows("SELECT id, box3 FROM grupper WHERE art = 'USET' AND kodenr = ANY($1::integer[])", ['{' . implode(',', $kodenr) . '}']);
        $this->assertNotSame([], $this->menus, 'the session user has its user settings row (grupper USET)');
        foreach ($this->menus as $row) {
            self::rows('UPDATE grupper SET box3 = $1 WHERE id = $2', [$menu, $row['id']]);
        }
    }

    /** @return array<string, array{0:string}> */
    public static function menus(): array
    {
        return ['top menu' => ['T'], 'menu S' => ['S'], 'classic menu' => ['']];
    }

    #[DataProvider('menus')]
    public function test_tilbage_from_finansopslag_saves_the_typed_lines_and_keeps_the_saved_account(string $menu): void
    {
        $this->setMenu($menu);
        $kladdeId = $this->journal(3);
        self::rows('UPDATE kassekladde SET debet = $1 WHERE kladde_id = $2 AND bilag = 3', [$this->plain[3], $kladdeId]);
        $fields = $this->typedForm($kladdeId, [1 => $this->plain[1], 2 => $this->plain[2], 3 => self::NAME]);
        $fields['fokus'] = 'debe' . self::rowOf($fields, 3);
        $fields['save'] = 'Gem';

        $lookup = $this->post($fields);
        $this->assertTrue(self::isFinanceLookup($lookup), 'Finansopslag opens');

        $this->get(self::backLink($lookup));

        $this->assertSame(
            [1 => [$this->plain[1], $this->plain[0]], 2 => [$this->plain[2], $this->plain[0]], 3 => [$this->plain[3], $this->plain[0]]],
            $this->lines($kladdeId),
            'Tilbage saves the typed accounts, and the line searched on keeps the account it was saved with'
        );
    }

    public function test_a_second_name_gets_its_own_finansopslag_before_the_lines_are_saved(): void
    {
        $kladdeId = $this->journal(4);
        $fields = $this->typedForm($kladdeId, [1 => $this->plain[1], 2 => self::NAME, 3 => $this->plain[2], 4 => strtoupper(self::NAME)]);
        $fields['fokus'] = 'debe' . self::rowOf($fields, 4);
        $fields['save'] = 'Gem';

        $first = $this->post($fields);
        $this->assertTrue(self::isFinanceLookup($first), 'Finansopslag opens for the first name');
        $this->assertStringContainsString('fokus=debe' . self::rowOf($fields, 2) . '&', $first, 'for voucher 2, the first line with a name');

        [$second] = $this->get(self::accountLink($first, self::ACCOUNT_A));
        $this->assertTrue(self::isFinanceLookup($second), 'back from it, Finansopslag opens for the second name');
        $this->assertStringContainsString('fokus=debe' . self::rowOf($fields, 4) . '&', $second, 'for voucher 4');
        $this->assertSame(0, $this->lines($kladdeId)[1][0], 'nothing is saved while a name waits for its account');

        $this->get(self::accountLink($second, self::ACCOUNT_B));

        $this->assertSame(
            [
                1 => [$this->plain[1], $this->plain[0]],
                2 => [self::ACCOUNT_A, $this->plain[0]],
                3 => [$this->plain[2], $this->plain[0]],
                4 => [self::ACCOUNT_B, $this->plain[0]],
            ],
            $this->lines($kladdeId),
            'both picked accounts and the typed ones are saved'
        );
    }

    public function test_a_refused_save_opens_no_finansopslag_and_shows_the_name_as_typed(): void
    {
        $kladdeId = $this->journal(3);
        $fields = $this->typedForm($kladdeId, [1 => self::NAME, 2 => $this->plain[1], 3 => 99999991]);
        $fields['fokus'] = 'debe' . self::rowOf($fields, 1);
        $fields['save'] = 'Gem';

        $page = $this->post($fields);

        $this->assertFalse(self::isFinanceLookup($page), 'voucher 3 has an account that does not exist: the save is refused, no Finansopslag');
        $this->assertStringContainsString('99999991', $page, 'the refused line is shown');
        $shown = self::formFields($page);
        $this->assertSame(self::NAME, $shown['debe' . self::rowOf($shown, 1)] ?? null, 'the name is shown as typed, not the saved account');
        $this->assertSame([1 => [0, $this->plain[0]], 2 => [0, $this->plain[0]], 3 => [0, $this->plain[0]]], $this->lines($kladdeId), 'nothing is saved');
    }

    #[DataProvider('menus')]
    public function test_tilbage_from_the_opslag_button_saves_the_typed_lines(string $menu): void
    {
        $this->setMenu($menu);
        $kladdeId = $this->journal(3);
        $fields = $this->typedForm($kladdeId, [1 => $this->plain[1], 2 => $this->plain[2]]);
        $fields['fokus'] = 'debe' . self::rowOf($fields, 3);
        $fields['lookup'] = 'Opslag';

        $lookup = $this->post($fields);
        $this->assertStringContainsString('Finansopslag', $lookup, 'Opslag in an empty Debet opens Finansopslag');

        $this->get(self::backLink($lookup));

        $this->assertSame(
            [1 => [$this->plain[1], $this->plain[0]], 2 => [$this->plain[2], $this->plain[0]], 3 => [0, $this->plain[0]]],
            $this->lines($kladdeId),
            'Tilbage saves the typed accounts with every menu'
        );
    }

    /** The form for the line deletion cases: a name on voucher 1, voucher 2 marked "-", $debit4 on voucher 4. */
    private function deletionForm(int $kladdeId, string $debit4): array
    {
        $fields = $this->typedForm($kladdeId, [1 => self::NAME, 3 => $this->plain[1], 4 => $debit4]);
        $fields['bila' . self::rowOf($fields, 2)] = '-';
        $fields['fokus'] = 'debe' . self::rowOf($fields, 1);
        $fields['save'] = 'Gem';
        return $fields;
    }

    public function test_a_line_marked_for_deletion_is_deleted_only_when_the_last_finansopslag_comes_back(): void
    {
        $kladdeId = $this->journal(4);
        $untouched = [1 => [0, $this->plain[0]], 2 => [0, $this->plain[0]], 3 => [0, $this->plain[0]], 4 => [0, $this->plain[0]]];

        $lookup = $this->post($this->deletionForm($kladdeId, (string)$this->plain[2]));
        $this->assertTrue(self::isFinanceLookup($lookup), 'Finansopslag opens for the name on voucher 1');
        $this->assertSame($untouched, $this->lines($kladdeId), 'while it is on screen, voucher 2 is still there and nothing is saved');

        $this->get("kladde_id=$kladdeId");
        $this->assertSame($untouched, $this->lines($kladdeId), 'the lookup left by opening the journal again: nothing is deleted or saved');

        $lookup = $this->post($this->deletionForm($kladdeId, (string)$this->plain[2]));
        $this->assertTrue(self::isFinanceLookup($lookup), 'Finansopslag opens again');
        $this->get(self::accountLink($lookup, self::ACCOUNT_A));
        $this->assertSame(
            [1 => [self::ACCOUNT_A, $this->plain[0]], 3 => [$this->plain[1], $this->plain[0]], 4 => [$this->plain[2], $this->plain[0]]],
            $this->lines($kladdeId),
            'back with an account: voucher 2 is deleted and the other lines are saved'
        );
    }

    public function test_a_refused_save_with_a_name_deletes_no_line(): void
    {
        $kladdeId = $this->journal(4);

        $page = $this->post($this->deletionForm($kladdeId, '99999991'));

        $this->assertFalse(self::isFinanceLookup($page), 'voucher 4 has an account that does not exist: no Finansopslag');
        $this->assertSame(
            [1 => [0, $this->plain[0]], 2 => [0, $this->plain[0]], 3 => [0, $this->plain[0]], 4 => [0, $this->plain[0]]],
            $this->lines($kladdeId),
            'the refused save deletes no line'
        );
    }

    public function test_a_name_in_kredit_is_looked_up_also_when_debet_holds_a_name(): void
    {
        $kladdeId = $this->journal(4);
        $fields = $this->typedForm($kladdeId, [1 => $this->plain[1], 4 => self::NAME]);
        $row = self::rowOf($fields, 4);
        $fields['kred' . $row] = self::UNIQUE;
        $fields['fokus'] = 'debe' . $row;
        $fields['save'] = 'Gem';

        $lookup = $this->post($fields);
        $this->assertTrue(self::isFinanceLookup($lookup), 'the Debet name matches two accounts: Finansopslag opens');
        $this->get(self::accountLink($lookup, self::ACCOUNT_B));

        $lines = $this->lines($kladdeId);
        $this->assertSame([$this->plain[1], $this->plain[0]], $lines[1], 'the typed account is saved');
        $this->assertSame([self::ACCOUNT_B, self::ACCOUNT_C], $lines[4], 'Debet gets the picked account and Kredit the one account its name matches');
    }

    public function test_names_in_debet_and_kredit_of_one_line_get_a_finansopslag_each(): void
    {
        $kladdeId = $this->journal(3);
        $fields = $this->typedForm($kladdeId, [1 => $this->plain[1], 3 => self::NAME]);
        $row = self::rowOf($fields, 3);
        $fields['kred' . $row] = strtoupper(self::NAME);
        $fields['fokus'] = 'debe' . $row;
        $fields['save'] = 'Gem';

        $first = $this->post($fields);
        $this->assertStringContainsString("fokus=debe$row&", $first, 'Finansopslag opens for Debet first');

        [$second] = $this->get(self::accountLink($first, self::ACCOUNT_A));
        $this->assertStringContainsString("fokus=kred$row&", $second, 'then for Kredit of the same line');
        $this->assertStringContainsString('&debet=' . self::ACCOUNT_A . '&', $second, 'carrying the Debet account picked first');

        $this->get(self::creditLink($second, self::ACCOUNT_B));

        $lines = $this->lines($kladdeId);
        $this->assertSame([$this->plain[1], $this->plain[0]], $lines[1], 'the typed account is saved');
        $this->assertSame([self::ACCOUNT_A, self::ACCOUNT_B], $lines[3], 'both picked accounts are on the line');
    }

    public function test_a_line_rate_is_stored_only_when_the_last_finansopslag_comes_back(): void
    {
        // EUR at 746 from the start of the year; voucher 2 is a EUR line saved with an old rate of 700.
        $existing = self::one("SELECT kodenr FROM grupper WHERE art = 'VK' AND box1 = 'EUR'");
        $code = $existing !== null ? (int)$existing['kodenr'] : (int)self::one("SELECT COALESCE(MAX(kodenr), 0) + 1 AS kodenr FROM grupper WHERE art = 'VK'")['kodenr'];
        if ($existing === null) {
            self::rows(
                "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, fiscal_year) VALUES ('Euro', 'V', $1, 'VK', 'EUR', '', $2, $3)",
                [$code, (string)$this->plain[3], self::$regnaar]
            );
        }
        self::rows('DELETE FROM valuta WHERE gruppe = $1', [(string)$code]);
        self::rows('INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, $2, 746)', [(string)$code, date('Y') . '-01-01']);
        $kladdeId = $this->journal(3);
        self::rows('UPDATE kassekladde SET valuta = $1, valutakurs = 700 WHERE kladde_id = $2 AND bilag = 2', [$code, $kladdeId]);
        $rate = fn(): float => (float)self::one('SELECT valutakurs FROM kassekladde WHERE kladde_id = $1 AND bilag = 2', [$kladdeId])['valutakurs'];

        try {
            $fields = $this->typedForm($kladdeId, [1 => self::NAME, 2 => self::NAME, 3 => self::NAME]);
            $this->assertSame('EUR', $fields['valu' . self::rowOf($fields, 2)] ?? null, 'voucher 2 is shown as a EUR line');
            $fields['fokus'] = 'debe' . self::rowOf($fields, 1);
            $fields['save'] = 'Gem';

            $first = $this->post($fields);
            $this->assertTrue(self::isFinanceLookup($first), 'Finansopslag opens for voucher 1');
            $this->assertSame(700.0, $rate(), 'the EUR line keeps its rate while Finansopslag is on screen');
            [$second] = $this->get(self::accountLink($first, self::ACCOUNT_A));
            [$third] = $this->get(self::accountLink($second, self::ACCOUNT_B));
            $this->assertTrue(self::isFinanceLookup($third), 'the third Finansopslag opens');
            $this->assertSame(700.0, $rate(), 'back from the EUR line\'s own Finansopslag, the rate still waits for the last one');

            $this->get("kladde_id=$kladdeId");
            $this->assertSame(700.0, $rate(), 'the lookup left: the rate is not changed');
            $this->assertSame(0, $this->lines($kladdeId)[2][0], 'and nothing is saved');

            $fields = $this->typedForm($kladdeId, [1 => self::NAME, 2 => self::NAME, 3 => self::NAME]);
            $fields['fokus'] = 'debe' . self::rowOf($fields, 1);
            $fields['save'] = 'Gem';
            $first = $this->post($fields);
            [$second] = $this->get(self::accountLink($first, self::ACCOUNT_A));
            [$third] = $this->get(self::accountLink($second, self::ACCOUNT_B));
            $this->get(self::accountLink($third, self::ACCOUNT_A));
            $this->assertSame(746.0, $rate(), 'back from the last Finansopslag, the EUR line gets the rate of its date');
            $this->assertSame([1 => self::ACCOUNT_A, 2 => self::ACCOUNT_B, 3 => self::ACCOUNT_A], array_map(fn($l) => $l[0], $this->lines($kladdeId)), 'and the picked accounts are saved');
        } finally {
            self::rows('DELETE FROM valuta WHERE gruppe = $1', [(string)$code]);
            if ($existing === null) {
                self::rows("DELETE FROM grupper WHERE art = 'VK' AND kodenr = $1", [$code]);
            }
        }
    }

    /**
     * @return array<int, array{0:string, 1:string}> voucher => [Bilagstekst, Fakturanr.] as saved
     */
    private function texts(int $kladdeId): array
    {
        $texts = [];
        foreach (self::rows('SELECT bilag, beskrivelse, faktura FROM kassekladde WHERE kladde_id = $1 ORDER BY bilag', [$kladdeId]) as $r) {
            $texts[(int)$r['bilag']] = [(string)$r['beskrivelse'], (string)$r['faktura']];
        }
        return $texts;
    }

    #[DataProvider('menus')]
    public function test_texts_with_apostrophes_come_back_from_the_opslag_button_unchanged(string $menu): void
    {
        $this->setMenu($menu);
        $kladdeId = $this->journal(4);
        // Saved texts with one apostrophe and a genuine pair
        $saved = ["O'Brien ''& Søns", "INV'42''"];
        self::rows('UPDATE kassekladde SET beskrivelse = $1, faktura = $2 WHERE kladde_id = $3 AND bilag = 4', [$saved[0], $saved[1], $kladdeId]);

        // Nothing edited: Opslag in voucher 4's empty Debet, then Tilbage
        $fields = $this->typedForm($kladdeId, []);
        $row4 = self::rowOf($fields, 4);
        $this->assertSame($saved, [$fields['besk' . $row4] ?? null, $fields['fakt' . $row4] ?? null], 'the reopened form shows the saved texts as stored');
        $fields['fokus'] = 'debe' . $row4;
        $fields['lookup'] = 'Opslag';
        $this->get(self::backLink($this->post($fields)));
        $this->assertSame($saved, $this->texts($kladdeId)[4], 'Tilbage leaves the saved texts as they were');

        // New texts with an apostrophe and a genuine pair typed on voucher 3, then an account picked for voucher 4
        $fields = $this->typedForm($kladdeId, []);
        $row3 = self::rowOf($fields, 3);
        $fields['besk' . $row3] = "Kunde's \"gave\" ''x''";
        $fields['fakt' . $row3] = "F'1''2";
        $fields['fokus'] = 'debe' . self::rowOf($fields, 4);
        $fields['lookup'] = 'Opslag';
        $this->get(self::accountLink($this->post($fields), self::ACCOUNT_A));

        $texts = $this->texts($kladdeId);
        $this->assertSame(["Kunde's \"gave\" ''x''", "F'1''2"], $texts[3], 'the typed texts are saved exactly as typed');
        $this->assertSame($saved, $texts[4], 'the line the account was picked for keeps its texts');
        $this->assertSame(self::ACCOUNT_A, $this->lines($kladdeId)[4][0], 'and gets the account');

        // Reopened, both lines show what is stored, and a plain Gem keeps it
        $fields = $this->typedForm($kladdeId, []);
        $this->assertSame($saved, [$fields['besk' . self::rowOf($fields, 4)] ?? null, $fields['fakt' . self::rowOf($fields, 4)] ?? null], 'voucher 4 is shown as stored');
        $fields['save'] = 'Gem';
        $this->post($fields);
        $texts = $this->texts($kladdeId);
        $this->assertSame(["Kunde's \"gave\" ''x''", "F'1''2"], $texts[3], 'a plain Gem keeps voucher 3 as stored');
        $this->assertSame($saved, $texts[4], 'and voucher 4');
    }
}
