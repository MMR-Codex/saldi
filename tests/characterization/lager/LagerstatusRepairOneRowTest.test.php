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

    protected function tearDown(): void
    {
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
}
