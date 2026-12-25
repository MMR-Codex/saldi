<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// 20261225 CL/MMR SST-1333 Created. A new exchange rate regulated the open items of customers and suppliers with both rates.
// 20261225 CL/MMR SST-1333 Codex round 1: a group row without a fiscal year counts once, a group of another fiscal year only does not.
// 20261225 CL/MMR SST-1333 Codex round 2: a group's row of the year in use decides its collective account over a row without a year (same currency on another account: once; another currency: not at all).

require_once __DIR__ . '/../support/database/TestDatabase.php';

/**
 * Indstillinger » Regnskab & moms » Valuta: saving a new rate with posting regulates the balances of the currency's
 * accounts and the open items of the customers and suppliers whose group has its collective account in the currency
 * (settings_currency_rate_effect() in includes/settings/rowHooks.php, the old valutakort.php's audit V9 step).
 *
 * An open item's amount is in the item's own currency, and amount * valutakurs / 100 is its value in kroner (as
 * finans/bogfor.php and finans/ordre.php read it). The regulation took amount * 100 / valutakurs and then multiplied
 * by both the old and the new rate, so an open invoice of 1.000 EUR moved from 745 to 750 gave an adjustment of about
 * 7.366 kr. instead of 50 kr.
 *
 * Pins: an open item in the currency is regulated by its amount times the rate change (1.000 EUR from 745 to 750 is
 * 50 kr., a supplier's -400 EUR is -20 kr.), settled items are left out, items in another currency (kroner) are not
 * regulated, each account is regulated once although its group has a row in every fiscal year (a group row without a
 * year counts, a group of another fiscal year only does not, and a group's row of the year in use decides over a row
 * without a year), and the booked adjustment row in openpost carries that amount. Runs against this class's own tenant.
 */
final class CurrencyRateOpenItemsTest extends TestCase
{
    private static ?TestDatabase $database = null;
    private static bool $connected = false;
    private static string $repoRoot;
    private static string $originalCwd;

