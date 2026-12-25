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
}
