<?php
// tests/characterization/debitor/PosCardCountPerTillTest.test.php
//
// The cash count (kasseoptælling) of one till, when every sale is posted at once (POS box9) and the
// tills share a card account: the card totals the count shows are that till's own card sales.
// findBoxSale() (debitor/pos_ordre_includes/boxCountMethods/findBoxSale.php) reads the card totals from
// the day's postings on each card account. The sales are posted by the real bogfor_nu() through
// support/run_pos_day_close.php, which writes the till on every posting (transaktioner.kasse_nr).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// SST-1299: the card totals summed every till's postings on the card account, so with two tills on one Dankort
// account each count showed both tills' card sales.
//
// History:
// 20261225 CL/MMR Created.

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../support/CharacterizationEnv.php';
require_once __DIR__ . '/../support/AppTimezone.php';

final class PosCardCountPerTillTest extends TestCase
{
    use AppTimezone;

    private const RUNNER = __DIR__ . '/../support/run_pos_day_close.php';
    private const TILL_1 = 99200;
    private const TILL_2 = 99201;
    private const DANKORT = 99210;
    private const OTHER_CARDS = 99211;
    private const SAFE = 99220;
    private const DIFFERENCE = 99230;
    private const SALES = 99240;

    /** @var resource|\PgSql\Connection|null */
    private static $tenant = null;
    private static int $year = 0;
    private static int $vatAccount = 0;

