<?php
// tests/characterization/includes/ordrefunc/DuplicateStockRowDeliveryTest.test.php
//
// SST-1168: an item with two lagerstatus rows for the same warehouse and variant lost stock when an order was
// delivered. linjeopdat() read one of the rows without an order, took the sale off it and deleted the other rows for
// the warehouse. When the stock stood on a deleted row, it was gone: the warehouse could go negative, and the sum of
// the warehouses no longer matched the item card.
//
// After a move of 2 to warehouse 2, which already had a row with 0, warehouse 2 has the rows 0 and 2 (SST-1160 puts a
// move on the warehouse's oldest row). Delivering 1 from warehouse 2 must leave one row with 1, and the sum of the
// warehouses must stay equal to the item card, whichever row the database returns first.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1168 Created.

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

final class DuplicateStockRowDeliveryTest extends CharacterizationTestCase
{
    /** @var list<array{0:string, 1:array}> the statements that put back the settings a test changed */
    private array $restore = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->restore) as [$sql, $params]) {
            self::rows($sql, $params);
        }
        $this->restore = [];
    }

    /** Warehouses 1 and 2 (grupper art='LG'), so a line's warehouse 2 is posted to warehouse 2, until tearDown(). */
    private function twoWarehouses(): void
    {
        foreach ([1, 2] as $kodenr) {
            if (self::one("SELECT id FROM grupper WHERE art = 'LG' AND kodenr = $1", [$kodenr]) === null) {
                $row = self::one(
                    "INSERT INTO grupper (beskrivelse, kode, kodenr, art, fiscal_year, box1) VALUES ($1, '', $2, 'LG', $3, '') RETURNING id",
                    ["chartest lager $kodenr", $kodenr, self::$regnaar]
                );
                $this->restore[] = ['DELETE FROM grupper WHERE id = $1', [$row['id']]];
            }
        }
    }

    /**
     * A stock item with 6 on the item card: 4 on warehouse 1, and on warehouse 2 the rows in $warehouse2 in the order
     * they are written (the first gets the lowest id).
     *
     * @param list<float> $warehouse2
     * @return array{id:int, varenr:string, salgspris:float, kostpris:float, gruppe:int}
     */
    private function itemWithStock(array $warehouse2): array
    {
        $this->twoWarehouses();
        $item = self::$fx->item(['beholdning' => 6.0, 'kostpris' => 50.00]);
        self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', [$item['id']]);
        self::rows('INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, 0, 1, 4)', [$item['id']]);
        foreach ($warehouse2 as $stock) {
            self::rows('INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, 0, 2, $2)', [$item['id'], $stock]);
        }
        return $item;
    }

    /** An order of $qty of the item from warehouse 2, delivered through levering() and linjeopdat(). */
    private function deliverFromWarehouse2(array $item, float $qty): void
    {
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => $qty]]);
        self::rows('UPDATE ordrelinjer SET lager = 2 WHERE ordre_id = $1 AND vare_id > 0', [$order['id']]);
        $res = $this->runChildJson('run_order_lifecycle.php', ['deliver', $order['id'], $qty, CharacterizationEnv::testDb()]);
        $this->assertEqualsWithDelta($qty, (float)$res['lines'][0]['leveret'], 0.001, 'the line is delivered');
    }

    /** @return list<float> warehouse 2's rows, oldest first */
    private static function warehouse2(array $item): array
    {
        return array_map(
            static fn (array $r): float => (float)$r['beholdning'],
            self::rows('SELECT beholdning FROM lagerstatus WHERE vare_id = $1 AND lager = 2 ORDER BY id', [$item['id']])
        );
    }

    private function assertStockAgrees(array $item, float $expected): void
    {
        $card = (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning'];
        $status = (float)self::one('SELECT COALESCE(sum(beholdning), 0) AS b FROM lagerstatus WHERE vare_id = $1', [$item['id']])['b'];
        $this->assertEqualsWithDelta($expected, $card, 0.001, 'varer.beholdning');
        $this->assertEqualsWithDelta($expected, $status, 0.001, 'the sum of the warehouses in lagerstatus');
    }

    /** The case of the ticket: the empty row is the older one. It was kept and went to -1; the row with 2 was deleted. */
    public function test_a_delivery_keeps_the_stock_of_an_older_empty_row_and_a_newer_row(): void
    {
        $item = $this->itemWithStock([0.0, 2.0]);

        $this->deliverFromWarehouse2($item, 1.0);

        $this->assertSame([1.0], self::warehouse2($item), 'warehouse 2 has one row with 2 - 1 (it was -1)');
        $this->assertStockAgrees($item, 5.0);
    }

    /** The other order of the rows ended right before the fix too, and still does. */
    public function test_a_delivery_keeps_the_stock_when_the_older_row_has_it(): void
    {
        $item = $this->itemWithStock([2.0, 0.0]);

        $this->deliverFromWarehouse2($item, 1.0);

        $this->assertSame([1.0], self::warehouse2($item), 'warehouse 2 has one row with 1');
        $this->assertStockAgrees($item, 5.0);
    }

    /** Stock on both rows is added up, not just the one row's. */
    public function test_a_delivery_adds_up_stock_on_both_rows(): void
    {
        $item = $this->itemWithStock([1.0, 1.0]);

        $this->deliverFromWarehouse2($item, 1.0);

        $this->assertSame([1.0], self::warehouse2($item), 'warehouse 2 has one row with 1 + 1 - 1 (it was 0)');
        $this->assertStockAgrees($item, 5.0);
    }

    /** With one row, as normal, nothing changes. */
    public function test_a_delivery_from_a_single_row_is_unchanged(): void
    {
        $item = $this->itemWithStock([2.0]);

        $this->deliverFromWarehouse2($item, 1.0);

        $this->assertSame([1.0], self::warehouse2($item), 'warehouse 2 has one row with 1');
        $this->assertStockAgrees($item, 5.0);
    }
}
