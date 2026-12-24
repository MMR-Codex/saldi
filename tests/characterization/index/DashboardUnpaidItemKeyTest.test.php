<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Oversigt, Ubetalte salgsfakturaer (SST-1157): an invoice numbered «r<n>» and an open item without an invoice number
 * whose id is <n> (same customer) are two rows, not one. Postings that share an invoice number are still netted.
 *
 * dash_unpaid() runs whole on an in-memory sqlite database shaped like the tables it reads (made-up data).
 *
 * History:
 * 20261218 CL/MMR SST-1157 Created.
 * 20261224 CL/MMR SST-1157 Review (CodeRabbit, PR #1510): dash_unpaid_convert() takes the id lookup by item_id, so an invoice
 *                 field of only spaces that MySQL counts as blank no longer pulls in the customer's other blank items.
 */
#[RunTestsInSeparateProcesses]
final class DashboardUnpaidItemKeyTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    /**
     * @param list<array{0: int, 1: int, 2: ?string, 3: float, 4: string, 5: float, 6: string}> $items id, konto_id, faktnr, amount, valuta, valutakurs, date
     * @return array{groups: array<string, array{sum: float, n: int}>, list: list<array<string, mixed>>, unapplied: float, total: float, count: int}
     */
    private static function unpaid(array $items): array
    {
        self::load($items);
        return dash_unpaid('DKK');
    }

    /**
     * Builds the database and loads the dashboard code.
     *
     * @param list<array{0: int, 1: int, 2: ?string, 3: float, 4: string, 5: float, 6: string}> $items id, konto_id, faktnr, amount, valuta, valutakurs, date
     * @param string $faktnrCollation 'RTRIM' compares the invoice field like a MySQL collation that ignores trailing spaces
     */
    private static function load(array $items, string $faktnrCollation = ''): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite is required for the isolated dashboard database.');
        }
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
        $collate = $faktnrCollation === 'RTRIM' ? ' COLLATE RTRIM' : '';
        $db->exec("CREATE TABLE openpost (id INTEGER PRIMARY KEY, konto_id INTEGER, faktnr TEXT$collate, amount NUMERIC, valuta TEXT, valutakurs NUMERIC,
            transdate TEXT, forfaldsdate TEXT, refnr INTEGER, kladde_id INTEGER, beskrivelse TEXT, udlignet TEXT)");
        $db->exec("CREATE TABLE adresser (id INTEGER PRIMARY KEY, art TEXT, kontonr TEXT, firmanavn TEXT, betalingsbet TEXT, betalingsdage INTEGER)");
        $db->exec("CREATE TABLE ordrer (id INTEGER PRIMARY KEY, art TEXT)");
        $db->exec("CREATE TABLE grupper (id INTEGER PRIMARY KEY, kodenr TEXT, box1 TEXT, art TEXT)");
        $db->exec("CREATE TABLE valuta (id INTEGER PRIMARY KEY, gruppe TEXT, valdate TEXT, kurs NUMERIC)");
        $db->exec("INSERT INTO adresser (id, art, kontonr, firmanavn, betalingsbet, betalingsdage) VALUES (1, 'D', '1000', 'Kunde A', 'Netto', 8)");
        $db->exec("INSERT INTO grupper (kodenr, box1, art) VALUES ('1', 'EUR', 'VK')");
        $db->exec("INSERT INTO valuta (gruppe, valdate, kurs) VALUES ('1', '2025-01-01', 750)");
        $insert = $db->prepare("INSERT INTO openpost (id, konto_id, faktnr, amount, valuta, valutakurs, transdate, forfaldsdate, refnr, kladde_id, beskrivelse, udlignet)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 3, '', '0')");
        foreach ($items as [$id, $konto, $faktnr, $amount, $valuta, $kurs, $date]) {
            $insert->execute([$id, $konto, $faktnr, $amount, $valuta, $kurs, $date, $date, 7000 + $id]);
        }
        $GLOBALS['dashDb'] = $db;
        $GLOBALS['db_type'] = 'postgresql';
        eval('
            function db_select($q, $where = "") { return $GLOBALS["dashDb"]->query($q); }
            function db_fetch_array($r) { return $r === false ? false : $r->fetch(PDO::FETCH_ASSOC); }
            function db_escape_string($s) { return str_replace("\'", "\'\'", (string) $s); }
            function findtekst($key, $sprog_id = 1) { $p = explode("|", (string) $key, 2); return $p[1] ?? $p[0]; }
        ');
        require_once self::ROOT . '/includes/std_func.php'; // before forfaldsdag.php, whose live copy includes it by a relative path
        require_once self::ROOT . '/index/dashboardIncludes/unpaidInvoices.php';
    }

    /** @return list<float> the list's amounts, sorted */
    private static function amounts(array $u): array
    {
        $a = array_map(fn ($it) => (float) $it['amount'], $u['list']);
        sort($a);
        return $a;
    }

    public function testAnInvoiceNumberedRnIsNotMergedWithTheItemWithoutInvoiceNumberWithIdN(): void
    {
        $u = self::unpaid([
            [1, 1, 'r2', 300.00, '', 100, '2026-01-10'],
            [2, 1, '', 41.00, '', 100, '2026-01-10'],
        ]);
        $this->assertSame([41.0, 300.0], self::amounts($u));
        $this->assertSame(2, $u['count']);
        $this->assertEqualsWithDelta(341.00, $u['total'], 0.001);
    }

    public function testACreditItemWithoutInvoiceNumberStaysUnapplied(): void
    {
        $u = self::unpaid([
            [1, 1, 'r2', 300.00, '', 100, '2026-01-10'],
            [2, 1, '', -41.00, '', 100, '2026-01-10'],
        ]);
        $this->assertSame([300.0], self::amounts($u));
        $this->assertEqualsWithDelta(300.00, $u['total'], 0.001);
        $this->assertEqualsWithDelta(-41.00, $u['unapplied'], 0.001);
    }

    public function testPlaceholderRateItemsAreConvertedWithTheirOwnPostings(): void
    {
        $u = self::unpaid([
            [1, 1, 'r2', 300.00, 'EUR', 100, '2026-01-10'],
            [2, 1, '', 41.00, 'EUR', 100, '2026-01-10'],
        ]);
        $this->assertSame([307.5, 2250.0], self::amounts($u));
        $this->assertSame(2, $u['count']);
        $this->assertEqualsWithDelta(2557.50, $u['total'], 0.001);
    }

    public function testPostingsWithTheSameInvoiceNumberAreStillNetted(): void
    {
        $u = self::unpaid([
            [1, 1, '1001', 500.00, '', 100, '2026-01-10'],
            [2, 1, '1001', -200.00, '', 100, '2026-01-12'],
            [3, 1, '', 41.00, '', 100, '2026-01-10'],
            [4, 1, '', 59.00, '', 100, '2026-01-10'],
            [5, 1, 'r2', 100.00, 'EUR', 100, '2026-01-10'],
            [6, 1, 'r2', -20.00, 'EUR', 100, '2026-01-12'],
        ]);
        $this->assertSame([41.0, 59.0, 300.0, 600.0], self::amounts($u));
        $this->assertSame(4, $u['count']);
        $this->assertEqualsWithDelta(1000.00, $u['total'], 0.001);
    }

    /**
     * On MySQL with a collation that ignores trailing spaces, an invoice field of one space is blank to the database, so
     * the item query gives it item_id = its own id and item_faktnr = ' '. Converting it must read only its own posting
     * (41 EUR at 750 = 307.50), not every blank item of the customer (41 + 59 EUR = 750.00).
     */
    public function testAnInvoiceFieldOfSpacesThatTheDatabaseCountsAsBlankIsConvertedAlone(): void
    {
        self::load([
            [41, 1, ' ', 41.00, 'EUR', 100, '2026-01-10'],
            [59, 1, '', 59.00, 'EUR', 100, '2026-01-10'],
        ], 'RTRIM');
        $row = array('konto_id' => 1, 'item_faktnr' => ' ', 'item_id' => 41, 'valuta' => 'EUR', 'transdate' => '2026-01-10', 'net_cur' => 41.00);
        $this->assertEqualsWithDelta(307.50, dash_unpaid_convert($row, 'DKK'), 0.001);
    }

    /** An item with an invoice number (item_id 0) is still found by the number, and all its postings are netted. */
    public function testAnItemWithAnInvoiceNumberIsConvertedByTheNumber(): void
    {
        self::load([
            [1, 1, 'r2', 100.00, 'EUR', 100, '2026-01-10'],
            [2, 1, 'r2', -20.00, 'EUR', 100, '2026-01-12'],
            [3, 1, '', 41.00, 'EUR', 100, '2026-01-10'],
        ], 'RTRIM');
        $row = array('konto_id' => 1, 'item_faktnr' => 'r2', 'item_id' => 0, 'valuta' => 'EUR', 'transdate' => '2026-01-10', 'net_cur' => 999.00);
        $this->assertEqualsWithDelta(600.00, dash_unpaid_convert($row, 'DKK'), 0.001);
    }
}