    public static function setUpBeforeClass(): void
    {
        $reason = CharacterizationEnv::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        self::useAppTimezone();
        CharacterizationEnv::bootstrapTenant(static::class);
        $t = self::$tenant = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        foreach (CharacterizationEnv::rows($t, "SELECT kodenr, box1, box2, box3, box4 FROM grupper WHERE art = 'RA'") as $ra) {
            if (sprintf('%04d%02d', $ra['box2'], $ra['box1']) <= date('Ym') && sprintf('%04d%02d', $ra['box4'], $ra['box3']) >= date('Ym')) {
                self::$year = (int)$ra['kodenr'];
            }
        }
        self::assertGreaterThan(0, self::$year, 'the fresh tenant has a fiscal year for this month');
        $y = self::$year;
        $sm = CharacterizationEnv::one($t, "SELECT kodenr, box1 FROM grupper WHERE art = 'SM' AND fiscal_year = $y AND box2 = '25' ORDER BY kodenr LIMIT 1");
        self::$vatAccount = (int)$sm['box1'];
        self::assertGreaterThan(0, self::$vatAccount, 'the installed 25 % VAT code has an account');

        // Two tills, each with its own till account; one named card (Dankort) on an account both tills share.
        // box9 'on': every sale is posted at once.
        CharacterizationEnv::rows($t, "DELETE FROM grupper WHERE art = 'POS'");
        CharacterizationEnv::rows($t, "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, box4, box5, box6, box7, box9, fiscal_year)
            VALUES ('Kasseopsætning', '', 1, 'POS', '2', $1, $2, '1', 'Dankort', '" . self::DANKORT . "', $3, 'on', $y)",
            [self::TILL_1 . chr(9) . self::TILL_2, '0' . chr(9) . '0', $sm['kodenr'] . chr(9) . $sm['kodenr']]);
        CharacterizationEnv::rows($t, "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box6, box8, box9, box12, fiscal_year)
            VALUES ('Kasseopsætning 2', '', 2, 'POS', '', '" . self::OTHER_CARDS . "', $1, $2, '', $y)",
            [self::SAFE . chr(9) . self::SAFE, self::DIFFERENCE . chr(9) . self::DIFFERENCE]);
        CharacterizationEnv::rows($t, "INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, moms, regnskabsaar, primo, saldo) VALUES
            (" . self::TILL_1 . ", 'Kasse 1', 'S', '', $y, 0, 0), (" . self::TILL_2 . ", 'Kasse 2', 'S', '', $y, 0, 0),
            (" . self::DANKORT . ", 'Dankort', 'S', '', $y, 0, 0), (" . self::OTHER_CARDS . ", 'Andre kort', 'S', '', $y, 0, 0),
            (" . self::SAFE . ", 'Pengeskab', 'S', '', $y, 0, 0), (" . self::DIFFERENCE . ", 'Kassedifference', 'S', '', $y, 0, 0),
            (" . self::SALES . ", 'Salg', 'D', 'S{$sm['kodenr']}', $y, 0, 0)");
    }

    public static function tearDownAfterClass(): void
    {
        self::restoreTimezone();
        if (self::$tenant) {
            pg_close(self::$tenant);
            self::$tenant = null;
            $temp = CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb();
            if (is_dir($temp)) {
                foreach (glob($temp . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
                    unlink($file);
                }
                rmdir($temp);
            }
        }
        CharacterizationEnv::teardownTenant();
    }

    /**
     * A POS sale without a customer at status 3, as settlePOS.php leaves it, posted at once by bogfor_nu().
     *
     * @param array<int, array{0:string, 1:float}> $tenders pos_betalinger rows in the order they were paid
     */
    private function postedSale(int $till, float $exVat, array $tenders): int
    {
        $t = self::$tenant;
        $date = date('Y-m-d');
        $vat = round($exVat * 0.25, 2);
        $last = end($tenders);
        $id = CharacterizationEnv::nextId($t, 'ordrer');
        CharacterizationEnv::rows($t, "INSERT INTO ordrer (id, ordrenr, art, status, konto_id, kontonr, firmanavn, betalingsbet, betalingsdage,
                ordredate, levdate, fakturadate, fakturanr, sum, moms, momssats, felt_1, felt_2, felt_3, felt_4, felt_5, valuta, valutakurs, ref)
            VALUES ($1, $1, 'PO', 3, 0, '', '', 'Kontant', 0, $2, $2, $2, $8, $3, $4, 25, $5, $6, '', '0', $7, 'DKK', 100, 'chartest')",
            [$id, $date, $exVat, $vat, $last[0], $last[1], (string)$till, (string)$id]);
        CharacterizationEnv::rows($t, "INSERT INTO ordrelinjer (ordre_id, posnr, vare_id, varenr, beskrivelse, antal, pris, rabat, momssats, bogf_konto, vat_account)
            VALUES ($1, 1, 0, 'T1', 'Testvare', 1, $2, 0, 25, " . self::SALES . ", " . self::$vatAccount . ")", [$id, $exVat]);
        foreach ($tenders as [$type, $amount]) {
            CharacterizationEnv::rows($t, "INSERT INTO pos_betalinger (ordre_id, betalingstype, amount, valuta, valutakurs) VALUES ($1, $2, $3, 'DKK', 100)",
                [$id, $type, $amount]);
        }
        self::assertSame('OK', $this->runner('post', (string)$id)['svar'], "the sale on till $till is posted at once");
        return $id;
    }

    /** @return array<string, mixed> */
    private function runner(string ...$args): array
    {
        $res = CharacterizationEnv::runChild(self::RUNNER, array_merge([CharacterizationEnv::testDb()], $args));
        $lines = array_values(array_filter(explode("\n", trim($res['stdout']))));
        $json = $lines !== [] ? json_decode(end($lines), true) : null;
        self::assertIsArray($json, "runner must emit JSON (stdout: {$res['stdout']} stderr: {$res['stderr']})");
        return $json;
    }

    public function testEachTillsCountShowsOnlyItsOwnCardSales(): void
    {
        $this->postedSale(1, 240, [['Dankort', 300]]);
        $this->postedSale(2, 160, [['Dankort', 200]]);
        $this->postedSale(1, 80, [['Kontant', 100]]);

        $count1 = $this->runner('count', '1', '100');
        self::assertEquals(['Dankort' => 300.0], $count1['cards'], 'till 1 shows its own Dankort sale only');
        self::assertSame(100.0, (float)$count1['tilgang'], 'till 1 expects its own cash');
        $count2 = $this->runner('count', '2', '0');
        self::assertEquals(['Dankort' => 200.0], $count2['cards'], 'till 2 shows its own Dankort sale only');
    }

    protected function setUp(): void
    {
        foreach (['transaktioner', 'pos_betalinger', 'ordrelinjer', 'ordrer'] as $table) {
            CharacterizationEnv::rows(self::$tenant, "DELETE FROM $table");
        }
    }

    public function testAPostingWithoutATillNumberCountsForTheTillOfItsOrder(): void
    {
        // Postings from before transaktioner carried the till (kasse_nr 0) count for the till of their order, as the
        // cash does; a card posting from a journal (no order, no till) is no till's card sale.
        $sale = $this->postedSale(2, 160, [['Dankort', 200]]);
        CharacterizationEnv::rows(self::$tenant, 'UPDATE transaktioner SET kasse_nr = 0 WHERE ordre_id = $1', [$sale]);
        CharacterizationEnv::rows(self::$tenant, "INSERT INTO transaktioner (bilag, transdate, beskrivelse, kontonr, faktura, debet, kredit, kladde_id, afd, logdate, logtime, projekt, ansat, ordre_id, kasse_nr)
            VALUES (1, $1, 'Kassekladde', " . self::DANKORT . ", '', 50, 0, 1, 0, $1, '10:00', '', 0, 0, 0)", [date('Y-m-d')]);

        self::assertEquals([], $this->runner('count', '1', '0')['cards'], 'till 1 sold nothing on card');
        self::assertEquals(['Dankort' => 200.0], $this->runner('count', '2', '0')['cards'], 'till 2 has its sale without a till number');
    }
}
