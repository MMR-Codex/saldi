<?php
// tests/characterization/lager/StockCountPostingLockTest.test.php
//
// The final posting of a stock count (Lager » Optælling » Bogfør, lager/optalling.php bogfor=2) wrote the item's
// lagerstatus row and batches first and the item (varer) last, in opdat_behold(). The other stock writers lock the item
// first and then write its lagerstatus row: lagerreguler() (includes/std_func.php), lager/modtagelse.php and, with
// SST-1160, a stock move. With one of them on the same item at the same time, each waited for the other and
// PostgreSQL aborted one of them as a deadlock (SST-1169).
//
// The other writer is a second database connection that takes the locks in that order: it locks the item, the
// posting runs in a child process (support/run_optalling_page.php) until it waits on the item, and then the other
// writer moves 2 from warehouse 1 to 2 and commits. All data is made up.
//
// Requires the docker-compose stack (or SALDI_CHAR_PG* pointing at a PostgreSQL) - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR Created (SST-1169).
// 20261219 CL/MMR Codex round 1: a count entered while the posting waits stays unposted; a count posted, deleted or changed meanwhile stops the posting.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class StockCountPostingLockTest extends CharacterizationTestCase
{
    private const PRIS = 12.5;
    private const DATO = '19-12-2026';

    private int $itemId = 0;
    /** @var list<int> the warehouse groups (grupper art 'LG') this test added */
    private array $warehouses = [];

    protected function setUp(): void
    {
        foreach ([1 => 'Hovedlager', 2 => 'Filial'] as $kodenr => $name) {
            if (self::one("SELECT id FROM grupper WHERE art = 'LG' AND kodenr = $1", [$kodenr]) === null) {
                $row = self::one(
                    "INSERT INTO grupper (beskrivelse, art, kodenr, fiscal_year) VALUES ($1, 'LG', $2, $3) RETURNING id",
                    [$name, $kodenr, self::$regnaar]
                );
                $this->warehouses[] = (int)$row['id'];
            }
        }
        $item = self::$fx->item(['varenr' => 'optl' . bin2hex(random_bytes(4)), 'beholdning' => 6, 'kostpris' => self::PRIS]);
        $this->itemId = $item['id'];
        self::rows(
            "INSERT INTO batch_kob (kobsdate, fakturadate, vare_id, variant_id, linje_id, ordre_id, pris, antal, rest, lager)
             VALUES ('2026-01-05', '2026-01-05', $1, 0, 0, 0, $2, 6, 6, 1)",
            [$this->itemId, self::PRIS]
        );
        self::rows('INSERT INTO lagerstatus (vare_id, lager, variant_id, beholdning) VALUES ($1, 1, 0, 6)', [$this->itemId]);
        // Counted 5 of the 6 on warehouse 1, not posted yet
        self::rows(
            "INSERT INTO regulering (vare_id, variant_id, optalt, beholdning, bogfort, tidspkt, lager)
             VALUES ($1, 0, 5, 6, '0', '20261219100000', 1)",
            [$this->itemId]
        );
    }

    protected function tearDown(): void
    {
        self::rows('DELETE FROM regulering WHERE vare_id = $1', [$this->itemId]);
        self::rows('DELETE FROM batch_salg WHERE vare_id = $1', [$this->itemId]);
        self::rows('DELETE FROM batch_kob WHERE vare_id = $1', [$this->itemId]);
        self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', [$this->itemId]);
        foreach ($this->warehouses as $id) {
            self::rows('DELETE FROM grupper WHERE id = $1', [$id]);
        }
        $this->warehouses = [];
    }

    /**
     * Runs the count page with $query in a child process while a second connection holds the item locked, as a sale,
     * a receipt or a move does before it writes the item's lagerstatus row. Once the page waits on that lock (or ends),
     * the second connection runs $otherWrite and commits.
     *
     * @param list<array{0: string, 1: list<int|float|string>}> $otherWrite statements run in the other transaction after the item lock
     * @return array{waited: bool, otherError: string, html: string} whether the page waited on the item lock, the other
     *         transaction's error ('' when it committed), and what the page printed
     */
    private function postDuring(string $query, array $otherWrite): array
    {
        $other = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        $watch = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        $errFile = tmpfile();
        try {
            CharacterizationEnv::rows($other, 'BEGIN');
            CharacterizationEnv::rows($other, 'SELECT id FROM varer WHERE id = $1 FOR UPDATE', [$this->itemId]);
            $otherPid = (int)CharacterizationEnv::one($other, 'SELECT pg_backend_pid() AS pid')['pid'];

            $child = proc_open(
                [PHP_BINARY, dirname(__DIR__) . '/support/run_optalling_page.php', $query, '', CharacterizationEnv::sessionId()],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errFile],
                $pipes
            );
            $this->assertIsResource($child);
            fclose($pipes[0]);
            // The page waits on the other transaction when a backend waits on a lock that $otherPid holds
            $waited = false;
            for ($i = 0; $i < 200 && !$waited; $i++) {
                usleep(50000);
                $waited = CharacterizationEnv::one($watch, 'SELECT pid FROM pg_stat_activity WHERE datname = current_database()
                    AND wait_event_type = $1 AND $2 = ANY(pg_blocking_pids(pid))', ['Lock', $otherPid]) !== null;
                if (!proc_get_status($child)['running']) {
                    break;
                }
            }
            $otherError = '';
            foreach ($otherWrite as [$sql, $params]) {
                if (@pg_query_params($other, $sql, $params) === false) {
                    $otherError = (string)pg_last_error($other);
                    break;
                }
            }
            @pg_query($other, $otherError === '' ? 'COMMIT' : 'ROLLBACK');
            $stdout = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($child);
            rewind($errFile);
            $stderr = (string)stream_get_contents($errFile);
            $lines = array_values(array_filter(explode("\n", trim($stdout))));
            $json = $lines !== [] ? json_decode(end($lines), true) : null;
            $this->assertIsArray($json, "stdout: $stdout\nstderr: $stderr");
            return ['waited' => $waited, 'otherError' => $otherError, 'html' => (string)$json['html']];
        } finally {
            fclose($errFile);
            pg_close($other);
            pg_close($watch);
        }
    }

    /**
     * A move of 2 from warehouse 1 to 2 in the order lagerflyt writes it: the stock rows, then the batches.
     *
     * @return list<array{0: string, 1: list<int|float|string>}>
     */
    private function moveOfTwo(): array
    {
        $id = $this->itemId;
        return [
            ['UPDATE lagerstatus SET beholdning = beholdning - 2 WHERE vare_id = $1 AND lager = 1 AND variant_id = 0', [$id]],
            ['INSERT INTO lagerstatus (vare_id, lager, variant_id, beholdning) VALUES ($1, 2, 0, 2)', [$id]],
            ['UPDATE batch_kob SET rest = rest - 2 WHERE vare_id = $1 AND lager = 1', [$id]],
            ["INSERT INTO batch_salg (salgsdate, fakturadate, batch_kob_id, vare_id, linje_id, ordre_id, pris, antal, lev_nr, lager, variant_id)
              SELECT '2026-12-19', '2026-12-19', id, vare_id, 0, 0, pris, 2, 1, 1, 0 FROM batch_kob WHERE vare_id = $1 AND lager = 1", [$id]],
            ["INSERT INTO batch_kob (kobsdate, fakturadate, vare_id, variant_id, linje_id, ordre_id, pris, antal, rest, lager)
              VALUES ('2026-12-19', '2026-12-19', $1, 0, 0, 0, $2, 2, 2, 2)", [$id, self::PRIS]],
        ];
    }

    /** @return array<int, float> lagerstatus by warehouse */
    private function stockByWarehouse(): array
    {
        $stock = [];
        foreach (self::rows('SELECT lager, beholdning FROM lagerstatus WHERE vare_id = $1 ORDER BY lager, id', [$this->itemId]) as $row) {
            $stock[(int)$row['lager']] = ($stock[(int)$row['lager']] ?? 0) + (float)$row['beholdning'];
        }
        return $stock;
    }

    /** @return array<int, float> batch rest by warehouse */
    private function batchRestByWarehouse(): array
    {
        $rest = [];
        foreach (self::rows('SELECT lager, sum(rest) AS r FROM batch_kob WHERE vare_id = $1 GROUP BY lager ORDER BY lager', [$this->itemId]) as $row) {
            $rest[(int)$row['lager']] = (float)$row['r'];
        }
        return $rest;
    }

    public function test_a_move_while_the_count_is_posted_is_not_aborted_and_both_are_kept(): void
    {
        $post = $this->postDuring(sprintf('bogfor=2&lager=1&dato=%s', self::DATO), $this->moveOfTwo());

        $this->assertTrue($post['waited'], 'the posting waits for the item the other writer holds');
        $this->assertSame('', $post['otherError'], 'the other writer is not aborted as a deadlock');
        $this->assertStringContainsString('Lagerregulering udført', $post['html'], 'the count is posted');
        $this->assertSame([1 => 3.0, 2 => 2.0], $this->stockByWarehouse(), '6 - 2 moved, counted 5 of 6 on warehouse 1, so 1 less');
        $this->assertSame([1 => 3.0, 2 => 2.0], $this->batchRestByWarehouse(), 'the batches follow the stock');
        $this->assertSame('5.000', self::one('SELECT beholdning FROM varer WHERE id = $1', [$this->itemId])['beholdning'], 'the item card');
        $this->assertSame('1', self::one("SELECT count(*) AS n FROM regulering WHERE vare_id = $1 AND bogfort = '1'", [$this->itemId])['n'], 'one posted count');
        $this->assertSame('0', self::one("SELECT count(*) AS n FROM regulering WHERE vare_id = $1 AND bogfort = '0'", [$this->itemId])['n'], 'nothing left to post');
    }

    public function test_a_count_entered_while_the_posting_waits_stays_unposted(): void
    {
        // Another count of 2 is entered (lager/optalling.php inserts it unposted) by the transaction the posting waits for
        $post = $this->postDuring(sprintf('bogfor=2&lager=1&dato=%s', self::DATO), [
            ["INSERT INTO regulering (vare_id, variant_id, optalt, beholdning, bogfort, tidspkt, lager) VALUES ($1, 0, 2, 6, '0', '20261219110000', 1)", [$this->itemId]],
        ]);

        $this->assertTrue($post['waited']);
        $this->assertSame('', $post['otherError']);
        $this->assertStringContainsString('Lagerregulering udført', $post['html'], 'the count it was worked out from is posted');
        $this->assertSame([1 => 5.0], $this->stockByWarehouse(), 'the count of 5, not the late 2');
        $this->assertSame('5.000', self::one('SELECT beholdning FROM varer WHERE id = $1', [$this->itemId])['beholdning']);
        $this->assertSame(
            [['optalt' => '5.000', 'bogfort' => 't'], ['optalt' => '2.000', 'bogfort' => 'f']],
            self::rows('SELECT optalt, bogfort FROM regulering WHERE vare_id = $1 ORDER BY id', [$this->itemId]),
            'the late count is left for the next posting'
        );
    }

    /** @return array<string, array{0: string}> */
    public static function countGoneWhileWaiting(): array
    {
        return [
            'posted by another Bogfør' => ["UPDATE regulering SET bogfort = '1' WHERE vare_id = $1"],
            'deleted (the red X)' => ['DELETE FROM regulering WHERE vare_id = $1'],
            'counted again' => ['UPDATE regulering SET optalt = 4 WHERE vare_id = $1'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('countGoneWhileWaiting')]
    public function test_a_count_changed_while_the_posting_waits_posts_nothing(string $change): void
    {
        $before = self::rows('SELECT optalt, bogfort FROM regulering WHERE vare_id = $1 ORDER BY id', [$this->itemId]);
        $post = $this->postDuring(sprintf('bogfor=2&lager=1&dato=%s', self::DATO), [[$change, [$this->itemId]]]);
        $after = self::rows('SELECT optalt, bogfort FROM regulering WHERE vare_id = $1 ORDER BY id', [$this->itemId]);

        $this->assertTrue($post['waited']);
        $this->assertSame('', $post['otherError']);
        $this->assertStringContainsString('Optællingen blev ændret, mens den blev bogført', $post['html']);
        $this->assertStringNotContainsString('Lagerregulering udført', $post['html']);
        $this->assertSame([1 => 6.0], $this->stockByWarehouse(), 'nothing is posted');
        $this->assertSame([1 => 6.0], $this->batchRestByWarehouse());
        $this->assertSame('0', self::one('SELECT count(*) AS n FROM batch_salg WHERE vare_id = $1', [$this->itemId])['n']);
        $this->assertNotSame($before, $after, 'the other transaction changed the count');
    }

    public function test_the_preview_does_not_lock_the_item(): void
    {
        // bogfor=1 only shows what Bogfør will do; it writes nothing, so it does not wait for the item
        $post = $this->postDuring(sprintf('bogfor=1&lager=1&dato=%s', self::DATO), []);

        $this->assertFalse($post['waited'], 'the preview does not wait for the item');
        $this->assertStringContainsString('for endelig lagerregulering', $post['html']);
        $this->assertSame([1 => 6.0], $this->stockByWarehouse(), 'the preview writes nothing');
        $this->assertSame('0', self::one("SELECT count(*) AS n FROM regulering WHERE vare_id = $1 AND bogfort = '1'", [$this->itemId])['n']);
    }

    public function test_a_count_posted_alone_is_written(): void
    {
        $html = $this->runChildJson('run_optalling_page.php', [sprintf('bogfor=2&lager=1&dato=%s', self::DATO), '', CharacterizationEnv::sessionId()])['html'];

        $this->assertStringContainsString('Lagerregulering udført', $html);
        $this->assertSame([1 => 5.0], $this->stockByWarehouse());
        $this->assertSame([1 => 5.0], $this->batchRestByWarehouse());
        $this->assertSame('5.000', self::one('SELECT beholdning FROM varer WHERE id = $1', [$this->itemId])['beholdning']);
    }
}
