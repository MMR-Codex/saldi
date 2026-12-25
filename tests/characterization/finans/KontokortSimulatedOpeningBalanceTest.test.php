<?php
// tests/characterization/finans/KontokortSimulatedOpeningBalanceTest.test.php
//
// Finans -> Rapporter -> Kontokort (finans/rapport.php, finans/rapport_includes/kontokort.php) for a period that
// starts later than the fiscal year, with a simulated journal (Simuler) dated before the period.
//
// The opening balance of such a period (Primosaldo) is the account's primo plus its postings from the start of the
// fiscal year to the day before the period. The simulated journals' postings (table simulering) were added to it
// whenever the report was not "Kontokort med u-bogført", also with Simulering not ticked, while the period's own
// simulated lines were (rightly) only read with Simulering ticked. So the Primosaldo and every running saldo after
// it held amounts that were never posted.
//
// Pins: with Simulering not ticked the Primosaldo and the running saldo hold the posted amounts only; with
// Simulering ticked they hold the simulated amount as well, as before.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1269 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KontokortSimulatedOpeningBalanceTest extends CharacterizationTestCase
{
    private const TEXT = 'chartest simulated primo';

    private static int $kontonr = 0;
    private static string $year = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // The report writes its CSV to temp/<db>/, which the login creates; these requests skip the login.
        $temp = dirname(__DIR__, 3) . '/temp/' . CharacterizationEnv::testDb();
        if (!is_dir($temp)) {
            mkdir($temp, 0777, true);
        }
        $account = self::one(
            "SELECT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype = 'D' ORDER BY kontonr LIMIT 1",
            [self::$regnaar]
        );
        self::$kontonr = (int)$account['kontonr'];
        $ra = self::one("SELECT box1, box2 FROM grupper WHERE art = 'RA' AND kodenr = $1", [self::$regnaar]);
        self::assertSame('01', $ra['box1'], 'the installed fiscal year starts in January');
        self::$year = (string)$ra['box2'];
        self::posting('transaktioner', 1, '01-10', 100);   // posted in January, before the period
        self::posting('transaktioner', 2, '02-10', 10);    // posted in the period
        self::posting('simulering', 3, '01-20', 5000);     // simulated in January, before the period
    }

    public static function tearDownAfterClass(): void
    {
        self::rows('DELETE FROM transaktioner WHERE beskrivelse = $1', [self::TEXT]);
        self::rows('DELETE FROM simulering WHERE beskrivelse = $1', [self::TEXT]);
        parent::tearDownAfterClass();
    }

    private static function posting(string $table, int $bilag, string $monthDay, int $debet): void
    {
        self::rows(
            "INSERT INTO $table (bilag, transdate, beskrivelse, kontonr, debet, kredit, kladde_id, logdate, logtime, afd, projekt, ansat)
             VALUES ($1, $2, $3, $4, $5, 0, 0, CURRENT_DATE, '10:00', 0, '', 0)",
            [$bilag, self::$year . '-' . $monthDay, self::TEXT, self::$kontonr, $debet]
        );
    }

    /** Kontokort for February on the test account, as the front page posts it after OK; returns the page's text. */
    private function februaryCard(bool $simulering): string
    {
        $form = [
            'regnaar' => (string)self::$regnaar,
            'rapportart' => 'kontokort',
            'maaned_fra' => self::$year . '|2',
            'dato_fra' => '1',
            'maaned_til' => self::$year . '|2',
            'dato_til' => '28',
            'konto_fra' => (string)self::$kontonr,
            'konto_til' => (string)self::$kontonr,
            'submit' => ' OK ',
        ];
        if ($simulering) {
            $form['simulering'] = 'on';
        }
        $html = self::runChild('run_finans_rapport_page.php', [CharacterizationEnv::sessionId(), '', http_build_query($form)])['stdout'];
        return (string)preg_replace('/\s+/', ' ', strip_tags(str_replace('</td>', ' | ', $html)));
    }

    /** The amount after Primosaldo, and the saldo of the period's posted line. */
    private function balances(string $text): array
    {
        $this->assertSame(1, preg_match('/Primosaldo \|(?: *\|)* *([0-9.,-]+)/', $text, $primo), 'the card shows a Primosaldo');
        $this->assertSame(1, preg_match('/' . self::TEXT . ' \| 10,00 \| 0,00 \| ([0-9.,-]+)/', $text, $line), 'the card shows the posted line');
        return [$primo[1], $line[1]];
    }

    public function test_without_simulering_the_opening_balance_holds_the_posted_amounts_only(): void
    {
        $this->assertSame(['100,00', '110,00'], $this->balances($this->februaryCard(false)));
    }

    public function test_with_simulering_the_opening_balance_holds_the_simulated_amount_as_well(): void
    {
        $this->assertSame(['5.100,00', '5.110,00'], $this->balances($this->februaryCard(true)));
    }
}