    public static function setUpBeforeClass(): void
    {
        $reason = TestDatabase::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        self::$database = TestDatabase::create(static::class);

        // Before the require below: connect.php's top-level assignments must land in the global scope db_connect() reads.
        global $sqhost, $squser, $sqpass, $sqdb, $db_type, $db_encode, $connection, $db, $regnaar, $sprog_id;

        self::$repoRoot = dirname(__DIR__, 3);
        self::$originalCwd = getcwd();
        $_SERVER['REQUEST_URI'] = '/saldi/systemdata/settings.php';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        chdir(self::$repoRoot . '/systemdata');
        ob_start();
        require_once self::$repoRoot . '/includes/connect.php';
        require_once self::$repoRoot . '/includes/std_func.php';
        require_once self::$repoRoot . '/includes/settings/components.php';
        require_once self::$repoRoot . '/includes/settings/rowHooks.php';
        ob_end_clean();

        $db = self::$database->name();
        $db_type = 'postgresql';
        $connection = TestDatabase::connect($db);
        self::$connected = true;
        $regnaar = 1;
        $sprog_id = 1;

        // EUR is currency 1 with difference account 7960; 5800 is the EUR collective account of debtor group 11 and
        // creditor group 11, which have a row in fiscal year 1 (in use) and in fiscal year 2, as every group has per
        // year; of creditor group 12, whose only row has no year (older installs); and of debtor group 13, which has a
        // row in fiscal year 2 only (the installer's own groups 1 are not used). Debtor group 14 and creditor group 15
        // have an old row without a year on 5800 and a row of the year in use on another account: 5810 (also EUR) for
        // group 14, 1000 (kroner) for group 15; the row of the year in use decides.
        self::sql("insert into grupper (beskrivelse, art, kodenr, box1, box2, box3, fiscal_year) values
            ('Euro', 'VK', '1', 'EUR', '745', '7960', 1),
            ('EUR-kunder', 'DG', '11', '', '5800', '', 1),
            ('EUR-leverandører', 'KG', '11', '', '5800', '', 1),
            ('EUR-kunder', 'DG', '11', '', '5800', '', 2),
            ('EUR-leverandører', 'KG', '11', '', '5800', '', 2),
            ('Gamle EUR-leverandører', 'KG', '12', '', '5800', '', NULL),
            ('Nye EUR-kunder', 'DG', '13', '', '5800', '', 2),
            ('Kunder, gammel række', 'DG', '14', '', '5800', '', NULL),
            ('Kunder', 'DG', '14', '', '5810', '', 1),
            ('Leverandører, gammel række', 'KG', '15', '', '5800', '', NULL),
            ('Leverandører', 'KG', '15', '', '1000', '', 1)");
        self::sql("insert into kontoplan (kontonr, beskrivelse, kontotype, valuta, saldo, regnskabsaar) values
            (5800, 'Samlekonto EUR', 'S', 1, 0, 1), (5810, 'Samlekonto EUR 2', 'S', 1, 0, 1),
            (1000, 'Samlekonto DKK', 'S', 0, 0, 1), (7960, 'Kursdifference', 'D', 0, 0, 1)");
        self::sql("insert into adresser (id, kontonr, firmanavn, art, gruppe) values
            (9101, '9101', 'Testkunde A', 'D', 11), (9102, '9102', 'Testleverandør B', 'K', 11), (9103, '9103', 'Testkunde C', 'D', 11),
            (9104, '9104', 'Testleverandør D', 'K', 12), (9105, '9105', 'Testkunde E', 'D', 13),
            (9106, '9106', 'Testkunde F', 'D', 14), (9107, '9107', 'Testleverandør G', 'K', 15)");
        // Customer A: an open invoice of 1.000 EUR at 745 and a settled one that must not count.
        // Supplier B: an open invoice of -400 EUR at 745.
        // Customer C: an open invoice in kroner only, which a EUR rate change does not move.
        // Supplier D (group without a year): -100 EUR. Customer E (group of fiscal year 2 only): 1.000 EUR, not in the year in use.
        // Customer F (group 14, this year on 5810 in EUR): 1.000 EUR, once. Supplier G (group 15, this year on 1000 in kroner): -200 EUR, not regulated.
        self::sql("insert into openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, kladde_id, refnr, valuta, valutakurs) values
            (9101, '9101', '1', 1000, 'Faktura 1', '0', '2026-11-01', 0, 0, 'EUR', 745),
            (9101, '9101', '2', 500, 'Faktura 2', '1', '2026-11-02', 0, 0, 'EUR', 745),
            (9102, '9102', '3', -400, 'Faktura 3', '0', '2026-11-03', 0, 0, 'EUR', 745),
            (9103, '9103', '4', 1000, 'Faktura 4', '0', '2026-11-04', 0, 0, 'DKK', 100),
            (9104, '9104', '5', -100, 'Faktura 5', '0', '2026-11-05', 0, 0, 'EUR', 745),
            (9105, '9105', '6', 1000, 'Faktura 6', '0', '2026-11-06', 0, 0, 'EUR', 745),
            (9106, '9106', '7', 1000, 'Faktura 7', '0', '2026-11-07', 0, 0, 'EUR', 745),
            (9107, '9107', '8', -200, 'Faktura 8', '0', '2026-11-08', 0, 0, 'EUR', 745)");
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$connected) {
            return;
        }
        global $connection;
        pg_close($connection);
        $connection = null;
        self::$connected = false;
        self::$database->release();
        self::$database = null;
        chdir(self::$originalCwd);
    }

    private static function sql(string $qtxt): void
    {
        db_modify($qtxt, __FILE__ . ' linje ' . __LINE__);
    }

    /**
     * @return list<string> one "konto_id: diff" per regulated account, sorted, so an account regulated twice shows twice
     */
    private static function openItemDiffs(array $effect): array
    {
        $out = [];
        foreach ($effect['openpost'] as $p) {
            $out[] = (int) $p['konto_id'] . ': ' . number_format((float) $p['diff'], 2, '.', '');
        }
        sort($out);
        return $out;
    }

    public function testAnOpenInvoiceOf1000EurFrom745To750IsRegulatedBy50Kroner(): void
    {
        $effect = settings_currency_rate_effect(1, '2026-12-01', 750.0, 745.0);
        // Before the fix: 7365.77, -2946.31 and 54875.00 (the item in kroner), each twice (one per fiscal year), and
        // 9104 and 9105 as well.
        self::assertSame(['9101: 50.00', '9102: -20.00', '9104: -5.00', '9106: 50.00'], self::openItemDiffs($effect), 'each account once, not once per fiscal year');
    }

    public function testAFallingRateRegulatesTheOtherWay(): void
    {
        $effect = settings_currency_rate_effect(1, '2026-12-01', 740.0, 745.0);
        self::assertSame(['9101: -50.00', '9102: 20.00', '9104: 5.00', '9106: -50.00'], self::openItemDiffs($effect), 'each account once, not once per fiscal year');
    }

    public function testTheBookedAdjustmentRowCarriesTheRegulation(): void
    {
        $effect = settings_currency_rate_effect(1, '2026-12-01', 750.0, 745.0);
        $effect['gruppe'] = 1;
        $effect['new'] = 750.0;
        self::assertCount(4, $effect['openpost'], 'the preview counts four parties');
        settings_currency_book($effect, '2026-12-01');
        $q = db_select("select konto_id, amount from openpost where beskrivelse like 'Kursændring EUR%' order by konto_id", __FILE__ . ' linje ' . __LINE__);
        $rows = [];
        while ($r = db_fetch_array($q)) {
            $rows[] = (int) $r['konto_id'] . ': ' . number_format((float) $r['amount'], 2, '.', '');
        }
        sort($rows);
        self::assertSame(['9101: 50.00', '9102: -20.00', '9104: -5.00', '9106: 50.00'], $rows, 'one adjustment row per account');
    }
}
