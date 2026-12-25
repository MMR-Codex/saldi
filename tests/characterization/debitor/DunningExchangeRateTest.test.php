<?php
// tests/characterization/debitor/DunningExchangeRateTest.test.php
//
// A dunning for a debtor whose group is in a foreign currency (grupper art 'DG',
// box3) is written in that currency, at the rate of the dunning date
// (debitor/ny_rykker.php). The rate lookup had no "desc" on its date order, so
// it took the oldest rate on file instead of the newest one up to the dunning
// date, and its "::INT" cast is PostgreSQL-only syntax that MySQL and MariaDB
// reject.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1275 Created.
// 20261225 CL/MMR SST-1289 No rate on or before the dunning date: the account gets no dunning, and does not take the previous account's rate.
// 20261225 CL/MMR SST-1289 The automatic run leaves a standing R1/R2 without a rate as it is, and escalates it once the rate is there (Codex round 1).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/AppTimezone.php';

final class DunningExchangeRateTest extends CharacterizationTestCase
{
    use AppTimezone;

    private const FFDAGE1 = 8;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::useAppTimezone();
    }

    public static function tearDownAfterClass(): void
    {
        self::restoreTimezone();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        self::rows("DELETE FROM ordrelinjer WHERE ordre_id IN (SELECT id FROM ordrer WHERE art LIKE 'R%')");
        self::rows("DELETE FROM ordrer WHERE art LIKE 'R%'");
        self::rows('DELETE FROM openpost');
        // Each test defines its own currencies: a rate left by an earlier test would count for the same code.
        self::rows("DELETE FROM valuta WHERE gruppe IN (SELECT kodenr::int FROM grupper WHERE art = 'VK' AND box1 IN ('EUR', 'USD', 'SEK'))");
        self::rows("DELETE FROM grupper WHERE art = 'VK' AND box1 IN ('EUR', 'USD', 'SEK')");
        self::$fx->dunningConfig(self::FFDAGE1, 10, 14);
    }

    /**
     * A currency (grupper art 'VK') with its rates, given as days back => rate.
     *
     * @param array<int, float> $rates
     */
    private static function currency(string $code, array $rates): void
    {
        $vk = (int)self::one("SELECT COALESCE(max(kodenr), 0) + 1 AS kodenr FROM grupper WHERE art = 'VK'")['kodenr'];
        self::rows("INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, fiscal_year) VALUES ($1, '', $2, 'VK', $1, '', $3)",
            [$code, $vk, self::$regnaar]);
        foreach ($rates as $daysBack => $rate) {
            self::rows('INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, CURRENT_DATE - $2::int, $3)', [$vk, $daysBack, $rate]);
        }
    }

    /** A debtor in a copy of the first debtor group, with the group's currency set to $code. */
    private static function debtorInCurrency(string $code): array
    {
        $debtor = self::$fx->debtor();
        $kodenr = (int)self::one("SELECT COALESCE(max(kodenr::int), 0) + 1 AS kodenr FROM grupper WHERE art = 'DG'")['kodenr'];
        self::rows(
            "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, box4, box5, box6, fiscal_year)
             SELECT 'Udland ' || $1, kode, $2, 'DG', box1, box2, $1, box4, box5, box6, fiscal_year
               FROM grupper WHERE art = 'DG' AND kodenr = (SELECT min(kodenr) FROM grupper WHERE art = 'DG')",
            [$code, (string)$kodenr]
        );
        self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$kodenr, $debtor['id']]);
        return $debtor;
    }

    public function test_a_foreign_currency_dunning_uses_the_newest_rate_up_to_the_dunning_date(): void
    {
        self::currency('EUR', [60 => 740.00, 30 => 745.00, 2 => 750.00, -5 => 760.00]);
        $debtor = self::debtorInCurrency('EUR');
        self::$fx->openPost($debtor, 810.00, self::FFDAGE1 + 5, '7101');

        $out = self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $out['stdout'], 'the dunning run completes');
        $dunning = self::one("SELECT valuta, valutakurs FROM ordrer WHERE konto_id = $1 AND art = 'R1'", [$debtor['id']]);
        $this->assertNotNull($dunning, 'a level-1 dunning is raised');
        $this->assertSame('EUR', $dunning['valuta']);
        $this->assertEqualsWithDelta(750.00, (float)$dunning['valutakurs'], 0.001, 'the newest rate on or before the dunning date, not the oldest and not a future one');
    }

    /** Ny rykker on a standing R1 (the second lookup, which already took the newest rate) keeps working with nr_cast(). */
    public function test_a_new_reminder_in_a_foreign_currency_uses_the_newest_rate(): void
    {
        self::currency('SEK', [60 => 64.00, 2 => 66.00, -5 => 67.00]);
        $debtor = self::debtorInCurrency('SEK');
        self::$fx->openPost($debtor, 810.00, self::FFDAGE1 + 5, '7103');
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);
        $r1 = self::one("SELECT id FROM ordrer WHERE konto_id = $1 AND art = 'R1'", [$debtor['id']]);
        $this->assertNotNull($r1, 'precondition: a level-1 dunning exists');
        self::rows('UPDATE ordrer SET ordredate = $1 WHERE id = $2', [date('Y-m-d', strtotime('-11 days')), $r1['id']]);

        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId(), (string)$r1['id']]);

        $r2 = self::one("SELECT valuta, valutakurs FROM ordrer WHERE konto_id = $1 AND art = 'R2'", [$debtor['id']]);
        $this->assertNotNull($r2, 'Ny rykker raises the R2');
        $this->assertSame('SEK', $r2['valuta']);
        $this->assertEqualsWithDelta(66.00, (float)$r2['valutakurs'], 0.001);
    }

    public function test_a_danish_currency_dunning_is_unchanged(): void
    {
        $debtor = self::$fx->debtor();
        self::$fx->openPost($debtor, 810.00, self::FFDAGE1 + 5, '7102');

        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);

        $dunning = self::one("SELECT valuta, valutakurs FROM ordrer WHERE konto_id = $1 AND art = 'R1'", [$debtor['id']]);
        $this->assertNotNull($dunning);
        $this->assertSame('DKK', $dunning['valuta']);
        $this->assertEqualsWithDelta(100.00, (float)$dunning['valutakurs'], 0.001);
    }

    /** MySQL and MariaDB reject PostgreSQL's "::" cast; the page casts with nr_cast() like its sibling pages. */
    public function test_the_rate_lookup_has_no_postgresql_only_cast(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../../debitor/ny_rykker.php');
        $this->assertSame(0, substr_count($src, 'kodenr::INT'), 'the rate lookup still casts with ::INT');
    }

    /** The automatic run: a currency with only a later rate gets no dunning, and not the rate of the account before it. */
    public function test_a_currency_without_a_rate_up_to_the_dunning_date_gets_no_dunning(): void
    {
        self::currency('EUR', [2 => 750.00]);
        self::currency('USD', [-5 => 690.00]);
        $first = self::debtorInCurrency('EUR');
        self::$fx->openPost($first, 810.00, self::FFDAGE1 + 5, '7111');
        $second = self::debtorInCurrency('USD');
        self::$fx->openPost($second, 820.00, self::FFDAGE1 + 5, '7112');

        $out = self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $out['stdout'], 'the dunning run completes');
        $eur = self::one("SELECT valuta, valutakurs FROM ordrer WHERE konto_id = $1 AND art = 'R1'", [$first['id']]);
        $this->assertNotNull($eur, 'the EUR account is dunned');
        $this->assertEqualsWithDelta(750.00, (float)$eur['valutakurs'], 0.001);
        $this->assertNull(self::one("SELECT valuta, valutakurs FROM ordrer WHERE konto_id = $1 AND art LIKE 'R%'", [$second['id']]),
            'no USD dunning without a USD rate on or before the dunning date (it took the EUR rate)');
        $this->assertStringContainsString('Der er ikke nogen valutakurs for USD', $out['stdout'], 'the page says which currency lacks a rate');
    }

    /** Ny rykker on two reminders: the one whose currency has no rate up to today gets no new level. */
    public function test_a_new_reminder_without_a_rate_gets_no_new_level(): void
    {
        self::currency('EUR', [2 => 750.00]);
        self::currency('USD', [2 => 680.00]);
        $first = self::debtorInCurrency('EUR');
        self::$fx->openPost($first, 810.00, self::FFDAGE1 + 5, '7113');
        $second = self::debtorInCurrency('USD');
        self::$fx->openPost($second, 820.00, self::FFDAGE1 + 5, '7114');
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);
        $r1 = self::rows("SELECT id, konto_id, sum FROM ordrer WHERE konto_id IN ($1, $2) AND art = 'R1' ORDER BY konto_id", [$first['id'], $second['id']]);
        $this->assertCount(2, $r1, 'precondition: both accounts have a level-1 dunning');
        self::rows("UPDATE ordrer SET ordredate = $1 WHERE art = 'R1'", [date('Y-m-d', strtotime('-11 days'))]);
        // The USD rate is replaced by a later one: none on or before today.
        self::rows("UPDATE valuta SET valdate = CURRENT_DATE + 5 WHERE gruppe = (SELECT max(kodenr) FROM grupper WHERE art = 'VK' AND box1 = 'USD')");

        $out = self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId(), $r1[0]['id'] . ';' . $r1[1]['id']]);

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $out['stdout']);
        $eur = self::one("SELECT valutakurs FROM ordrer WHERE konto_id = $1 AND art = 'R2'", [$first['id']]);
        $this->assertNotNull($eur, 'the EUR reminder gets its R2');
        $this->assertEqualsWithDelta(750.00, (float)$eur['valutakurs'], 0.001);
        $this->assertNull(self::one("SELECT valutakurs FROM ordrer WHERE konto_id = $1 AND art = 'R2'", [$second['id']]),
            'no USD R2 without a USD rate (it took the EUR rate)');
        $this->assertSame((string)$r1[1]['sum'], (string)self::one('SELECT sum FROM ordrer WHERE id = $1', [$r1[1]['id']])['sum'],
            'the USD R1 is left as it was');
    }

    /** @return array<string,mixed> what the automatic run may touch on a reminder */
    private static function reminderState(int $id): array
    {
        return [
            'order' => self::one('SELECT status, betalt, sum, valutakurs FROM ordrer WHERE id = $1', [$id]),
            'lines' => self::rows('SELECT posnr, enhed, vare_id, pris FROM ordrelinjer WHERE ordre_id = $1 ORDER BY id', [$id]),
            'openpost' => (int)self::one('SELECT count(*) AS n FROM openpost WHERE refnr = $1', [$id])['n'],
            'ledger' => (int)self::one('SELECT count(*) AS n FROM transaktioner WHERE ordre_id = $1', [$id])['n'],
        ];
    }

    private static function moveRates(string $code, string $sqlDate): void
    {
        self::rows("UPDATE valuta SET valdate = $sqlDate WHERE gruppe = (SELECT max(kodenr) FROM grupper WHERE art = 'VK' AND box1 = $1)", [$code]);
    }

    /** «Ryk alle»: a standing R1 whose currency has no rate is left as it is; with the rate back it gets one R2. */
    public function test_the_automatic_run_leaves_a_standing_level_one_without_a_rate(): void
    {
        self::currency('EUR', [2 => 750.00]);
        self::currency('USD', [2 => 680.00]);
        $eur = self::debtorInCurrency('EUR');
        self::$fx->openPost($eur, 810.00, self::FFDAGE1 + 5, '7121');
        $usd = self::debtorInCurrency('USD');
        self::$fx->openPost($usd, 820.00, self::FFDAGE1 + 5, '7122');
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);
        $usdR1 = (int)self::one("SELECT id FROM ordrer WHERE konto_id = $1 AND art = 'R1'", [$usd['id']])['id'];
        $this->assertGreaterThan(0, $usdR1, 'precondition: the USD account has an R1');
        self::rows("UPDATE ordrer SET ordredate = $1 WHERE art = 'R1'", [date('Y-m-d', strtotime('-11 days'))]);
        self::moveRates('USD', 'CURRENT_DATE + 5');
        $before = self::reminderState($usdR1);

        $out = self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $out['stdout']);
        $this->assertStringContainsString('Der er ikke nogen valutakurs for USD', $out['stdout']);
        $eurR2 = self::one("SELECT valutakurs FROM ordrer WHERE konto_id = $1 AND art = 'R2'", [$eur['id']]);
        $this->assertNotNull($eurR2, 'the EUR R1 is escalated in the same run');
        $this->assertEqualsWithDelta(750.00, (float)$eurR2['valutakurs'], 0.001);
        $this->assertSame($before, self::reminderState($usdR1), 'the USD R1 is left as it was (not paid, not booked, same lines)');
        $this->assertNull(self::one("SELECT id FROM ordrer WHERE konto_id = $1 AND art = 'R2'", [$usd['id']]), 'no USD R2 without a USD rate');

        self::moveRates('USD', 'CURRENT_DATE - 2');
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);

        $usdR2 = self::rows("SELECT valutakurs FROM ordrer WHERE konto_id = $1 AND art = 'R2'", [$usd['id']]);
        $this->assertCount(1, $usdR2, 'with the rate back the USD R1 gets one R2');
        $this->assertEqualsWithDelta(680.00, (float)$usdR2[0]['valutakurs'], 0.001);
    }

    /** «Ryk alle»: a standing R2 whose currency has no rate is left as it is; with the rate back it gets one R3. */
    public function test_the_automatic_run_leaves_a_standing_level_two_without_a_rate(): void
    {
        self::currency('USD', [2 => 680.00]);
        $usd = self::debtorInCurrency('USD');
        self::$fx->openPost($usd, 820.00, self::FFDAGE1 + 5, '7123');
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);
        $r1 = (int)self::one("SELECT id FROM ordrer WHERE konto_id = $1 AND art = 'R1'", [$usd['id']])['id'];
        self::rows('UPDATE ordrer SET ordredate = $1 WHERE id = $2', [date('Y-m-d', strtotime('-11 days')), $r1]);
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId(), (string)$r1]);
        $r2 = (int)self::one("SELECT id FROM ordrer WHERE konto_id = $1 AND art = 'R2'", [$usd['id']])['id'];
        $this->assertGreaterThan(0, $r2, 'precondition: the USD account has an R2');
        self::rows("UPDATE ordrer SET status = 3 WHERE id = $1", [$r1]); // the R1 is booked; only the R2 stands
        self::rows('UPDATE ordrer SET ordredate = $1 WHERE id = $2', [date('Y-m-d', strtotime('-15 days')), $r2]);
        self::moveRates('USD', 'CURRENT_DATE + 5');
        $before = self::reminderState($r2);

        $out = self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);

        $this->assertStringContainsString('CHARTEST_PAGE_DONE', $out['stdout']);
        $this->assertSame($before, self::reminderState($r2), 'the USD R2 is left as it was (not paid, not booked, same lines)');
        $this->assertNull(self::one("SELECT id FROM ordrer WHERE konto_id = $1 AND art = 'R3'", [$usd['id']]), 'no R3 without a USD rate');

        self::moveRates('USD', 'CURRENT_DATE - 2');
        self::runChild('run_ny_rykker.php', [CharacterizationEnv::sessionId()]);

        $r3 = self::rows("SELECT valutakurs FROM ordrer WHERE konto_id = $1 AND art = 'R3'", [$usd['id']]);
        $this->assertCount(1, $r3, 'with the rate back the R2 gets one R3');
        $this->assertEqualsWithDelta(680.00, (float)$r3[0]['valutakurs'], 0.001);
    }
}
