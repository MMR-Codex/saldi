<?php
// tests/characterization/includes/BatchStockStatusRepairTest.test.php
//
// SST-1029: before SST-960 a sale of an item with batch control was taken off lagerstatus twice, so lagerstatus
// is too low on existing ledgers. includes/opdat_func/repairBatchStockStatus.php (called from betweenUpdates.php)
// sets lagerstatus per warehouse and variant to the rest of the item's batches there, once, and only where the
// batches' rest equals varer.beholdning. Other items are left alone and listed in the flag system/batch_stock_status.
//
// Each run is a child process (support/run_batch_stock_repair.php), i.e. one login. The tests share one tenant, so
// each test removes the flag before it runs the repair and only asserts on its own items. All data is made up.
//
// Requires the docker-compose stack (or SALDI_CHAR_PG* pointing at a PostgreSQL) - skips cleanly otherwise.
//
// History:
// 20261217 CL/MMR SST-1029 Created.
// 20261217 CL/MMR SST-1029 Codex round 1: a stock transfer committed while the repair reads (two connections, made deterministic with a table lock).
// 20261217 CL/MMR SST-1029 Review (PR #1413): the flag names the repaired items with their figures before and after.
// 20261220 CL/MMR SST-1029 Review (PR #1413): the sales get their batch's warehouse, so opening the item card keeps the repair; old credit notes too.
//                 A quantity that is not a number (NaN) leaves the sales alone, and a long sales history fits a small memory limit (Codex).
//                 40.000 items with batch control fit a small memory limit too; a failure on the last page rolls back the first (Codex).
// 20261222 CL/SZ SST-1029 Review (PR #1413): an item whose sales disagree with its batches' rest per warehouse keeps its lagerstatus and is listed, also when no sale moves.
//                batch() buys as many as its rest, so the fixture's batches add up, and the simulated transfer writes the batch_salg row lagerflyt.php writes.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class BatchStockStatusRepairTest extends CharacterizationTestCase
{
    /** An item group with stock and batch control, copied from the fixture's stock group. */
    private static int $batchGroup = 0;

    private string $log = '';

    protected function setUp(): void
    {
        $this->log = (string)tempnam(sys_get_temp_dir(), 'sst1029');
    }

    protected function tearDown(): void
    {
        if (is_file($this->log)) {
            unlink($this->log);
        }
    }

    /** A stock item in an item group with batch control, with $stock on the item card. */
    private function batchItem(float $stock): array
    {
        $item = self::$fx->item(['beholdning' => $stock, 'kostpris' => 50.00]);
        if (self::$batchGroup === 0) {
            $from = self::one("SELECT * FROM grupper WHERE art = 'VG' AND kodenr::text = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$regnaar]);
            unset($from['id']);
            $from['kodenr'] = (string)(9340 + random_int(0, 99));
            $from['beskrivelse'] = 'Batch-kontrol (test)';
            $from['box9'] = 'on';
            $cols = array_keys($from);
            $marks = implode(', ', array_map(fn (int $i): string => '$' . ($i + 1), array_keys($cols)));
            self::rows('INSERT INTO grupper (' . implode(', ', $cols) . ") VALUES ($marks)", array_values($from));
            self::$batchGroup = (int)$from['kodenr'];
        }
        self::rows('UPDATE varer SET gruppe = $1 WHERE id = $2', [self::$batchGroup, $item['id']]);
        $item['gruppe'] = self::$batchGroup;
        return $item;
    }

    /**
     * A batch of the item with $rest left (null: a purchase not received yet, with no antal either, as batch_salg() makes one
     * for a reservation). It buys as many as are left, so with no sales bought minus sold is the rest, as the repair checks.
     */
    private static function batch(array $item, ?float $rest, ?int $warehouse = 1, int $variant = 0): void
    {
        self::rows('INSERT INTO batch_kob (vare_id, variant_id, lager, antal, rest, kobsdate) VALUES ($1, $2, $3, $4, $5, now())',
            [$item['id'], $variant, $warehouse, $rest, $rest]);
    }

    /** A lagerstatus row of the item; returns its id. */
    private static function statusRow(array $item, float $stock, ?int $warehouse = 1, int $variant = 0): int
    {
        return (int)self::one('INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, $2, $3, $4) RETURNING id',
            [$item['id'], $variant, $warehouse, $stock])['id'];
    }

    private static function stockOf(int $statusId): float
    {
        return (float)self::one('SELECT beholdning FROM lagerstatus WHERE id = $1', [$statusId])['beholdning'];
    }

    /** One login running the repair, as betweenUpdates.php does; the flag is removed first unless $keepFlag. */
    private function repair(bool $keepFlag = false): string
    {
        if (!$keepFlag) {
            self::rows("DELETE FROM settings WHERE var_grp = 'system' AND var_name = 'batch_stock_status'");
        }
        return $this->runChildJson('run_batch_stock_repair.php', [$this->log, CharacterizationEnv::testDb()])['result'];
    }

    private static function flagDescription(): string
    {
        $flag = self::one("SELECT var_description FROM settings WHERE var_grp = 'system' AND var_name = 'batch_stock_status'");
        self::assertNotNull($flag, 'the flag system/batch_stock_status is written');
        return (string)$flag['var_description'];
    }

    public function test_a_sale_taken_off_twice_before_sst960_is_repaired_from_the_batches(): void
    {
        $item = $this->batchItem(0.0);
        $purchase = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => $item, 'antal' => 10, 'pris' => 100.00]]);
        self::rows("UPDATE ordrelinjer SET leveres = 10, batch_batch_no = 'BATCH-' || id WHERE ordre_id = $1 AND vare_id > 0", [$purchase['id']]);
        self::runChild('run_modtag_page.php', [$purchase['id'], CharacterizationEnv::sessionId()]);
        $sale = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 4]]);
        $this->runChildJson('run_order_lifecycle.php', ['deliver', $sale['id'], 4, CharacterizationEnv::testDb()]);
        $row = self::one('SELECT id, beholdning FROM lagerstatus WHERE vare_id = $1', [$item['id']]);
        $this->assertEqualsWithDelta(6.0, (float)$row['beholdning'], 0.001, 'with SST-960 the sale is counted once');
        // What batch_salg_lev() did before SST-960: the 4 taken off lagerstatus a second time.
        self::rows('UPDATE lagerstatus SET beholdning = beholdning - 4 WHERE id = $1', [$row['id']]);

        $this->assertSame('done', $this->repair());

        $this->assertEqualsWithDelta(6.0, self::stockOf((int)$row['id']), 0.001, 'lagerstatus is the rest of the batch again');
        $this->assertEqualsWithDelta(6.0, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning'], 0.001, 'the item card is not touched');
        $this->assertMatchesRegularExpression('/item ' . preg_quote($item['varenr'], '/') . " \\(vare_id {$item['id']}\\) id {$row['id']} 2(\\.0+)? -> 6(\\.0+)?/", (string)file_get_contents($this->log), 'the change is logged');
    }

    public function test_each_warehouse_and_variant_gets_the_rest_of_its_own_batches(): void
    {
        $item = $this->batchItem(14.0);
        self::batch($item, 5.0, 1);
        self::batch($item, 1.0, 1);
        self::batch($item, 3.0, 2);
        self::batch($item, 4.0, 2, 7);
        self::batch($item, 1.0, 2, 7);
        $first = self::statusRow($item, 2.0, 1);
        $second = self::statusRow($item, 3.0, 2);
        $variant = self::statusRow($item, -1.0, 2, 7);

        $this->assertSame('done', $this->repair());

        $this->assertEqualsWithDelta(6.0, self::stockOf($first), 0.001, 'warehouse 1: 5 + 1');
        $this->assertEqualsWithDelta(3.0, self::stockOf($second), 0.001, 'warehouse 2 was right and stays');
        $this->assertEqualsWithDelta(5.0, self::stockOf($variant), 0.001, 'warehouse 2, variant 7: 4 + 1');
        $this->assertMatchesRegularExpression('/Repaired: (.*, )?' . preg_quote($item['varenr'], '/')
            . ' \\(lager 1 2(\\.0+)? -> 6(\\.0+)?; lager 2 variant 7 -1(\\.0+)? -> 5(\\.0+)?\\)/', self::flagDescription(),
            'the flag names the repaired item with its figures before and after, per warehouse');
    }

    public function test_no_warehouse_counts_as_warehouse_1_and_the_row_keeps_its_number(): void
    {
        $item = $this->batchItem(7.0);
        self::batch($item, 4.0, null);
        self::batch($item, 2.0, 0);
        self::batch($item, 1.0, 1);
        $row = self::statusRow($item, 1.0, 0);

        $this->assertSame('done', $this->repair());

        $this->assertEqualsWithDelta(7.0, self::stockOf($row), 0.001, 'batches without a warehouse count as warehouse 1');
        $this->assertSame(0, (int)self::one('SELECT lager FROM lagerstatus WHERE id = $1', [$row])['lager'], 'the row stays on warehouse 0');
    }

    public function test_a_warehouse_without_rest_gets_0_and_a_purchase_not_received_does_not_count(): void
    {
        $item = $this->batchItem(4.0);
        self::batch($item, 4.0, 1);
        self::batch($item, null, 2);
        $first = self::statusRow($item, 1.0, 1);
        $second = self::statusRow($item, 3.0, 2);

        $this->assertSame('done', $this->repair());

        $this->assertEqualsWithDelta(4.0, self::stockOf($first), 0.001);
        $this->assertEqualsWithDelta(0.0, self::stockOf($second), 0.001, 'no batch has rest in warehouse 2');
    }

    public function test_an_item_whose_batches_do_not_match_the_item_card_is_left_alone_and_listed(): void
    {
        $item = $this->batchItem(9.0);
        self::batch($item, 6.0, 1);
        $row = self::statusRow($item, 2.0, 1);

        $this->assertSame('done', $this->repair());

        $this->assertEqualsWithDelta(2.0, self::stockOf($row), 0.001, 'not touched');
        $this->assertStringContainsString($item['varenr'], self::flagDescription(), 'listed for a manual check');
        $this->assertMatchesRegularExpression('/item ' . preg_quote($item['varenr'], '/') . " \\(vare_id {$item['id']}\\) left alone: the batches' rest 6 is not the item card's 9(\\.0+)?/", (string)file_get_contents($this->log));
    }

    public function test_an_item_with_two_rows_for_a_warehouse_with_stock_is_left_alone_and_listed(): void
    {
        $item = $this->batchItem(6.0);
        self::batch($item, 4.0, 1);
        self::batch($item, 2.0, 2);
        $first = self::statusRow($item, 1.0, 1);
        $double = self::statusRow($item, 1.0, 1);
        $second = self::statusRow($item, 1.0, 2);

        $this->assertSame('done', $this->repair());

        $this->assertEqualsWithDelta(1.0, self::stockOf($first), 0.001);
        $this->assertEqualsWithDelta(1.0, self::stockOf($double), 0.001);
        $this->assertEqualsWithDelta(1.0, self::stockOf($second), 0.001, 'nothing of the item is changed, not even warehouse 2');
        $this->assertStringContainsString($item['varenr'], self::flagDescription());
    }

    public function test_an_item_with_stock_in_a_warehouse_without_a_row_is_left_alone_and_listed(): void
    {
        $item = $this->batchItem(5.0);
        self::batch($item, 3.0, 1);
        self::batch($item, 2.0, 3);
        $row = self::statusRow($item, 1.0, 1);

        $this->assertSame('done', $this->repair());

        $this->assertEqualsWithDelta(1.0, self::stockOf($row), 0.001);
        $this->assertNull(self::one('SELECT id FROM lagerstatus WHERE vare_id = $1 AND lager = 3', [$item['id']]), 'no row is made');
        $this->assertStringContainsString($item['varenr'], self::flagDescription());
    }

    public function test_an_item_without_batch_control_is_not_touched(): void
    {
        $item = self::$fx->item(['beholdning' => 8.0]);
        self::batch($item, 8.0, 1);
        $row = self::statusRow($item, 3.0, 1);

        $this->assertSame('done', $this->repair());

        $this->assertEqualsWithDelta(3.0, self::stockOf($row), 0.001);
        $this->assertStringNotContainsString($item['varenr'], self::flagDescription());
    }

    public function test_a_second_run_changes_nothing_and_the_flag_stops_it(): void
    {
        $item = $this->batchItem(5.0);
        self::batch($item, 5.0, 1);
        $row = self::statusRow($item, 1.0, 1);
        $this->assertSame('done', $this->repair());
        $this->assertEqualsWithDelta(5.0, self::stockOf($row), 0.001);

        // With the flag kept, the next login does nothing at all, even where something would be repaired.
        self::rows('UPDATE lagerstatus SET beholdning = 1 WHERE id = $1', [$row]);
        $this->assertSame('done', $this->repair(true));
        $this->assertEqualsWithDelta(1.0, self::stockOf($row), 0.001, 'the flag says it has run');

        // Without the flag, a run over repaired figures changes nothing of the item.
        self::rows('UPDATE lagerstatus SET beholdning = 5 WHERE id = $1', [$row]);
        file_put_contents($this->log, '');
        $this->assertSame('done', $this->repair());
        $this->assertEqualsWithDelta(5.0, self::stockOf($row), 0.001);
        $this->assertStringNotContainsString("item {$item['varenr']} ", (string)file_get_contents($this->log), 'nothing to log for the item');
    }

    /**
     * Moves 1 of the item from warehouse 1 to warehouse 2 in one transaction on a second connection, as a stock transfer
     * (lager/lagerflyt.php) does, while a login runs the repair. The transfer holds lagerstatus locked, so the repair
     * has read varer and batch_kob before the transfer commits and reads lagerstatus after it.
     *
     * @return string The repair's result.
     */
    private function repairDuringTransfer(array $item, int $batchId, int $statusId): string
    {
        self::rows("DELETE FROM settings WHERE var_grp = 'system' AND var_name = 'batch_stock_status'");
        $transfer = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        $watch = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        try {
            CharacterizationEnv::rows($transfer, 'BEGIN');
            CharacterizationEnv::rows($transfer, 'LOCK TABLE lagerstatus IN ACCESS EXCLUSIVE MODE');
            CharacterizationEnv::rows($transfer, 'UPDATE batch_kob SET rest = rest - 1 WHERE id = $1', [$batchId]);
            // lagerflyt.php also writes a batch_salg row without order or line for the units leaving.
            CharacterizationEnv::rows($transfer, 'INSERT INTO batch_salg (batch_kob_id, vare_id, linje_id, ordre_id, salgsdate, antal, lager, variant_id) VALUES ($1, $2, 0, 0, now(), 1, 1, 0)', [$batchId, $item['id']]);
            CharacterizationEnv::rows($transfer, 'INSERT INTO batch_kob (vare_id, variant_id, lager, antal, rest, kobsdate) VALUES ($1, 0, 2, 1, 1, now())', [$item['id']]);
            CharacterizationEnv::rows($transfer, 'UPDATE lagerstatus SET beholdning = beholdning - 1 WHERE id = $1', [$statusId]);
            CharacterizationEnv::rows($transfer, 'INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, 0, 2, 1)', [$item['id']]);

            $errFile = tmpfile();
            $child = proc_open([PHP_BINARY, __DIR__ . '/../support/run_batch_stock_repair.php', $this->log, CharacterizationEnv::testDb()],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errFile], $pipes);
            $this->assertIsResource($child);
            fclose($pipes[0]);
            $waiting = false;
            for ($i = 0; $i < 200 && !$waiting; $i++) {
                usleep(50000);
                $waiting = CharacterizationEnv::one($watch, "SELECT pid FROM pg_stat_activity WHERE datname = current_database()
                    AND wait_event_type = 'Lock' AND query LIKE '%FROM lagerstatus WHERE vare_id IN%'") !== null;
            }
            CharacterizationEnv::rows($transfer, 'COMMIT');
            $stdout = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($child);
            rewind($errFile);
            $stderr = (string)stream_get_contents($errFile);
            fclose($errFile);
            $this->assertTrue($waiting, "the repair waits on the transfer's lock after reading the batches.\nstdout: $stdout\nstderr: $stderr");
            $lines = array_values(array_filter(explode("\n", trim($stdout))));
            $json = $lines !== [] ? json_decode(end($lines), true) : null;
            $this->assertIsArray($json, "stdout: $stdout\nstderr: $stderr");
            return $json['result'];
        } finally {
            pg_close($transfer);
            pg_close($watch);
        }
    }

    /** @return array<int, float> lagerstatus by warehouse */
    private static function split(array $item): array
    {
        $out = [];
        foreach (self::rows('SELECT lager, sum(beholdning) AS b FROM lagerstatus WHERE vare_id = $1 GROUP BY lager ORDER BY lager', [$item['id']]) as $r) {
            $out[(int)$r['lager']] = (float)$r['b'];
        }
        return $out;
    }

    public function test_a_transfer_committed_while_the_repair_reads_leaves_a_right_split_alone(): void
    {
        $item = $this->batchItem(6.0);
        self::batch($item, 6.0, 1);
        $batchId = (int)self::one('SELECT max(id) AS id FROM batch_kob WHERE vare_id = $1', [$item['id']])['id'];
        $row = self::statusRow($item, 6.0, 1);

        $this->assertSame('done', $this->repairDuringTransfer($item, $batchId, $row));

        $this->assertEquals([1 => 5.0, 2 => 1.0], self::split($item), 'the transfer stands: 5 and 1, as the batches say');
    }

    public function test_a_transfer_on_a_row_the_repair_writes_rolls_it_back_and_the_next_login_repairs_it(): void
    {
        $item = $this->batchItem(6.0);
        self::batch($item, 6.0, 1);
        $batchId = (int)self::one('SELECT max(id) AS id FROM batch_kob WHERE vare_id = $1', [$item['id']])['id'];
        $row = self::statusRow($item, 2.0, 1);

        $this->assertSame('failed', $this->repairDuringTransfer($item, $batchId, $row));

        $this->assertEquals([1 => 1.0, 2 => 1.0], self::split($item), 'nothing of the repair is kept');
        $this->assertNull(self::one("SELECT id FROM settings WHERE var_grp = 'system' AND var_name = 'batch_stock_status'"), 'no flag: the next login tries again');

        $this->assertSame('done', $this->repair());
        $this->assertEquals([1 => 5.0, 2 => 1.0], self::split($item), 'the next login repairs it from the batches');
    }

    public function test_a_login_that_finds_the_flag_does_not_wait_for_the_lock(): void
    {
        self::rows("DELETE FROM settings WHERE var_grp = 'system' AND var_name = 'batch_stock_status'");
        self::rows("INSERT INTO settings (var_name, var_grp, var_value, var_description, user_id) VALUES ('batch_stock_status', 'system', '20261217', 'done by another login', 0)");
        self::one("SELECT pg_advisory_lock(hashtext('saldi_batch_stock_status')) AS l");
        try {
            $child = CharacterizationEnv::runChild(__DIR__ . '/../support/run_batch_stock_repair.php', [$this->log, CharacterizationEnv::testDb()]);
        } finally {
            self::one("SELECT pg_advisory_unlock(hashtext('saldi_batch_stock_status')) AS l");
        }
        $this->assertStringContainsString('"result":"done"', $child['stdout'], 'the flag is read before the lock is asked for');
        $this->assertSame('done by another login', self::flagDescription());
    }

    /**
     * Review of PR #1413: an item in two warehouses (5 bought into warehouse 1, 4 into warehouse 2), with 3 sold from the
     * batch in warehouse 2 on a sale line, saved as batch_salg_lev() saved it before SST-1004: without a warehouse.
     * Warehouses 1 and 2 exist (grupper art 'LG') while $test runs.
     *
     * @param callable(array $item, int $batchOne, int $batchTwo, int $saleLine): void $test
     */
    private function soldFromWarehouseTwo(float $cardStock, float $restTwo, callable $test, float $soldRowQty = 3.0): void
    {
        $item = $this->batchItem($cardStock);
        $batch = [];
        foreach ([1 => [5, 5.0], 2 => [4, $restTwo]] as $lager => [$antal, $rest]) {
            $batch[$lager] = (int)self::one(
                'INSERT INTO batch_kob (vare_id, variant_id, lager, antal, rest, kobsdate) VALUES ($1, 0, $2, $3, $4, now()) RETURNING id',
                [$item['id'], $lager, $antal, $rest]
            )['id'];
            self::rows("INSERT INTO grupper (beskrivelse, kodenr, art, box1, fiscal_year) VALUES ($1, $2, 'LG', '', $3)", ["Lager $lager (SST-1029 test)", $lager, self::$regnaar]);
        }
        $sale = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 3]], ['status' => 3]);
        $saleLine = (int)self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0', [$sale['id']])['id'];
        self::rows(
            'INSERT INTO batch_salg (batch_kob_id, vare_id, linje_id, ordre_id, salgsdate, antal, variant_id) VALUES ($1, $2, $3, $4, now(), $5, 0)',
            [$batch[2], $item['id'], $saleLine, $sale['id'], $soldRowQty]
        );
        try {
            $test($item, $batch[1], $batch[2], $saleLine);
        } finally {
            self::rows("DELETE FROM grupper WHERE art = 'LG' AND beskrivelse LIKE '% (SST-1029 test)'");
        }
    }

    /** lagerstatus of the item in a warehouse. */
    private static function stockIn(array $item, int $lager): float
    {
        return (float)self::one('SELECT COALESCE(sum(beholdning), 0) AS b FROM lagerstatus WHERE vare_id = $1 AND lager = $2', [$item['id'], $lager])['b'];
    }

    /** lagerstatus in warehouses 1 and 2, then again after opening the item card (lager/varekort.php), which recounts it. */
    private function assertSplitSurvivesTheItemCard(array $item, float $one, float $two, string $case): void
    {
        $this->assertEqualsWithDelta($one, self::stockIn($item, 1), 0.001, "$case, after the repair: warehouse 1");
        $this->assertEqualsWithDelta($two, self::stockIn($item, 2), 0.001, "$case, after the repair: warehouse 2");
        $out = $this->runChildJson('run_varekort_page.php', ['id=' . $item['id'], '', CharacterizationEnv::sessionId()]);
        $this->assertStringContainsString('lagerid[2]', (string)$out['html'], 'the card shows both warehouses');
        $this->assertEqualsWithDelta($one, self::stockIn($item, 1), 0.001, "$case, after opening the item card: warehouse 1");
        $this->assertEqualsWithDelta($two, self::stockIn($item, 2), 0.001, "$case, after opening the item card: warehouse 2");
    }

    public function test_a_sale_from_warehouse_2_taken_off_twice_stays_repaired_when_the_item_card_is_opened(): void
    {
        $this->soldFromWarehouseTwo(6.0, 1.0, function (array $item, int $one, int $two, int $saleLine): void {
            // Before SST-960: taken off warehouse 1 by linjeopdat() and once more by batch_salg_lev().
            self::statusRow($item, -1.0, 1);
            self::statusRow($item, 4.0, 2);

            $this->assertSame('done', $this->repair());

            $this->assertSame('2', (string)self::one('SELECT lager FROM batch_salg WHERE linje_id = $1', [$saleLine])['lager'], "the sale is on its batch's warehouse");
            $this->assertSplitSurvivesTheItemCard($item, 5.0, 1.0, 'sale of 3 taken off twice');
            $this->assertMatchesRegularExpression('/item ' . preg_quote($item['varenr'], '/') . " \\(vare_id {$item['id']}\\) sales 1 from lager null to 2/", (string)file_get_contents($this->log), 'the move is logged');
        });
    }

    public function test_a_sale_from_warehouse_2_whose_stock_was_already_right_stays_right_when_the_item_card_is_opened(): void
    {
        $this->soldFromWarehouseTwo(6.0, 1.0, function (array $item, int $one, int $two, int $saleLine): void {
            self::statusRow($item, 5.0, 1);
            self::statusRow($item, 1.0, 2);
            // The item card has been opened once already: it set the missing warehouse to 1.
            self::rows('UPDATE batch_salg SET lager = 1 WHERE linje_id = $1', [$saleLine]);

            $this->assertSame('done', $this->repair());

            $this->assertSplitSurvivesTheItemCard($item, 5.0, 1.0, 'lagerstatus already right');
        });
    }

    public function test_an_old_credit_note_goes_to_the_warehouse_of_the_batch_it_was_put_back_on(): void
    {
        $this->soldFromWarehouseTwo(7.0, 2.0, function (array $item, int $one, int $two, int $saleLine): void {
            // Before SST-960 krediter() put the 1 back on the batch of the credited line's last sale row and saved its own
            // row without a batch and without a warehouse.
            $note = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => -1]], ['art' => 'DK', 'status' => 3]);
            $noteLine = (int)self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0', [$note['id']])['id'];
            self::rows('UPDATE ordrelinjer SET kred_linje_id = $1 WHERE id = $2', [$saleLine, $noteLine]);
            self::rows(
                'INSERT INTO batch_salg (vare_id, linje_id, ordre_id, salgsdate, antal, variant_id) VALUES ($1, $2, $3, now(), -1, 0)',
                [$item['id'], $noteLine, $note['id']]
            );
            self::statusRow($item, 3.0, 1);
            self::statusRow($item, 4.0, 2);

            $this->assertSame('done', $this->repair());

            $this->assertSame('2', (string)self::one('SELECT lager FROM batch_salg WHERE linje_id = $1', [$noteLine])['lager'], 'the credit note is on the batch it went back on');
            $this->assertEmpty(self::one('SELECT batch_kob_id FROM batch_salg WHERE linje_id = $1', [$noteLine])['batch_kob_id'], 'only the warehouse is set');
            $this->assertSplitSurvivesTheItemCard($item, 5.0, 2.0, 'sale of 3 and an old credit note of 1');
        });
    }

    public function test_sales_that_do_not_add_up_to_the_batches_rest_keep_their_warehouse_and_the_item_is_listed(): void
    {
        // The batch in warehouse 2 has 4 bought and 1 left, but its sale row says 2: the rows are not trusted.
        $this->soldFromWarehouseTwo(6.0, 1.0, function (array $item, int $one, int $two, int $saleLine): void {
            $first = self::statusRow($item, -1.0, 1);
            self::statusRow($item, 4.0, 2);

            $this->assertSame('done', $this->repair());

            $this->assertNull(self::one('SELECT lager FROM batch_salg WHERE linje_id = $1', [$saleLine])['lager'], 'the sale keeps its warehouse');
            $this->assertEqualsWithDelta(-1.0, self::stockOf($first), 0.001, 'lagerstatus is left alone too: the item card would count it back from the sales');
            $this->assertDoesNotMatchRegularExpression('/Repaired: (.*, )?' . preg_quote($item['varenr'], '/') . ' /', self::flagDescription(), 'not called repaired');
            $this->assertMatchesRegularExpression('/Left alone: (.*, )?' . preg_quote($item['varenr'], '/') . '/', self::flagDescription(), 'listed for a manual check');
            $this->assertMatchesRegularExpression('/item ' . preg_quote($item['varenr'], '/') . " \\(vare_id {$item['id']}\\) sales left alone: bought minus sold is not the batches' rest in warehouse 2/", (string)file_get_contents($this->log));
        }, 2.0);
    }

    /**
     * Review of PR #1413: the sales are already on their batch's warehouse, so none moves, but the batches' rests (5/5)
     * disagree with them (bought 10/10, sold 8/2). Setting lagerstatus to 5/5 would not last: the item card counts 2/8.
     */
    public function test_sales_on_their_own_warehouse_that_disagree_with_the_rests_leave_lagerstatus_alone(): void
    {
        $item = $this->batchItem(10.0);
        $batch = [];
        foreach ([1, 2] as $lager) {
            $batch[$lager] = (int)self::one(
                'INSERT INTO batch_kob (vare_id, variant_id, lager, antal, rest, kobsdate) VALUES ($1, 0, $2, 10, 5, now()) RETURNING id',
                [$item['id'], $lager]
            )['id'];
        }
        foreach ([1 => 8, 2 => 2] as $lager => $antal) {
            self::rows(
                'INSERT INTO batch_salg (batch_kob_id, vare_id, linje_id, ordre_id, salgsdate, antal, lager, variant_id) VALUES ($1, $2, 0, 0, now(), $3, $4, 0)',
                [$batch[$lager], $item['id'], $antal, $lager]
            );
        }
        $one = self::statusRow($item, 2.0, 1);
        $two = self::statusRow($item, 8.0, 2);

        $this->assertSame('done', $this->repair());

        $this->assertEqualsWithDelta(2.0, self::stockOf($one), 0.001, 'warehouse 1 keeps the figure the sales give');
        $this->assertEqualsWithDelta(8.0, self::stockOf($two), 0.001, 'warehouse 2 keeps the figure the sales give');
        $flag = self::flagDescription();
        $this->assertMatchesRegularExpression('/Left alone: (.*, )?' . preg_quote($item['varenr'], '/') . '/', $flag, 'listed for a manual check');
        $this->assertDoesNotMatchRegularExpression('/Repaired: (.*, )?' . preg_quote($item['varenr'], '/') . ' /', $flag, 'not called repaired');
        $this->assertMatchesRegularExpression('/item ' . preg_quote($item['varenr'], '/') . " \\(vare_id {$item['id']}\\) left alone: its sales do not add up/", (string)file_get_contents($this->log));
    }

    public function test_a_second_run_does_not_move_the_sales_again(): void
    {
        $this->soldFromWarehouseTwo(6.0, 1.0, function (array $item, int $one, int $two, int $saleLine): void {
            self::statusRow($item, 5.0, 1);
            self::statusRow($item, 1.0, 2);
            $this->assertSame('done', $this->repair());
            file_put_contents($this->log, '');

            $this->assertSame('done', $this->repair());

            $this->assertSame('2', (string)self::one('SELECT lager FROM batch_salg WHERE linje_id = $1', [$saleLine])['lager']);
            $this->assertStringNotContainsString("(vare_id {$item['id']}) sales", (string)file_get_contents($this->log), 'nothing to move the second time');
        });
    }

    public function test_a_rest_that_is_not_a_number_leaves_the_sales_alone(): void
    {
        // Warehouse 2: 4 bought, 4 sold, and a rest that is not a number; read as 0 it would look as if it added up.
        $this->soldFromWarehouseTwo(5.0, 0.0, function (array $item, int $one, int $two, int $saleLine): void {
            self::rows("UPDATE batch_kob SET rest = 'NaN' WHERE id = $1", [$two]);
            self::statusRow($item, 2.0, 1);

            $this->assertSame('done', $this->repair());

            $this->assertNull(self::one('SELECT lager FROM batch_salg WHERE linje_id = $1', [$saleLine])['lager'], 'the sale keeps its warehouse');
            $this->assertDoesNotMatchRegularExpression("/\\(vare_id {$item['id']}\\) sales \\d+ from/", (string)file_get_contents($this->log), 'no sale moved');
            $this->assertStringContainsString($item['varenr'], self::flagDescription(), 'listed for a manual check');
        }, 4.0);
    }

    public function test_a_bought_quantity_that_is_not_a_number_leaves_the_sales_alone(): void
    {
        $this->soldFromWarehouseTwo(6.0, 1.0, function (array $item, int $one, int $two, int $saleLine): void {
            self::rows("INSERT INTO batch_kob (vare_id, variant_id, lager, antal, rest, kobsdate) VALUES ($1, 0, 2, 'NaN', 0, now())", [$item['id']]);
            self::statusRow($item, 5.0, 1);
            self::statusRow($item, 1.0, 2);

            $this->assertSame('done', $this->repair());

            $this->assertNull(self::one('SELECT lager FROM batch_salg WHERE linje_id = $1', [$saleLine])['lager'], 'the sale keeps its warehouse');
            $this->assertMatchesRegularExpression('/item ' . preg_quote($item['varenr'], '/') . " \\(vare_id {$item['id']}\\) sales left alone: a quantity is not a number/", (string)file_get_contents($this->log));
        });
    }

    /** 200.000 sales already on their batch's warehouse and one to move: the repair reads sums and pages, not every row. */
    public function test_a_long_sales_history_is_repaired_within_a_small_memory_limit(): void
    {
        $this->soldFromWarehouseTwo(6.0, 1.0, function (array $item, int $one, int $two, int $saleLine): void {
            self::rows('UPDATE batch_kob SET antal = antal + 200000 WHERE id = $1', [$one]);
            self::rows(
                "INSERT INTO batch_salg (batch_kob_id, vare_id, linje_id, ordre_id, salgsdate, antal, lager, variant_id)
                 SELECT $1, $2, 0, 0, now(), 1, 1, 0 FROM generate_series(1, 200000)",
                [$one, $item['id']]
            );
            self::statusRow($item, 5.0, 1);
            self::statusRow($item, 1.0, 2);
            putenv('SALDI_CHAR_MEMORY_LIMIT=48M');
            try {
                $this->assertSame('done', $this->repair());
            } finally {
                putenv('SALDI_CHAR_MEMORY_LIMIT');
                self::rows('DELETE FROM batch_salg WHERE vare_id = $1 AND linje_id = 0', [$item['id']]);
            }
            $this->assertSame('2', (string)self::one('SELECT lager FROM batch_salg WHERE linje_id = $1', [$saleLine])['lager'], 'the one sale to move moved');
        });
    }

    /**
     * $n items with batch control and a correct history each (2 bought into warehouse 1, 1 sold from that batch with
     * warehouse 1 saved, 1 on the card and in lagerstatus), made in SQL. Returns their ids, lowest first.
     *
     * @return list<int>
     */
    private function manyCorrectItems(int $n): array
    {
        $group = $this->batchItem(0.0)['gruppe'];
        $ids = array_map('intval', array_column(self::rows(
            "INSERT INTO varer (varenr, beskrivelse, enhed, salgspris, kostpris, beholdning, min_lager, max_lager, gruppe, lukket)
             SELECT 'SST1029-MANY-' || g, 'SST-1029 test', 'stk', 10, 5, 1, 0, 0, $1, '' FROM generate_series(1, $2) g RETURNING id",
            [$group, $n]
        ), 'id'));
        sort($ids);
        $first = $ids[0];
        $last = end($ids);
        self::rows("INSERT INTO batch_kob (vare_id, variant_id, lager, antal, rest, kobsdate) SELECT id, 0, 1, 2, 1, now() FROM varer WHERE id BETWEEN $1 AND $2 AND varenr LIKE 'SST1029-MANY-%'", [$first, $last]);
        self::rows("INSERT INTO batch_salg (batch_kob_id, vare_id, linje_id, ordre_id, salgsdate, antal, lager, variant_id) SELECT id, vare_id, 0, 0, now(), 1, 1, 0 FROM batch_kob WHERE vare_id BETWEEN $1 AND $2", [$first, $last]);
        self::rows("INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) SELECT id, 0, 1, 1 FROM varer WHERE id BETWEEN $1 AND $2 AND varenr LIKE 'SST1029-MANY-%'", [$first, $last]);
        return $ids;
    }

    private static function removeManyItems(array $ids): void
    {
        $first = $ids[0];
        $last = end($ids);
        foreach (['batch_salg', 'batch_kob', 'lagerstatus'] as $table) {
            self::rows("DELETE FROM $table WHERE vare_id BETWEEN $1 AND $2", [$first, $last]);
        }
        self::rows("DELETE FROM varer WHERE id BETWEEN $1 AND $2 AND varenr LIKE 'SST1029-MANY-%'", [$first, $last]);
    }

    /** The repair reads and writes the items a page at a time: a ledger with 40.000 items fits a small memory limit. */
    public function test_forty_thousand_items_are_repaired_within_a_small_memory_limit_and_a_second_login_does_nothing(): void
    {
        $ids = $this->manyCorrectItems(40000);
        try {
            // Damage on the first page and on the last one: both are repaired.
            foreach ([$ids[0], end($ids)] as $id) {
                self::rows('UPDATE lagerstatus SET beholdning = -1 WHERE vare_id = $1', [$id]);
            }
            putenv('SALDI_CHAR_MEMORY_LIMIT=64M');
            try {
                $this->assertSame('done', $this->repair());
                $this->assertSame('done', $this->repair(true), 'a second login finds the flag');
            } finally {
                putenv('SALDI_CHAR_MEMORY_LIMIT');
            }
            foreach ([$ids[0], end($ids)] as $id) {
                $this->assertEqualsWithDelta(1.0, (float)self::one('SELECT beholdning FROM lagerstatus WHERE vare_id = $1', [$id])['beholdning'], 0.001, "item $id repaired");
            }
            $this->assertMatchesRegularExpression('/: [1-9]\d* items repaired/', self::flagDescription());
        } finally {
            self::removeManyItems($ids);
        }
    }

    /** A row changed under the repair on a later page rolls back what earlier pages wrote, and the next login repairs both. */
    public function test_a_failure_on_a_later_page_rolls_back_the_earlier_pages(): void
    {
        $ids = $this->manyCorrectItems(1500);
        $lastRow = 0;
        try {
            foreach ([$ids[0], end($ids)] as $id) {
                self::rows('UPDATE lagerstatus SET beholdning = -1 WHERE vare_id = $1', [$id]);
            }
            $lastRow = (int)self::one('SELECT id FROM lagerstatus WHERE vare_id = $1', [end($ids)])['id'];
            // As if a sale changed that row after the snapshot: its UPDATE writes nothing.
            self::rows("CREATE OR REPLACE FUNCTION sst1029_skip_row() RETURNS trigger LANGUAGE plpgsql AS \$f\$ BEGIN IF OLD.id = $lastRow THEN RETURN NULL; END IF; RETURN NEW; END \$f\$");
            self::rows('CREATE TRIGGER sst1029_skip_row BEFORE UPDATE ON lagerstatus FOR EACH ROW EXECUTE FUNCTION sst1029_skip_row()');
            try {
                $this->assertSame('failed', $this->repair());
            } finally {
                self::rows('DROP TRIGGER IF EXISTS sst1029_skip_row ON lagerstatus');
                self::rows('DROP FUNCTION IF EXISTS sst1029_skip_row()');
            }
            $this->assertEqualsWithDelta(-1.0, (float)self::one('SELECT beholdning FROM lagerstatus WHERE vare_id = $1', [$ids[0]])['beholdning'], 0.001, 'the first page was rolled back');
            $this->assertNull(self::one("SELECT id FROM settings WHERE var_grp = 'system' AND var_name = 'batch_stock_status'"), 'no flag');

            $this->assertSame('done', $this->repair(true));
            foreach ([$ids[0], end($ids)] as $id) {
                $this->assertEqualsWithDelta(1.0, (float)self::one('SELECT beholdning FROM lagerstatus WHERE vare_id = $1', [$id])['beholdning'], 0.001, "the next login repairs item $id");
            }
        } finally {
            self::removeManyItems($ids);
        }
    }
}
