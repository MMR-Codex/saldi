<?php
// tests/characterization/debitor/KassesporSortLayoutTest.test.php
//
// SST-1149: Debitor > Debitorrapporter > Kassespor (debitor/kassespor.php).
//
// 1. Sorting. Opened without a saved sort the list was sorted on the time of day alone (tidspkt desc), across
//    every day of the fiscal year, so an older receipt finished at 16.10 stood above a newer one finished at
//    09.05. Sorted on Bondato, receipts from the same day had no fixed order. Now the default is the newest
//    receipt first (Bondato, then Tidspkt, then id, newest first), every column sort gets a fixed tiebreak,
//    and a time still stored as Unix time (an order not finished through the POS) is turned into the shown
//    HH:MM before the sort, so the order within a day follows the time the page shows.
// 2. Layout. The column titles had fixed pixel widths, and the column titles, the search row, the receipt
//    rows and the sum rows had different numbers of cells: without the Rabat column the BA value stood in a
//    column without a title. Now every row of the table has the same columns and BA is under its title,
//    with and without Rabat, also on the extra line of a split payment. The filter fields get their width from
//    the page's style in every layout, also the old one that draws the title and filter rows in tbody.
// 3. The page still writes the shown HH:MM back only for the rows it lists (at most 10000), as before; the sort
//    reads the shown time without writing. Every page run fails on a PHP warning the page did not have before.
//
// The page runs in a child process (support/run_kassespor_page.php) on the test tenant with made-up POS
// receipts in October 2026.
//
// History:
// 20261218 CL/MMR SST-1149 Created.
// 20261218 CL/MMR SST-1149 Codex round 1: no write-back beyond the listed rows; the runner's warnings are checked, not swallowed.
// 20261223 CL/MMR SST-1149 Review: a sort saved before the new default (old default, no format field) gives the new default.
// 20261224 CL/MMR SST-1149 Review: filter field width in the old layout; Tidspkt sorts on the shown HH:MM of a stored date and time.
// 20261224 CL/MMR SST-1149 Codex round 4: the last sale time is looked up once per list, not once per receipt, also on reloads.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KassesporSortLayoutTest extends CharacterizationTestCase
{
    /** Unix time of 2026-10-29 07:00:00 UTC: what debitor/pos_ordre.php stores in tidspkt when an order is created. */
    private const UNIX_TIDSPKT = '1793257200';

    /**
     * The PHP diagnostics debitor/kassespor.php gives on origin/master for these requests (unset request keys, the
     * NULL cookie fields, the table_plan lookup, $popup in the old layout); any other message fails the test.
     */
    private const LEGACY_DIAGNOSTICS = [
        'explode(): Passing null to parameter #2 ($string) of type string is deprecated in kassespor.php',
        'str_replace(): Passing null to parameter #3 ($subject) of type array|string is deprecated in kassespor.php',
        'trim(): Passing null to parameter #1 ($string) of type string is deprecated in kassespor.php',
        // A receipt without a sale line: the tidspkt repair's substr() of a NULL MAX(modtime), unchanged from origin/master.
        'substr(): Passing null to parameter #1 ($string) of type string is deprecated in kassespor.php',
        'Undefined variable $popup in kassespor.php',
        'Trying to access array offset on false in db_query.php',
        'Trying to access array offset on false in kassespor.php',
        'Undefined variable $editCashNo in kassespor.php',
        'Undefined array key "afdelinger" in kassespor.php', 'Undefined array key "betalinger2" in kassespor.php',
        'Undefined array key "betalinger" in kassespor.php', 'Undefined array key "borde" in kassespor.php',
        'Undefined array key "changeCashNo" in kassespor.php', 'Undefined array key "fakturadatoer" in kassespor.php',
        'Undefined array key "fakturanumre" in kassespor.php', 'Undefined array key "id" in kassespor.php',
        'Undefined array key "idnumre" in kassespor.php', 'Undefined array key "kasser" in kassespor.php',
        'Undefined array key "kontonumre" in kassespor.php', 'Undefined array key "logtimes" in kassespor.php',
        'Undefined array key "modtagelser2" in kassespor.php', 'Undefined array key "modtagelser" in kassespor.php',
        'Undefined array key "newCashNo" in kassespor.php', 'Undefined array key "nysort" in kassespor.php',
        'Undefined array key "refs" in kassespor.php', 'Undefined array key "ret_bet_id" in kassespor.php',
        'Undefined array key "sort" in kassespor.php', 'Undefined array key "start" in kassespor.php',
        'Undefined array key "status" in kassespor.php', 'Undefined array key "submit" in kassespor.php',
        'Undefined array key "summer" in kassespor.php',
    ];

    /** @var array<string, int> receipt name => ordrer.id */
    private static array $receipts = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // A fiscal year 2026 that holds the receipts, so the page's default date filter (the whole year) shows them all.
        self::rows("UPDATE grupper SET box1 = '01', box2 = '2026', box3 = '12', box4 = '2026' WHERE art = 'RA' AND kodenr = $1", [(string)self::$regnaar]);
        $debtor = self::$fx->debtor();
        $item = self::$fx->item();
        // name => [Bondato, Tidspkt, payments]. The two 16.10 receipts are the tie the ticket's screenshot shows.
        $plan = [
            'old_1126' => ['2026-10-29', '11:26', [['Kontant', 125.0]]],
            'old_1610_a' => ['2026-10-29', '16:10', [['Kontant', 125.0]]],
            'old_1156' => ['2026-10-29', '11:56', [['Dankort', 100.0], ['Kontant', 25.0]]],
            'old_unix_1230' => ['2026-10-29', self::UNIX_TIDSPKT, [['Dankort', 125.0]]],
            'new_0905' => ['2026-10-30', '09:05', [['Kontant', 200.0]]],
            'old_1610_b' => ['2026-10-29', '16:10', [['Kontant', 125.0]]],
        ];
        $fakturanr = 1000;
        foreach ($plan as $name => [$date, $time, $payments]) {
            $order = self::$fx->order($debtor, [['item' => $item, 'pris' => 100]], ['art' => 'PO', 'status' => 3, 'ordredate' => $date]);
            $fakturanr++;
            self::rows(
                "UPDATE ordrer SET fakturadate = $1, tidspkt = $2, fakturanr = $3, felt_5 = '1', nr = NULL, ref = 'chartest' WHERE id = $4",
                [$date, $time, (string)$fakturanr, $order['id']]
            );
            foreach ($payments as [$type, $amount]) {
                self::rows('INSERT INTO pos_betalinger (ordre_id, betalingstype, amount) VALUES ($1, $2, $3)', [$order['id'], $type, $amount]);
            }
            self::$receipts[$name] = $order['id'];
        }
        // The receipt still carrying Unix time was sold at 12.30 (batch_salg.modtime), which is the time Kassespor shows.
        self::rows(
            "INSERT INTO batch_salg (salgsdate, vare_id, ordre_id, pris, antal, modtime) VALUES ('2026-10-29', $1, $2, 100, 1, '2026-10-29 12:30:00')",
            [$item['id'], self::$receipts['old_unix_1230']]
        );
    }

    protected function setUp(): void
    {
        // The page writes the shown HH:MM back over a Unix time; every test starts from the Unix time again.
        self::rows('UPDATE ordrer SET tidspkt = $1 WHERE id = $2', [self::UNIX_TIDSPKT, self::$receipts['old_unix_1230']]);
        $this->setRabatColumn(false);
        $this->setLayout('S');
    }

    public function testWithoutASavedSortTheNewestReceiptIsFirst(): void
    {
        $this->assertSame(
            $this->names(['new_0905', 'old_1610_b', 'old_1610_a', 'old_unix_1230', 'old_1156', 'old_1126']),
            $this->receiptOrder('', '-'),
            'newest Bondato first, then the shown Tidspkt newest first, then the newest id'
        );
    }

    public function testBondatoSortKeepsTheTimeOrderWithinTheDay(): void
    {
        // A click on Bondato from Bondato ascending gives Bondato descending (the link sends nysort = sort).
        $this->assertSame(
            $this->names(['new_0905', 'old_1610_b', 'old_1610_a', 'old_unix_1230', 'old_1156', 'old_1126']),
            $this->receiptOrder('nysort=fakturadate&sort=fakturadate', '-')
        );
        // And from Bondato descending it gives Bondato ascending: the oldest first, also within the day.
        $this->assertSame(
            $this->names(['old_1126', 'old_1156', 'old_unix_1230', 'old_1610_a', 'old_1610_b', 'new_0905']),
            $this->receiptOrder('nysort=fakturadate&sort=' . rawurlencode('fakturadate desc'), '-')
        );
    }

    public function testTidspktSortIsUnchangedAcrossDays(): void
    {
        // The user's own sort on Tidspkt still sorts on the time of day; the same time is decided by Bondato, then id.
        $this->assertSame(
            $this->names(['old_1610_b', 'old_1610_a', 'old_unix_1230', 'old_1156', 'old_1126', 'new_0905']),
            $this->receiptOrder('nysort=tidspkt&sort=tidspkt', '-')
        );
    }

    /**
     * A tidspkt stored as a date and a time is shown as its last five characters (HH:MM), and the Tidspkt order within
     * the day follows that shown time, not the whole stored text.
     */
    public function testTheTimeOrderFollowsTheShownTimeOfAStoredDateAndTime(): void
    {
        $item = self::$fx->item();
        $debtor = self::$fx->debtor();
        $added = [];
        foreach (['d28_1610' => '16:10', 'd28_dated_1345' => '2026-10-28 13:45', 'd28_0900' => '09:00'] as $name => $time) {
            $order = self::$fx->order($debtor, [['item' => $item, 'pris' => 100]], ['art' => 'PO', 'status' => 3, 'ordredate' => '2026-10-28']);
            self::rows("UPDATE ordrer SET fakturadate = '2026-10-28', tidspkt = $1, fakturanr = $2, felt_5 = '1', nr = NULL, ref = 'chartest' WHERE id = $3",
                [$time, (string)(7000 + $order['id']), $order['id']]);
            self::rows("INSERT INTO pos_betalinger (ordre_id, betalingstype, amount) VALUES ($1, 'Kontant', 125)", [$order['id']]);
            self::$receipts[$name] = $added[$name] = $order['id'];
        }
        try {
            $cookie = ';;281026:281026;;;;;;;;;;;;;;50;;;2'; // a Bondato filter on 28/10, no saved sort
            $this->assertSame(['d28_1610', 'd28_dated_1345', 'd28_0900'], $this->receiptOrder('', $cookie), 'the default: Tidspkt newest first within the day');
            $this->assertSame(['d28_0900', 'd28_dated_1345', 'd28_1610'], $this->receiptOrder('nysort=tidspkt&sort=fakturadate', $cookie), 'Tidspkt oldest first');
            $shown = $this->page('', $cookie)->query("//table[@id='ksGridTable']/tbody/tr[td[2]/a[normalize-space(.)='{$added['d28_dated_1345']}']]/td[4]")->item(0);
            $this->assertNotNull($shown);
            $this->assertSame('13.45', trim($shown->textContent), 'the page shows the HH:MM of the stored date and time');
        } finally {
            foreach (array_keys($added) as $name) {
                unset(self::$receipts[$name]);
            }
            $ids = '{' . implode(',', $added) . '}';
            self::rows('DELETE FROM pos_betalinger WHERE ordre_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM ordrelinjer WHERE ordre_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM ordrer WHERE id = ANY($1::int[])', [$ids]);
        }
    }

    /**
     * Receipts without a shown time get the time of their last sale line. That time is looked up for all of them at
     * once: a page load reads batch_salg at most twice (the page lists twice), however many such receipts the filter
     * has, also on a reload where receipts without any sale line still have no time. origin/master read batch_salg
     * once per such receipt and list.
     */
    public function testTheLastSaleTimeIsLookedUpOncePerListNotPerReceipt(): void
    {
        $item = self::$fx->item();
        $debtor = self::$fx->debtor();
        $added = [];
        foreach (['unix_two_sales' => ['10:05:00', '14:20:00'], 'unix_no_sale_a' => [], 'unix_no_sale_b' => []] as $name => $sales) {
            $order = self::$fx->order($debtor, [['item' => $item, 'pris' => 100]], ['art' => 'PO', 'status' => 3, 'ordredate' => '2026-10-29']);
            self::rows("UPDATE ordrer SET fakturadate = '2026-10-29', tidspkt = $1, fakturanr = $2, felt_5 = '1', nr = NULL, ref = 'chartest' WHERE id = $3",
                [self::UNIX_TIDSPKT, (string)(8000 + $order['id']), $order['id']]);
            self::rows("INSERT INTO pos_betalinger (ordre_id, betalingstype, amount) VALUES ($1, 'Kontant', 125)", [$order['id']]);
            foreach ($sales as $time) {
                self::rows("INSERT INTO batch_salg (salgsdate, vare_id, ordre_id, pris, antal, modtime) VALUES ('2026-10-29', $1, $2, 100, 1, $3)",
                    [$item['id'], $order['id'], "2026-10-29 $time"]);
            }
            self::$receipts[$name] = $added[$name] = $order['id'];
        }
        try {
            $cookie = ';;291026:291026;;;;;;;;;;;;;;50;;;2'; // a Bondato filter on 29/10, no saved sort
            $expected = ['old_1610_b', 'old_1610_a', 'unix_two_sales', 'old_unix_1230', 'old_1156', 'old_1126', 'unix_no_sale_b', 'unix_no_sale_a'];
            foreach (['first load (four receipts without a time)', 'reload (two receipts without any sale line)'] as $load) {
                $before = $this->batchSalgReads();
                $this->assertSame($expected, $this->receiptOrder('', $cookie), "$load: the newest shown time first, no time last");
                $reads = $this->batchSalgReads($before);
                $this->assertGreaterThanOrEqual(1, $reads, "$load: the last sale times are looked up");
                $this->assertLessThanOrEqual(2, $reads, "$load: batch_salg is read once per list, not once per receipt");
            }
            $this->assertSame('14:20', self::one('SELECT tidspkt FROM ordrer WHERE id = $1', [$added['unix_two_sales']])['tidspkt'], 'the last of two sale lines');
            $this->assertSame('', self::one('SELECT tidspkt FROM ordrer WHERE id = $1', [$added['unix_no_sale_a']])['tidspkt'], 'no sale line: no time, as before');
            // No receipt without a time in the filter: batch_salg is not read at all.
            $before = $this->batchSalgReads();
            $this->receiptOrder('', ';;301026:301026;;;;;;;;;;;;;;50;;;2');
            $this->assertSame(0, $this->batchSalgReads($before), 'only receipts with a time: no lookup');
        } finally {
            foreach (array_keys($added) as $name) {
                unset(self::$receipts[$name]);
            }
            $ids = '{' . implode(',', $added) . '}';
            self::rows('DELETE FROM batch_salg WHERE ordre_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM pos_betalinger WHERE ordre_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM ordrelinjer WHERE ordre_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM ordrer WHERE id = ANY($1::int[])', [$ids]);
        }
    }

    /**
     * The number of scans of batch_salg (sequential and index) so far, or since $since. The page's connection reports
     * its statistics when it ends, so the count is read until it stops changing.
     */
    private function batchSalgReads(?int $since = null): int
    {
        $read = static function (): int {
            self::rows('SELECT pg_stat_clear_snapshot()');
            $r = self::one("SELECT COALESCE(seq_scan, 0) + COALESCE(idx_scan, 0) AS scans FROM pg_stat_user_tables WHERE relname = 'batch_salg' AND schemaname = current_schema()");
            return (int)($r['scans'] ?? 0);
        };
        $count = $read();
        for ($i = 0; $i < 20; $i++) {
            usleep(250000);
            $next = $read();
            if ($next === $count && $i >= 3) {
                break;
            }
            $count = $next;
        }
        return ($since === null) ? $count : $count - $since;
    }

    public function testASavedSortIsStillUsed(): void
    {
        // The cookie written by OK in the search row: sort;nysort;Bondato filter;... (a saved Bonnr sort, ascending).
        $cookie = 'fakturanr;;010126:311226;;;fakturanr;;;;;;;;;;;50;;';
        $this->assertSame(
            $this->names(['old_1126', 'old_1610_a', 'old_1156', 'old_unix_1230', 'new_0905', 'old_1610_b']),
            $this->receiptOrder('', $cookie)
        );
    }

    public function testTheOldDefaultSavedBeforeThisChangeGivesTheNewDefault(): void
    {
        // OK in the search row on origin/master saved the old default «tidspkt desc» (19 fields, no format field).
        $newestFirst = $this->names(['new_0905', 'old_1610_b', 'old_1610_a', 'old_unix_1230', 'old_1156', 'old_1126']);
        $this->assertSame(
            $newestFirst,
            $this->receiptOrder('', 'tidspkt desc;;010126:311226;;;tidspkt desc;;;;;;;;;;;50;;'),
            'a saved old default opens with the newest receipt first'
        );
        // The other saved filters are kept: a saved Bondato filter on 30/10 still shows only that day.
        $this->assertSame(
            $this->names(['new_0905']),
            $this->receiptOrder('', 'tidspkt desc;;301026:301026;;;tidspkt desc;;;;;;;;;;;50;;')
        );
        // A title click from there sorts from the new default, as without a cookie.
        $this->assertSame(
            array_reverse($newestFirst),
            $this->receiptOrder('nysort=fakturadate&sort=' . rawurlencode('fakturadate desc'), 'tidspkt desc;;010126:311226;;;tidspkt desc;;;;;;;;;;;50;;')
        );
        // Saved by OK after this change (format field 2), Tidspkt newest first is the user's own choice and stays.
        $this->assertSame(
            $this->names(['old_1610_b', 'old_1610_a', 'old_unix_1230', 'old_1156', 'old_1126', 'new_0905']),
            $this->receiptOrder('', 'tidspkt desc;;010126:311226;;;tidspkt desc;;;;;;;;;;;50;;;2')
        );
        // Any other sort saved before this change stays too (Tidspkt oldest first).
        $this->assertSame(
            $this->names(['new_0905', 'old_1126', 'old_1156', 'old_unix_1230', 'old_1610_a', 'old_1610_b']),
            $this->receiptOrder('', 'tidspkt;;010126:311226;;;tidspkt;;;;;;;;;;;50;;')
        );
    }

    public function testAnUnknownSortFallsBackToTheDefault(): void
    {
        $expected = $this->names(['new_0905', 'old_1610_b', 'old_1610_a', 'old_unix_1230', 'old_1156', 'old_1126']);
        foreach (['bogus', 'id; drop table ordrer', 'fakturadate desc, (select 1)'] as $sort) {
            $order = $this->receiptOrder('sort=' . rawurlencode($sort), '-');
            if ($sort === 'fakturadate desc, (select 1)') {
                // A known column with junk after it keeps only the column (ascending), as before.
                $this->assertSame(array_reverse($expected), $order, "sort: $sort");
            } else {
                $this->assertSame($expected, $order, "sort: $sort");
            }
        }
    }

    /**
     * Receipts beyond the page's 10000-row limit keep their tidspkt: only the listed rows get the shown HH:MM written
     * back. 10000 newer receipts with higher ids fill the limit, for a sort on Id and for the default sort.
     */
    public function testReceiptsBeyondTheListLimitAreNotWritten(): void
    {
        $item = self::$fx->item();
        $debtor = self::$fx->debtor();
        $excluded = [];
        foreach (['with_sale' => true, 'without_sale' => false] as $name => $withSale) {
            $order = self::$fx->order($debtor, [['item' => $item, 'pris' => 100]], ['art' => 'PO', 'status' => 3, 'ordredate' => '2026-10-01']);
            self::rows("UPDATE ordrer SET fakturadate = '2026-10-01', tidspkt = $1, fakturanr = $2, felt_5 = '1' WHERE id = $3",
                [self::UNIX_TIDSPKT, (string)(5000 + $order['id']), $order['id']]);
            if ($withSale) {
                self::rows("INSERT INTO batch_salg (salgsdate, vare_id, ordre_id, pris, antal, modtime) VALUES ('2026-10-01', $1, $2, 100, 1, '2026-10-01 10:15:00')",
                    [$item['id'], $order['id']]);
            }
            $excluded[$name] = $order['id'];
        }
        $columns = implode(', ', array_map(static fn ($r) => $r['column_name'], self::rows(
            "SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'ordrer' AND column_name <> 'id' ORDER BY ordinal_position"
        )));
        $source = self::$receipts['new_0905'];
        $bulk = self::rows("INSERT INTO ordrer ($columns) SELECT $columns FROM ordrer CROSS JOIN generate_series(1, 10000) WHERE ordrer.id = $1 RETURNING id", [$source]);
        $bulkIds = array_map(static fn ($r) => (int)$r['id'], $bulk);
        try {
            self::assertGreaterThan(max($excluded), min($bulkIds));
            self::rows("UPDATE ordrer SET fakturadate = '2026-10-25', tidspkt = '12:00' WHERE id BETWEEN $1 AND $2", [min($bulkIds), max($bulkIds)]);
            foreach (['sort=' . rawurlencode('id desc'), ''] as $query) {
                $this->page($query, '-');
                foreach ($excluded as $name => $id) {
                    self::assertSame(self::UNIX_TIDSPKT, self::one('SELECT tidspkt FROM ordrer WHERE id = $1', [$id])['tidspkt'], "$name, query '$query'");
                }
            }
            // Listed: sorted on Bondato ascending the two old receipts are inside the limit and get the shown time.
            $this->page('nysort=fakturadate&sort=' . rawurlencode('fakturadate desc'), '-');
            self::assertSame('10:15', self::one('SELECT tidspkt FROM ordrer WHERE id = $1', [$excluded['with_sale']])['tidspkt']);
        } finally {
            self::rows('DELETE FROM ordrer WHERE id BETWEEN $1 AND $2', [min($bulkIds), max($bulkIds)]);
            self::rows('DELETE FROM batch_salg WHERE ordre_id = ANY($1::int[])', ['{' . implode(',', $excluded) . '}']);
            self::rows('DELETE FROM ordrelinjer WHERE ordre_id = ANY($1::int[])', ['{' . implode(',', $excluded) . '}']);
            self::rows('DELETE FROM ordrer WHERE id = ANY($1::int[])', ['{' . implode(',', $excluded) . '}']);
        }
    }

    /** @return array<string, array{string, bool}> layout (grupper USET box3) and whether the Rabat column is shown */
    public static function layouts(): array
    {
        return [
            'side menu, without Rabat' => ['S', false],
            'side menu, with Rabat' => ['S', true],
            'top menu, without Rabat' => ['T', false],
            'top menu, with Rabat' => ['T', true],
        ];
    }

    #[DataProvider('layouts')]
    public function testEveryRowHasTheSameColumnsAndBaIsUnderItsTitle(string $layout, bool $rabat): void
    {
        $this->setLayout($layout);
        $this->setRabatColumn($rabat);
        $xpath = $this->page('', '-');
        $table = $xpath->query("//table[@id='ksGridTable']")->item(0);
        $this->assertNotNull($table, 'the Kassespor table is drawn');
        $headRows = $xpath->query('thead/tr', $table);
        $this->assertSame(2, $headRows->length, 'column titles and the search row');
        $titles = self::cells($headRows->item(0));
        $columns = self::width($titles);
        $this->assertSame($rabat ? 14 : 13, $columns, 'Status .. Byttepenge, ' . ($rabat ? 'Rabat, ' : '') . 'BA');
        $this->assertSame($columns, self::width(self::cells($headRows->item(1))), 'the search row');
        $baColumn = self::columnOf($titles, 'BA');
        $this->assertSame($columns - 1, $baColumn, 'BA is the last column');
        if ($rabat) {
            $this->assertSame($columns - 2, self::columnOf($titles, 'Rabat'));
        } else {
            $this->assertNull(self::columnOf($titles, 'Rabat'));
        }

        $rows = $xpath->query('tbody/tr', $table);
        $this->assertSame(7, $rows->length, 'six receipts, one of them with a second payment line');
        $baValues = 0;
        foreach ($rows as $row) {
            $cells = self::cells($row);
            $this->assertSame($columns, self::width($cells), 'receipt row: ' . trim($row->textContent));
            $column = 0;
            foreach ($cells as $cell) {
                if (preg_match('/^-?[\d.]+,\d\d %$/', trim($cell->textContent))) {
                    $this->assertSame($baColumn, $column, 'the BA value is under BA');
                    $baValues++;
                }
                $column += max(1, (int)$cell->getAttribute('colspan'));
            }
        }
        $this->assertSame(6, $baValues, 'one BA value per receipt');
        foreach ($xpath->query('tfoot/tr', $table) as $row) {
            $this->assertSame($columns, self::width(self::cells($row)), 'sum row: ' . trim($row->textContent));
        }
    }

    /** @return array<string, array{string}> layout (grupper USET box3) */
    public static function allLayouts(): array
    {
        return ['side menu' => ['S'], 'top menu' => ['T'], 'old layout' => ['']];
    }

    /**
     * The filter fields have no inline width; the page's style gives them one. Every field in the filter row, and every
     * column title, must be reached by that style in each layout, also the old one where the rows are in tbody.
     */
    #[DataProvider('allLayouts')]
    public function testTheFilterFieldsAndTitlesGetTheirStyleInEveryLayout(string $layout): void
    {
        $this->setLayout($layout);
        $xpath = $this->page('', '-');
        $rules = [];
        foreach ($xpath->query('//style') as $style) {
            preg_match_all('/([^{}]+)\{([^}]*)\}/', $style->textContent, $m, PREG_SET_ORDER);
            foreach ($m as [, $selectors, $declarations]) {
                foreach (explode(',', $selectors) as $selector) {
                    $rules[] = [trim($selector), preg_replace('/\s+/', '', $declarations)];
                }
            }
        }
        $sizing = array_values(array_filter($rules, static fn ($r) => str_contains($r[1], 'min-width:100%')));
        $this->assertNotEmpty($sizing, 'a style rule sizes the filter fields');
        $fields = $xpath->query("//table[@id='ksGridTable']//tr[contains(concat(' ', @class, ' '), ' ksSearch ')]//*[contains(concat(' ', @class, ' '), ' inputbox ')]");
        $this->assertSame(11, $fields->length, 'the filter row\'s fields');
        foreach ($fields as $field) {
            $matched = array_filter($sizing, static fn ($r) => self::selectorMatches($r[0], $field));
            $this->assertNotEmpty($matched, 'the sizing rule reaches the field ' . $field->getAttribute('name'));
            $this->assertDoesNotMatchRegularExpression('/width\s*:/i', (string)$field->getAttribute('style'), 'no inline width: ' . $field->getAttribute('name'));
        }
        $padding = array_values(array_filter($rules, static fn ($r) => str_contains($r[1], 'padding-top:20px')));
        $titles = $xpath->query("//table[@id='ksGridTable']//tr[contains(concat(' ', @class, ' '), ' ksTitles ')]/th");
        $this->assertGreaterThanOrEqual(13, $titles->length, 'the column titles');
        foreach ($titles as $title) {
            $this->assertNotEmpty(array_filter($padding, static fn ($r) => self::selectorMatches($r[0], $title)), 'the title style reaches ' . trim($title->textContent));
        }
    }

    /**
     * Whether a CSS selector made of descendant parts like `#id`, `tag`, `tag.class` or `.class` matches $element.
     */
    private static function selectorMatches(string $selector, DOMElement $element): bool
    {
        $parts = preg_split('/\s+/', trim($selector));
        $node = $element;
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            while ($node instanceof DOMElement && !self::partMatches($parts[$i], $node)) {
                if ($i === count($parts) - 1) {
                    return false; // the last part must match the element itself
                }
                $node = $node->parentNode;
            }
            if (!$node instanceof DOMElement) {
                return false;
            }
            $node = $node->parentNode;
        }
        return true;
    }

    private static function partMatches(string $part, DOMElement $node): bool
    {
        if (!preg_match('/^([a-z]*)(?:#([\w-]+))?((?:\.[\w-]+)*)$/i', $part, $m)) {
            return false;
        }
        if ($m[1] !== '' && strtolower($node->nodeName) !== strtolower($m[1])) {
            return false;
        }
        if (($m[2] ?? '') !== '' && $node->getAttribute('id') !== $m[2]) {
            return false;
        }
        $classes = preg_split('/\s+/', trim($node->getAttribute('class')));
        foreach (array_filter(explode('.', $m[3] ?? '')) as $class) {
            if (!in_array($class, $classes, true)) {
                return false;
            }
        }
        return true;
    }

    public function testColumnTitlesHaveNoFixedPixelWidths(): void
    {
        $xpath = $this->page('', '-');
        foreach ($xpath->query("//table[@id='ksGridTable']/thead/tr/*") as $cell) {
            $this->assertDoesNotMatchRegularExpression('/width\s*:\s*\d+px/i', (string)$cell->getAttribute('style'), trim($cell->textContent));
            $this->assertSame('', (string)$cell->getAttribute('width'), trim($cell->textContent));
        }
    }

    /**
     * The receipts' names in the order the page lists them, read from the Id links of the receipt rows.
     *
     * @return list<string>
     */
    private function receiptOrder(string $query, string $cookie): array
    {
        $byId = array_flip(self::$receipts);
        $names = [];
        foreach ($this->page($query, $cookie)->query("//table[@id='ksGridTable']/tbody/tr/td[2]/a[contains(@href, 'ordre.php?id=')]") as $link) {
            $names[] = $byId[(int)trim($link->textContent)] ?? ('id ' . trim($link->textContent));
        }
        return $names;
    }

    /** @param list<string> $names @return list<string> */
    private function names(array $names): array
    {
        return $names;
    }

    private function page(string $query, string $cookie): DOMXPath
    {
        $res = self::runChild('run_kassespor_page.php', [CharacterizationEnv::sessionId(), $query, $cookie]);
        $this->assertStringContainsString('ksGridTable', $res['stdout'], "the page is drawn.\nstderr: {$res['stderr']}");
        foreach (explode("\n", $res['stderr']) as $line) {
            if (preg_match('/^chartest-diagnostic: (.*) in ([\w.]+):\d+$/', $line, $m)) {
                $this->assertContains("$m[1] in $m[2]", self::LEGACY_DIAGNOSTICS, "a PHP diagnostic the page did not have before: $line");
            }
        }
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $res['stdout']);
        libxml_clear_errors();
        return new DOMXPath($doc);
    }

    /** @return list<DOMElement> the row's td/th cells */
    private static function cells(DOMNode $row): array
    {
        $cells = [];
        foreach ($row->childNodes as $node) {
            if ($node instanceof DOMElement && in_array(strtolower($node->nodeName), ['td', 'th'], true)) {
                $cells[] = $node;
            }
        }
        return $cells;
    }

    /** @param list<DOMElement> $cells the number of columns the cells span */
    private static function width(array $cells): int
    {
        $width = 0;
        foreach ($cells as $cell) {
            $width += max(1, (int)$cell->getAttribute('colspan'));
        }
        return $width;
    }

    /** @param list<DOMElement> $cells the column (from 0) of the cell whose text is $text, or null */
    private static function columnOf(array $cells, string $text): ?int
    {
        $column = 0;
        foreach ($cells as $cell) {
            if (trim($cell->textContent) === $text) {
                return $column;
            }
            $column += max(1, (int)$cell->getAttribute('colspan'));
        }
        return null;
    }

    /** The Rabat column is shown when a discount item is set (DIV 3 box2) and sets are on (POS 2 box12). */
    private function setRabatColumn(bool $on): void
    {
        if (!self::one("SELECT id FROM grupper WHERE art = 'DIV' AND kodenr = '3'")) {
            self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, box2) VALUES ('Div', 'DIV', '3', '')");
        }
        if (!self::one("SELECT id FROM grupper WHERE art = 'POS' AND kodenr = '2' AND fiscal_year = $1", [self::$regnaar])) {
            self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, fiscal_year, box12) VALUES ('POS', 'POS', '2', $1, '')", [self::$regnaar]);
        }
        $item = $on ? (string)self::$fx->item()['id'] : '';
        self::rows("UPDATE grupper SET box2 = $1 WHERE art = 'DIV' AND kodenr = '3'", [$item]);
        self::rows("UPDATE grupper SET box12 = $1 WHERE art = 'POS' AND kodenr = '2' AND fiscal_year = $2", [$on ? 'on' : '', self::$regnaar]);
    }

    /** Give every user the layout $box3 (grupper USET box3: 'S' side menu, 'T' top menu, '' the old layout). */
    private function setLayout(string $box3): void
    {
        if (!self::one("SELECT id FROM grupper WHERE art = 'USET'")) {
            $this->page('', '-'); // online.php creates the user's USET row on the first page view
        }
        self::rows("UPDATE grupper SET box3 = $1 WHERE art = 'USET'", [$box3]);
    }
}
