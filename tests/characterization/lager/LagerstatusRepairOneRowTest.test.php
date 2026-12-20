<?php
// tests/characterization/lager/LagerstatusRepairOneRowTest.test.php
//
// SST-1168 (Saul's review 19/12): «Ret skæve lagertal» in Lagerstatus (lager/lagerstatus.php, the opdater= link and
// ret_behold=2) set the warehouse's stock from the batches on every lagerstatus row of the warehouse. With two rows
// for one warehouse both got the full stock, and a delivery, which now adds the warehouse's rows up, counted it twice.
// Now one row (the oldest) gets the stock and the others 0, as lagerreguler() does.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261220 CL/MMR SST-1168 Created.
// 20261220 CL/MMR SST-1168 Codex r3: a move that adds a row to the warehouse while the repair waits for its lock keeps its stock, and the item card counts the move once.
// 20261220 CL/MMR SST-1168 Codex r4: also when the move commits after the repair has read the rows and before it reads the batches.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class LagerstatusRepairOneRowTest extends CharacterizationTestCase
{
    private int $itemId = 0;

    protected function setUp(): void
    {
        // 5 bought and 2 sold on warehouse 1: its stock from the batches is 3. The warehouse has two rows with 2 and 0,
        // so the item card (2) does not match and the report offers the repair.
        $item = self::$fx->item(['varenr' => 'lsro' . bin2hex(random_bytes(4)), 'beholdning' => 2.0, 'kostpris' => 10.0]);
        $this->itemId = $item['id'];
        $today = date('Y-m-d');
        self::rows('INSERT INTO batch_kob (kobsdate, fakturadate, vare_id, pris, antal, rest, lager) VALUES ($1, $1, $2, 10, 5, 3, 1)', [$today, $this->itemId]);
        self::rows('INSERT INTO batch_salg (salgsdate, fakturadate, vare_id, pris, antal, lager) VALUES ($1, $1, $2, 25, 2, 1)', [$today, $this->itemId]);
        self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', [$this->itemId]);
        self::rows('INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, 0, 1, 2)', [$this->itemId]);
        self::rows('INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, 0, 1, 0)', [$this->itemId]);
    }

    /** @var list<int> warehouse groups (grupper art 'LG') this test added */
    private array $addedWarehouses = [];

    protected function tearDown(): void
    {
        foreach ($this->addedWarehouses as $id) {
            self::rows('DELETE FROM grupper WHERE id = $1', [$id]);
        }
        $this->addedWarehouses = [];
        self::rows('DELETE FROM batch_kob WHERE vare_id = $1', [$this->itemId]);
        self::rows('DELETE FROM batch_salg WHERE vare_id = $1', [$this->itemId]);
        self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', [$this->itemId]);
        self::rows('DELETE FROM varer WHERE id = $1', [$this->itemId]);
    }

    /** @return list<float> the item's warehouse 1 rows, oldest first */
    private function warehouseRows(): array
    {
        return array_map(
            fn ($r) => (float) $r['beholdning'],
            self::rows('SELECT beholdning FROM lagerstatus WHERE vare_id = $1 AND lager = 1 ORDER BY id', [$this->itemId])
        );
    }

    public function test_the_repair_puts_the_stock_on_one_row_of_the_warehouse(): void
    {
        $run = self::runChild('run_lagerstatus_page.php', [CharacterizationEnv::sessionId(), 'opdater=' . $this->itemId]);

        self::assertSame([3.0, 0.0], $this->warehouseRows(), 'one row with the stock, the other 0; the page said: ' . substr(strip_tags($run['stdout']), 0, 300));
        self::assertSame(3.0, array_sum($this->warehouseRows()), 'the rows together hold the stock once');
        self::assertSame(3.0, (float) self::one('SELECT beholdning FROM varer WHERE id = $1', [$this->itemId])['beholdning'], 'the item card');
    }

    public function test_the_ret_skaeve_lagertal_link_does_the_same(): void
    {
        self::runChild('run_lagerstatus_page.php', [CharacterizationEnv::sessionId(), 'ret_behold=2']);

        self::assertSame([3.0, 0.0], $this->warehouseRows());
    }

    /**
     * Codex r3: the repair runs while another user moves 2 from warehouse 1 onto a new row of warehouse 2. The repair waits
     * for that user's lock on warehouse 2's row; the move commits a new row the waiting statement did not see. Before, the
     * repair then set 0 on every other row of the warehouse, the new one too: warehouse 2 held 2 where the batches had 4.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('repairTimings')]
    public function test_a_row_a_move_adds_while_the_repair_waits_keeps_its_stock(string $query, bool $late): void
    {
        foreach ([1, 2] as $kodenr) {
            if (self::one("SELECT id FROM grupper WHERE art = 'LG' AND kodenr = $1", [$kodenr]) === null) {
                $row = self::one(
                    "INSERT INTO grupper (beskrivelse, kode, kodenr, art, fiscal_year, box1) VALUES ($1, '', $2, 'LG', $3, '') RETURNING id",
                    ["chartest lager $kodenr", $kodenr, self::$regnaar]
                );
                $this->addedWarehouses[] = (int)$row['id'];
            }
        }
        // 4 on warehouse 1 and 2 on warehouse 2, rows and batches; the item card says 5, so the repair runs
        $today = date('Y-m-d');
        self::rows('DELETE FROM batch_kob WHERE vare_id = $1', [$this->itemId]);
        self::rows('DELETE FROM batch_salg WHERE vare_id = $1', [$this->itemId]);
        self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', [$this->itemId]);
        self::rows('INSERT INTO batch_kob (kobsdate, fakturadate, vare_id, pris, antal, rest, lager) VALUES ($1, $1, $2, 10, 4, 4, 1)', [$today, $this->itemId]);
        self::rows('INSERT INTO batch_kob (kobsdate, fakturadate, vare_id, pris, antal, rest, lager) VALUES ($1, $1, $2, 10, 2, 2, 2)', [$today, $this->itemId]);
        self::rows('INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, 0, 1, 4)', [$this->itemId]);
        self::rows('INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, 0, 2, 2)', [$this->itemId]);
        self::rows('UPDATE varer SET beholdning = 5 WHERE id = $1', [$this->itemId]);
        $query = str_replace('{id}', (string)$this->itemId, $query);

        $other = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        try {
            CharacterizationEnv::rows($other, 'BEGIN');
            CharacterizationEnv::rows($other, 'SELECT id FROM lagerstatus WHERE vare_id = $1 AND lager = 2 FOR UPDATE', [$this->itemId]);
            $errFile = tmpfile();
            $proc = proc_open(
                [PHP_BINARY, __DIR__ . '/../support/run_lagerstatus_page.php', CharacterizationEnv::sessionId(), $query],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errFile],
                $pipes
            );
            $this->assertIsResource($proc, 'the report starts');
            fclose($pipes[0]);
            $deadline = microtime(true) + 30;
            do {
                // asked on the test's own connection: inside the other user's transaction pg_stat_activity would stay as first read
                $waiting = self::one('SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0');
                if ((int)$waiting['n'] > 0) {
                    break;
                }
                $this->assertTrue(proc_get_status($proc)['running'], 'the repair waits for warehouse 2\'s row');
                usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertGreaterThan(0, (int)$waiting['n'], 'the repair waits within 30 s');
            if ($late) {
                // Codex r4: the move commits after the repair has read warehouse 2's rows and before its batch balance.
                // A third connection holds batch_kob, the other user lets the repair read the rows, and the move is made
                // while the repair waits for batch_kob.
                $barrier = CharacterizationEnv::connect(CharacterizationEnv::testDb());
                CharacterizationEnv::rows($barrier, 'BEGIN');
                CharacterizationEnv::rows($barrier, 'LOCK TABLE batch_kob IN ACCESS EXCLUSIVE MODE');
                CharacterizationEnv::rows($other, 'COMMIT');
                $deadline = microtime(true) + 30;
                do {
                    $waiting = self::one("SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0 AND query ILIKE '%batch_kob%'");
                    if ((int)$waiting['n'] > 0) {
                        break;
                    }
                    $this->assertTrue(proc_get_status($proc)['running'], 'the repair waits for the batches');
                    usleep(20000);
                } while (microtime(true) < $deadline);
                $this->assertGreaterThan(0, (int)$waiting['n'], 'the repair reads the batches after the rows');
                pg_close($other);
                $other = $barrier;
            }
            // the other user moves 2 from warehouse 1 onto a new row of warehouse 2, batches too
            CharacterizationEnv::rows($other, 'UPDATE lagerstatus SET beholdning = beholdning - 2 WHERE vare_id = $1 AND lager = 1', [$this->itemId]);
            CharacterizationEnv::rows($other, 'INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, 0, 2, 2)', [$this->itemId]);
            CharacterizationEnv::rows($other, 'UPDATE batch_kob SET rest = rest - 2 WHERE vare_id = $1 AND lager = 1', [$this->itemId]);
            CharacterizationEnv::rows($other, "INSERT INTO batch_salg (salgsdate, fakturadate, vare_id, pris, antal, lager) VALUES ($1, $1, $2, 10, 2, 1)", [$today, $this->itemId]);
            CharacterizationEnv::rows($other, "INSERT INTO batch_kob (kobsdate, fakturadate, vare_id, pris, antal, rest, lager) VALUES ($1, $1, $2, 10, 2, 2, 2)", [$today, $this->itemId]);
            CharacterizationEnv::rows($other, 'COMMIT');
            $stdout = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($proc);
            fclose($errFile);
        } finally {
            pg_close($other);
        }

        $byWarehouse = [];
        foreach (self::rows('SELECT lager, beholdning FROM lagerstatus WHERE vare_id = $1 ORDER BY id', [$this->itemId]) as $r) {
            $byWarehouse[(int)$r['lager']] = ($byWarehouse[(int)$r['lager']] ?? 0) + (float)$r['beholdning'];
        }
        self::assertSame([1 => 2.0, 2 => 4.0], $byWarehouse, 'warehouse 2 keeps the moved 2; the page said: ' . substr(strip_tags($stdout), 0, 200));
        self::assertSame(6.0, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$this->itemId])['beholdning'], 'the item card counts the move once');
    }

    /** @return array<string, array{string, bool}> the repair link, and whether the move commits after the rows are read */
    public static function repairTimings(): array
    {
        return [
            'the item\'s link (opdater), move while it waits for the rows' => ['opdater={id}', false],
            'Ret skæve lagertal (ret_behold=2), move while it waits for the rows' => ['ret_behold=2', false],
            'the item\'s link (opdater), move between the rows and the batches' => ['opdater={id}', true],
            'Ret skæve lagertal (ret_behold=2), move between the rows and the batches' => ['ret_behold=2', true],
        ];
    }
}
