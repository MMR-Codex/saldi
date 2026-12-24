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
// no lookup and keeps the typed name; and the Opslag button's Tilbage saves the typed lines.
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

    /** @var list<int> The plain accounts the journal lines are credited to; the typed debit accounts. */
    private array $plain = [];

    /** @var list<array{id:string, box3:?string}> The users' menu settings (grupper USET box3) before the test; restored in tearDown(). */
    private array $menus = [];

    protected function setUp(): void
    {
        self::rows('DELETE FROM kontoplan WHERE kontonr IN ($1, $2) AND regnskabsaar = $3', [self::ACCOUNT_A, self::ACCOUNT_B, self::$regnaar]);
        foreach ([self::ACCOUNT_A => self::NAME . 'forbrug', self::ACCOUNT_B => self::NAME . 'afgift'] as $kontonr => $name) {
            self::rows(
                "INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, moms, lukket, primo, saldo, regnskabsaar, genvej)
                 VALUES ($1, $2, 'D', '', '', 0, 0, $3, '')",
                [$kontonr, $name, self::$regnaar]
            );
        }
        $this->plain = self::$fx->plainAccounts(4);
        $this->menus = self::rows("SELECT id, box3 FROM grupper WHERE art = 'USET'");
    }

    protected function tearDown(): void
    {
        foreach ($this->menus as $row) {
            self::rows('UPDATE grupper SET box3 = $1 WHERE id = $2', [$row['box3'], $row['id']]);
        }
        self::rows('DELETE FROM kontoplan WHERE kontonr IN ($1, $2) AND regnskabsaar = $3', [self::ACCOUNT_A, self::ACCOUNT_B, self::$regnaar]);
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

    /** The menu (grupper USET box3): 'T' top menu, 'S', or '' the classic one. */
    private function setMenu(string $menu): void
    {
        $this->assertNotSame([], $this->menus, 'the session user has its user settings row (grupper USET)');
        self::rows("UPDATE grupper SET box3 = $1 WHERE art = 'USET'", [$menu]);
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
}
