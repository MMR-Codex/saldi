<?php
// tests/characterization/includes/RetValutadiffApostropheTest.test.php
//
// Kontokort > «Reguler valutadiff» (includes/ret_valutadiff.php): the exchange difference of an open item in a foreign
// currency is booked against the currency's difference account and the group's collective account, and an adjustment
// row is added to the customer's open items, with the item's own text and «(Valutadiff (DKK ...))» as its text.
//
// The text went into the inserts as it was, so an open item whose text holds an apostrophe («Faktura 7 O'Brien»)
// broke the SQL on OK: nothing was booked and the database error came instead.
//
// Pins: with an apostrophe in the item's text, OK books both postings and the adjustment row, with the text as written;
// a text without one is booked as before. The page runs in a child process (support/run_ret_valutadiff_page.php) on the
// test tenant with a made-up EUR customer.
//
// History:
// 20261225 CL/MMR SST-1334 Created.
// 20261225 CL/MMR SST-1334 Codex round 1: a booking date given in the address is used as given; a difference account that is not an account number books nothing.
// 20261225 CL/MMR SST-1334 Codex round 2: a difference account of 0 or all zeros, or a collective account of 0, books nothing and shows no confirmation.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class RetValutadiffApostropheTest extends CharacterizationTestCase
{
    private const DIFF_ACCOUNT = 79601;

    private static int $collective = 0;
    private static array $debtor = [];
    private static array $noCollective = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$collective = self::$fx->debtorCollectiveAccount();
        self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, box1, box2, box3, fiscal_year) VALUES ('Euro', 'VK', '91', 'EUR', '745', $1, $2)",
            [(string)self::DIFF_ACCOUNT, self::$regnaar]);
        self::rows("INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, regnskabsaar) VALUES ($1, 'Kursdifference', 'D', $2)",
            [self::DIFF_ACCOUNT, self::$regnaar]);
        // Currencies whose difference account is not an account number: text, 0 and all zeros.
        self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, box1, box2, box3, fiscal_year) VALUES
            ('Pund', 'VK', '92', 'GBP', '850', 'abc', $1), ('Svenske kroner', 'VK', '93', 'SEK', '65', '0', $1),
            ('Norske kroner', 'VK', '94', 'NOK', '60', '000', $1)", [self::$regnaar]);
        // A debtor group whose collective account is 0, and a customer in it.
        self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, box2, fiscal_year) VALUES ('Uden samlekonto', 'DG', '95', '0', $1)", [self::$regnaar]);
        self::$noCollective = self::$fx->debtor();
        self::rows("UPDATE adresser SET gruppe = 95 WHERE id = $1", [self::$noCollective['id']]);
        self::$debtor = self::$fx->debtor();
    }

    /** @return int the id of a new open EUR item of the test customer (or the given customer) with this text */
    private static function openItem(string $text, ?array $debtor = null): int
    {
        $debtor = $debtor ?? self::$debtor;
        $row = self::one("INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, kladde_id, refnr, valuta, valutakurs)
            VALUES ($1, $2, '7', 1000, $3, '0', CURRENT_DATE, 0, 0, 'EUR', 745) RETURNING id",
            [$debtor['id'], $debtor['kontonr'], $text]);
        return (int)$row['id'];
    }

    /** @return array{exit:int, stdout:string, stderr:string} */
    private function confirm(int $postId, string $diff, array $extra = [], string $mode = 'ok'): array
    {
        $query = http_build_query($extra + [
            'post_id' => $postId, 'valuta' => 'EUR', 'diff' => $diff, 'retur' => '../includes/kontokort.php',
            'dato_fra' => '', 'dato_til' => '', 'konto_fra' => '', 'konto_til' => '', 'layout' => '',
        ]);
        $run = self::runChild('run_ret_valutadiff_page.php', [CharacterizationEnv::sessionId(), $query, $mode]);
        // The page reads its optional request keys with if_isset() on the bare key (Undefined array key, as on
        // origin/master); any other diagnostic of the page fails the test.
        preg_match_all('/^chartest-diagnostic: (?!Undefined array key ").*ret_valutadiff\.php.*$/m', $run['stderr'], $m);
        $this->assertSame([], $m[0], 'no other PHP diagnostic from the page');
        return $run;
    }

    /** @return list<array<string, string>> the postings on the difference and collective account with this text */
    private static function postings(string $text): array
    {
        return self::rows("SELECT kontonr, coalesce(debet, 0) AS debet, coalesce(kredit, 0) AS kredit FROM transaktioner
            WHERE beskrivelse = $1 ORDER BY kontonr", [$text]);
    }

    public function testATextWithAnApostropheIsBookedOnOk(): void
    {
        $postId = self::openItem("Faktura 7 O'Brien");
        $run = $this->confirm($postId, '50');
        $text = "Faktura 7 O'Brien (Valutadiff (DKK 50,00))";
        $postings = self::postings($text);
        $this->assertCount(2, $postings, 'both postings are booked; stdout: ' . substr($run['stdout'], 0, 2000));
        $byAccount = [];
        foreach ($postings as $p) {
            $byAccount[(int)$p['kontonr']] = [(float)$p['debet'], (float)$p['kredit']];
        }
        $this->assertSame([0.0, 50.0], $byAccount[self::DIFF_ACCOUNT] ?? null, 'the difference account is credited');
        $this->assertSame([50.0, 0.0], $byAccount[self::$collective] ?? null, 'the collective account is debited');
        $adjustment = self::rows("SELECT amount, udlignet FROM openpost WHERE konto_id = $1 AND beskrivelse = $2", [self::$debtor['id'], $text]);
        $this->assertCount(1, $adjustment, 'the adjustment row is added to the open items');
        $this->assertEqualsWithDelta(50.0, (float)$adjustment[0]['amount'], 0.001);
    }

    public function testATextWithABackslashIsBookedAsWritten(): void
    {
        $postId = self::openItem('Faktura 15 C:\\mappe\\O\'Brien');
        $this->confirm($postId, '10');
        $text = 'Faktura 15 C:\\mappe\\O\'Brien (Valutadiff (DKK 10,00))';
        $this->assertCount(2, self::postings($text), 'both postings, the text as written');
        $this->assertCount(1, self::rows("SELECT id FROM openpost WHERE konto_id = $1 AND beskrivelse = $2", [self::$debtor['id'], $text]));
    }

    public function testATextWithoutAnApostropheIsBookedAsBefore(): void
    {
        $postId = self::openItem('Faktura 8');
        $this->confirm($postId, '-20');
        $text = 'Faktura 8 (Valutadiff (DKK -20,00))';
        $this->assertCount(2, self::postings($text));
        $this->assertCount(1, self::rows("SELECT id FROM openpost WHERE konto_id = $1 AND beskrivelse = $2", [self::$debtor['id'], $text]));
    }

    public function testAnExplicitBookingDateIsUsedAsGiven(): void
    {
        $postId = self::openItem('Faktura 9');
        $this->confirm($postId, '30', ['bfdate' => '2026-12-20']);
        $text = 'Faktura 9 (Valutadiff (DKK 30,00))';
        $dates = self::rows("SELECT DISTINCT transdate FROM transaktioner WHERE beskrivelse = $1", [$text]);
        $this->assertSame([['transdate' => '2026-12-20']], $dates, 'both postings on the date given');
        $this->assertCount(1, self::rows("SELECT id FROM openpost WHERE beskrivelse = $1 AND transdate = '2026-12-20' AND udlign_date = '2026-12-20'", [$text]));
    }

    public function testADifferenceAccountThatIsNotAnAccountNumberBooksNothing(): void
    {
        $postId = self::openItem('Faktura 10');
        $run = $this->confirm($postId, '40', ['valuta' => 'GBP']);
        $text = 'Faktura 10 (Valutadiff (DKK 40,00))';
        $this->assertCount(0, self::postings($text), 'nothing is booked');
        $this->assertCount(0, self::rows("SELECT id FROM openpost WHERE beskrivelse = $1", [$text]));
        $this->assertStringContainsString('Kontonummer for valutadifferencer ikke fundet', $run['stdout']);
    }

    /**
     * A difference account of 0 or all zeros, or a collective account of 0, is no account: the page says so, shows no
     * confirmation and books nothing, for both signs and also on the confirmation page itself.
     */
    public function testAnAccountOfZeroIsNoAccount(): void
    {
        $cases = [
            ['SEK', '25', 'Faktura 11', null, 'Kontonummer for valutadifferencer ikke fundet'],
            ['NOK', '-25', 'Faktura 12', null, 'Kontonummer for valutadifferencer ikke fundet'],
            ['EUR', '25', 'Faktura 13', 'noCollective', 'Samlekonto for kontoens gruppe ikke fundet'],
            ['EUR', '-25', 'Faktura 14', 'noCollective', 'Samlekonto for kontoens gruppe ikke fundet'],
        ];
        foreach ($cases as [$currency, $diff, $itemText, $who, $alert]) {
            $postId = self::openItem($itemText, $who ? self::$noCollective : null);
            foreach (['show', 'ok'] as $mode) {
                $run = $this->confirm($postId, $diff, ['valuta' => $currency], $mode);
                $this->assertStringContainsString($alert, $run['stdout'], "$itemText $mode");
                $this->assertStringNotContainsString('name="ret_valutadiff"', $run['stdout'], "$itemText $mode: no confirmation form");
            }
            $this->assertCount(0, self::rows("SELECT id FROM transaktioner WHERE beskrivelse LIKE $1", [$itemText . ' (Valutadiff%']), "$itemText: nothing booked");
            $this->assertCount(0, self::rows("SELECT id FROM openpost WHERE beskrivelse LIKE $1", [$itemText . ' (Valutadiff%']), "$itemText: no adjustment row");
        }
    }
}
