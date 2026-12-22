<?php
// tests/characterization/includes/ordrefunc/BatchReservationPickTest.test.php
//
// SST-1199: batch() picks the purchase batches (batch_kob) for a line with batch control that has no choice saved in
// «Vælg fra købsordre». It added up what other order lines had reserved on each batch, but picked from the batch's
// full rest. A line could get units another order had reserved; when that order was delivered with its reservation,
// the batch's rest went below 0 while another batch of the item still had stock. batch() now picks only what is not
// reserved by other lines, as the batch window shows it. All data is made up.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1199 Created.
// 20261219 CL/MMR SST-1199 Codex round 1: fractional splits around a reservation (0.1 + 0.7 = 0.8) and a 0.001 shortage.
// 20261219 CL/MMR SST-1199 Codex round 2: follow-up and partial deliveries after a delivery split over two batches.
// 20261219 CL/MMR SST-1199 Codex round 3: quick invoicing after a partial delivery (leveres not stored).
// 20261221 CL/MMR SST-1199 Codex round 4: a fractional follow-up delivery after a split (0.1 + 0.2 + 0.4 = 0.7) and a 0.001 excess.
// 20261221 CL/SS SST-1199 A reservation left behind by a deleted order (slet_ordre() keeps it) does not hold stock.
// 20261222 CL/SS SST-1199 A reservation on a line set to 0 or a negative quantity does not hold stock.
// 20261222 CL/SS SST-1199 CodeRabbit: a refused delivery from Genfakturer leaves the stock as it was.

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class BatchReservationPickTest extends CharacterizationTestCase
{
    /** An item group with stock and batch control, copied from the fixture's stock group. */
    private static int $batchGroup = 0;

    private function deliver(int $orderId, float $qty): void
    {
        self::runChild('run_order_lifecycle.php', ['deliver', $orderId, $qty, CharacterizationEnv::testDb()]);
    }

    private static function lineId(int $orderId): int
    {
        return (int)self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0', [$orderId])['id'];
    }

    /** A stock item in an item group with batch control. */
    private function batchItem(): array
    {
        $item = self::$fx->item(['beholdning' => 0.0, 'kostpris' => 50.00]);
        if (self::$batchGroup === 0) {
            $from = self::one("SELECT * FROM grupper WHERE art = 'VG' AND kodenr::text = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$regnaar]);
            unset($from['id']);
            $from['kodenr'] = (string)(9440 + random_int(0, 99));
            $from['beskrivelse'] = 'Batch-kontrol (SST-1199 test)';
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
     * Batches of $item on warehouse 1, in the order given; the first expires first, so FEFO takes it first.
     *
     * @param array<string, float> $quantities name => quantity
     * @return array<string, int> name => batch id
     */
    private static function batches(array $item, array $quantities): array
    {
        $out = [];
        $day = 10;
        $total = 0.0;
        foreach ($quantities as $name => $qty) {
            $out[$name] = (int)self::one(
                'INSERT INTO batch_kob (linje_id, vare_id, ordre_id, kobsdate, fakturadate, due_date, antal, rest, pris, lager, variant_id)
                 VALUES (0, $1, 0, $2, $2, $3, $4, $4, 100, 1, 0) RETURNING id',
                [$item['id'], date('Y-m-d', strtotime("-$day days")), date('Y-m-d', strtotime('+' . (10 * $day) . ' days')), $qty]
            )['id'];
            $day++;
            $total += $qty;
        }
        self::rows('INSERT INTO lagerstatus (vare_id, variant_id, beholdning, lager) VALUES ($1, 0, $2, 1)', [$item['id'], $total]);
        self::rows('UPDATE varer SET beholdning = $1 WHERE id = $2', [$total, $item['id']]);
        return $out;
    }

    /** An order with $qty of $item on warehouse 1; returns [order id, line id]. */
    private function order(array $item, float $qty): array
    {
        $sale = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => $qty]]);
        $line = self::lineId($sale['id']);
        self::rows('UPDATE ordrelinjer SET lager = 1 WHERE id = $1', [$line]);
        return [$sale['id'], $line];
    }

    /** What «Gem» in the batch window (debitor/batch.php) saves for a choice of $qty on $batch. */
    private static function reserve(int $line, array $item, int $batch, float $qty): void
    {
        self::rows('INSERT INTO reservation (linje_id, vare_id, batch_kob_id, antal, lager) VALUES ($1, $2, $3, $4, 1)', [$line, $item['id'], $batch, $qty]);
    }

    private static function rest(int $batchId): float
    {
        return (float)self::one('SELECT rest FROM batch_kob WHERE id = $1', [$batchId])['rest'];
    }

    /** batch id => quantity the line was delivered from. @return array<int, float> */
    private static function soldFrom(int $line): array
    {
        $out = [];
        foreach (self::rows('SELECT batch_kob_id, antal FROM batch_salg WHERE linje_id = $1 ORDER BY id', [$line]) as $r) {
            $out[(int)$r['batch_kob_id']] = ($out[(int)$r['batch_kob_id']] ?? 0) + (float)$r['antal'];
        }
        return $out;
    }

    /** The ticket's steps: X fully reserved by order 1, order 2 without a choice, then order 1. */
    public function test_a_line_without_a_choice_does_not_take_units_another_order_reserved(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 4, 'Y' => 5]);
        [$order1, $line1] = $this->order($item, 4);
        self::reserve($line1, $item, $b['X'], 4);
        [$order2, $line2] = $this->order($item, 2);

        $this->deliver($order2, 2);

        $this->assertSame([$b['Y'] => 2.0], self::soldFrom($line2), 'order 2 is delivered from Y, not from the units order 1 holds on X');
        $this->assertEqualsWithDelta(4.0, self::rest($b['X']), 0.001);
        $this->assertEqualsWithDelta(3.0, self::rest($b['Y']), 0.001);

        $this->deliver($order1, 4);

        $this->assertSame([$b['X'] => 4.0], self::soldFrom($line1), 'order 1 gets its reservation');
        $this->assertEqualsWithDelta(0.0, self::rest($b['X']), 0.001, 'X ends at 0, not -2');
        $this->assertEqualsWithDelta(3.0, self::rest($b['Y']), 0.001);
        $this->assertNull(self::one('SELECT linje_id FROM reservation WHERE linje_id IN ($1, $2)', [$line1, $line2]), 'no reservation is left behind');
    }

    /** What another order holds is skipped; the rest of the batch is still picked first. */
    public function test_the_unreserved_part_of_a_batch_is_still_picked_first(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 4, 'Y' => 5]);
        [$order1, $line1] = $this->order($item, 3);
        self::reserve($line1, $item, $b['X'], 3);
        [$order2, $line2] = $this->order($item, 2);

        $this->deliver($order2, 2);

        $this->assertSame([$b['X'] => 1.0, $b['Y'] => 1.0], self::soldFrom($line2), 'the free 1 on X, then 1 from Y');

        $this->deliver($order1, 3);

        $this->assertEqualsWithDelta(0.0, self::rest($b['X']), 0.001);
        $this->assertEqualsWithDelta(4.0, self::rest($b['Y']), 0.001);
    }

    /** No free stock left: the delivery stops with the existing message and writes nothing. */
    public function test_a_delivery_stops_when_other_orders_hold_all_the_stock(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 4]);
        [$order1, $line1] = $this->order($item, 4);
        self::reserve($line1, $item, $b['X'], 4);
        [$order2, $line2] = $this->order($item, 2);

        $this->deliver($order2, 2);

        $this->assertSame([], self::soldFrom($line2), 'nothing is delivered');
        $this->assertEqualsWithDelta(4.0, self::rest($b['X']), 0.001);
        $this->assertNull(self::one('SELECT linje_id FROM reservation WHERE linje_id = $1', [$line2]), 'no reservation is saved for order 2');
        $this->assertEqualsWithDelta(4.0, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning'], 0.001, 'the stock is rolled back');

        $this->deliver($order1, 4);

        $this->assertEqualsWithDelta(0.0, self::rest($b['X']), 0.001, 'order 1 still gets its 4');
    }

    /** Without reservations elsewhere the pick is as before: the first-expiring batch is emptied first. */
    public function test_a_pick_without_other_reservations_is_as_before(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 4, 'Y' => 5]);
        [$order, $line] = $this->order($item, 6);

        $this->deliver($order, 6);

        $this->assertSame([$b['X'] => 4.0, $b['Y'] => 2.0], self::soldFrom($line));
        $this->assertEqualsWithDelta(0.0, self::rest($b['X']), 0.001);
        $this->assertEqualsWithDelta(3.0, self::rest($b['Y']), 0.001);
    }

    /** @return array<string, array{float, float}> Y's quantity => [Y's rest after both orders] */
    public static function fractionalSplits(): array
    {
        return ['exact split' => [0.7, 0.0], 'stock to spare' => [0.8, 0.1]];
    }

    /**
     * Another line holds 0.1 of X's 0.2, so 0.8 is 0.1 from X and 0.7 from Y. 0.8 - 0.1 - 0.7 and 0.1 + 0.7 are
     * not exactly 0.8 in floating point; the delivery must still match.
     */
    #[DataProvider('fractionalSplits')]
    public function test_a_fractional_split_around_a_reservation_is_delivered(float $y, float $yAfter): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 0.2, 'Y' => $y]);
        [$order1, $line1] = $this->order($item, 0.1);
        self::reserve($line1, $item, $b['X'], 0.1);
        [$order2, $line2] = $this->order($item, 0.8);

        $this->deliver($order2, 0.8);

        $sold = self::soldFrom($line2);
        $this->assertCount(2, $sold, 'delivered from both batches');
        $this->assertEqualsWithDelta(0.1, $sold[$b['X']] ?? 0, 0.0001, 'the free 0.1 on X');
        $this->assertEqualsWithDelta(0.7, $sold[$b['Y']] ?? 0, 0.0001, '0.7 from Y');
        $this->assertEqualsWithDelta(0.1, (float)self::one('SELECT antal FROM reservation WHERE linje_id = $1', [$line1])['antal'], 0.0001, 'order 1 keeps its 0.1');

        $this->deliver($order1, 0.1);

        $this->assertEqualsWithDelta(0.1, array_sum(self::soldFrom($line1)), 0.0001);
        $this->assertEqualsWithDelta(0.0, self::rest($b['X']), 0.0001);
        $this->assertEqualsWithDelta($yAfter, self::rest($b['Y']), 0.0001);
    }

    /** A real shortage of 0.001 still stops the delivery without writes. */
    public function test_a_fractional_shortage_still_stops_the_delivery(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 0.2, 'Y' => 0.699]);
        [, $line1] = $this->order($item, 0.1);
        self::reserve($line1, $item, $b['X'], 0.1);
        [$order2, $line2] = $this->order($item, 0.8);

        $this->deliver($order2, 0.8);

        $this->assertSame([], self::soldFrom($line2), 'nothing is delivered');
        $this->assertEqualsWithDelta(0.2, self::rest($b['X']), 0.0001);
        $this->assertEqualsWithDelta(0.699, self::rest($b['Y']), 0.0001);
        $this->assertNull(self::one('SELECT linje_id FROM reservation WHERE linje_id = $1', [$line2]), 'no reservation is saved for order 2');
    }

    /** @return array<string, array{float}> Y's quantity */
    public static function followUpStock(): array
    {
        return ['exact stock' => [2.0], 'stock to spare' => [5.0]];
    }

    private static function line(int $line): array
    {
        return self::one('SELECT antal, leveret FROM ordrelinjer WHERE id = $1', [$line]);
    }

    /**
     * Order A holds 3 of X's 4. Order B of 3 is delivered 2 (1 X + 1 Y, two sale rows) and then 1: the second
     * delivery takes 1, not 3 minus the last row's 1.
     */
    #[DataProvider('followUpStock')]
    public function test_a_follow_up_delivery_after_a_split_takes_what_is_left(float $y): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 4, 'Y' => $y]);
        [$orderA, $lineA] = $this->order($item, 3);
        self::reserve($lineA, $item, $b['X'], 3);
        [$orderB, $lineB] = $this->order($item, 3);

        $this->deliver($orderB, 2);
        $this->assertSame([$b['X'] => 1.0, $b['Y'] => 1.0], self::soldFrom($lineB));

        $this->deliver($orderB, 1);

        $this->assertSame([$b['X'] => 1.0, $b['Y'] => 2.0], self::soldFrom($lineB), 'the last 1 from Y');
        $this->assertEqualsWithDelta(3.0, (float)self::line($lineB)['leveret'], 0.001, 'B is fully delivered');
        $this->assertNull(self::one('SELECT linje_id FROM reservation WHERE linje_id = $1', [$lineB]), 'no reservation is left for B');
        $this->assertEqualsWithDelta(3.0, (float)self::one('SELECT antal FROM reservation WHERE linje_id = $1', [$lineA])['antal'], 0.001, 'A still holds 3');
        $this->assertEqualsWithDelta($y - 2, self::rest($b['Y']), 0.001);

        $this->deliver($orderA, 3);

        $this->assertSame([$b['X'] => 3.0], self::soldFrom($lineA));
        $this->assertEqualsWithDelta(0.0, self::rest($b['X']), 0.001);

        if ($y > 2) {
            [$orderC, $lineC] = $this->order($item, 3);
            $this->deliver($orderC, 3);
            $this->assertSame([$b['Y'] => 3.0], self::soldFrom($lineC), 'a third order gets the rest of Y');
            $this->assertEqualsWithDelta(0.0, self::rest($b['Y']), 0.001);
        }
    }

    /** Partial deliveries smaller than what is left each take only what is delivered then, and hold nothing in between. */
    public function test_partial_deliveries_take_only_the_quantity_delivered_now(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 4, 'Y' => 5]);
        [, $lineA] = $this->order($item, 3);
        self::reserve($lineA, $item, $b['X'], 3);
        [$orderB, $lineB] = $this->order($item, 5);

        $this->deliver($orderB, 2);
        $this->deliver($orderB, 1);

        $this->assertSame([$b['X'] => 1.0, $b['Y'] => 2.0], self::soldFrom($lineB));
        $this->assertNull(self::one('SELECT linje_id FROM reservation WHERE linje_id = $1', [$lineB]), 'nothing is held for the 2 not delivered yet');
        $this->assertEqualsWithDelta(3.0, (float)self::line($lineB)['leveret'], 0.001);

        $this->deliver($orderB, 2);

        $this->assertSame([$b['X'] => 1.0, $b['Y'] => 4.0], self::soldFrom($lineB));
        $this->assertEqualsWithDelta(5.0, (float)self::line($lineB)['leveret'], 0.001);
        $this->assertEqualsWithDelta(3.0, self::rest($b['X']), 0.001, "A's 3 are still on X");
        $this->assertEqualsWithDelta(1.0, self::rest($b['Y']), 0.001);
    }

    /**
     * Quick invoicing (debitor/levering.php?hurtigfakt=on) after a partial delivery: levering() works out the rest in
     * memory and does not store it in ordrelinjer.leveres, which the first delivery cleared.
     */
    public function test_quick_invoicing_after_a_partial_delivery_delivers_the_rest(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 5]);
        [$order, $line] = $this->order($item, 3);
        $this->deliver($order, 2);
        $this->assertEqualsWithDelta(0.0, (float)self::one('SELECT leveres FROM ordrelinjer WHERE id = $1', [$line])['leveres'], 0.001, 'the first delivery clears leveres');

        self::runChild('run_order_lifecycle.php', ['quickdeliver', $order, CharacterizationEnv::testDb()]);

        $this->assertSame([$b['X'] => 3.0], self::soldFrom($line));
        $this->assertEqualsWithDelta(3.0, (float)self::line($line)['leveret'], 0.001);
        $this->assertEqualsWithDelta(2.0, self::rest($b['X']), 0.001);
        $this->assertNull(self::one('SELECT linje_id FROM reservation WHERE linje_id = $1', [$line]), 'nothing is held');
    }

    /** The same with another order's hold on the first-expiring batch: the rest comes from the free batch. */
    public function test_quick_invoicing_leaves_another_orders_hold(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 4, 'Y' => 5]);
        [$orderA, $lineA] = $this->order($item, 3);
        self::reserve($lineA, $item, $b['X'], 3);
        [$orderB, $lineB] = $this->order($item, 3);
        $this->deliver($orderB, 2);

        self::runChild('run_order_lifecycle.php', ['quickdeliver', $orderB, CharacterizationEnv::testDb()]);

        $this->assertSame([$b['X'] => 1.0, $b['Y'] => 2.0], self::soldFrom($lineB));
        $this->assertEqualsWithDelta(3.0, (float)self::line($lineB)['leveret'], 0.001);
        $this->assertEqualsWithDelta(3.0, (float)self::one('SELECT antal FROM reservation WHERE linje_id = $1', [$lineA])['antal'], 0.001, 'A still holds 3');

        $this->deliver($orderA, 3);

        $this->assertEqualsWithDelta(0.0, self::rest($b['X']), 0.001);
        $this->assertEqualsWithDelta(3.0, self::rest($b['Y']), 0.001);
    }

    /**
     * Order A holds 0.2 of X's 0.3; order B of 0.7 is delivered 0.3 (0.1 X + 0.2 Y, two sale rows) and then 0.4. The
     * earlier deliveries 0.1 + 0.2 plus 0.4 are just over 0.7 in floating point; the second delivery must still pass
     * the «Der er sat for meget til levering» check, while 0.401 is still refused.
     */
    public function test_a_fractional_follow_up_delivery_after_a_split_is_delivered(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 0.3, 'Y' => 0.6]);
        [$orderA, $lineA] = $this->order($item, 0.2);
        self::reserve($lineA, $item, $b['X'], 0.2);
        [$orderB, $lineB] = $this->order($item, 0.7);

        $this->deliver($orderB, 0.3);

        $sold = self::soldFrom($lineB);
        $this->assertCount(2, $sold, 'the first delivery is split over both batches');
        $this->assertEqualsWithDelta(0.1, $sold[$b['X']] ?? 0, 0.0001, 'the free 0.1 on X');
        $this->assertEqualsWithDelta(0.2, $sold[$b['Y']] ?? 0, 0.0001, '0.2 from Y');

        $this->deliver($orderB, 0.401);

        $this->assertEqualsWithDelta(0.3, array_sum(self::soldFrom($lineB)), 0.0001, '0.401 more than 0.7 is refused');
        $this->assertEqualsWithDelta(0.3, (float)self::line($lineB)['leveret'], 0.0001);
        $this->assertEqualsWithDelta(0.4, self::rest($b['Y']), 0.0001);

        $this->deliver($orderB, 0.4);

        $sold = self::soldFrom($lineB);
        $this->assertEqualsWithDelta(0.1, $sold[$b['X']] ?? 0, 0.0001);
        $this->assertEqualsWithDelta(0.6, $sold[$b['Y']] ?? 0, 0.0001, 'the last 0.4 from Y');
        $this->assertEqualsWithDelta(0.7, (float)self::line($lineB)['leveret'], 0.0001, 'B is fully delivered');
        $this->assertNull(self::one('SELECT linje_id FROM reservation WHERE linje_id = $1', [$lineB]), 'no reservation is left for B');
        $this->assertEqualsWithDelta(0.0, self::rest($b['Y']), 0.0001);

        $this->deliver($orderA, 0.2);

        $this->assertEqualsWithDelta(0.2, self::soldFrom($lineA)[$b['X']] ?? 0, 0.0001, 'A still gets its 0.2 from X');
        $this->assertEqualsWithDelta(0.0, self::rest($b['X']), 0.0001);
    }

    /** A line's own reservation is not counted as held by someone else. */
    public function test_a_lines_own_reservation_is_delivered_as_chosen(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 4, 'Y' => 5]);
        [$order, $line] = $this->order($item, 2);
        self::reserve($line, $item, $b['Y'], 2);

        $this->deliver($order, 2);

        $this->assertSame([$b['Y'] => 2.0], self::soldFrom($line));
        $this->assertEqualsWithDelta(4.0, self::rest($b['X']), 0.001);
    }

    /** slet_ordre() deletes an order's lines but not their reservations; such a row holds nothing. */
    public function test_a_reservation_left_by_a_deleted_order_does_not_hold_stock(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 4, 'Y' => 5]);
        [$deleted, $deletedLine] = $this->order($item, 4);
        self::reserve($deletedLine, $item, $b['X'], 4);
        self::rows('DELETE FROM ordrelinjer WHERE ordre_id = $1', [$deleted]);
        self::rows('DELETE FROM ordrer WHERE id = $1', [$deleted]);
        [$order, $line] = $this->order($item, 2);

        $this->deliver($order, 2);

        $this->assertSame([$b['X'] => 2.0], self::soldFrom($line), 'X expires first and nothing real holds it');
        $this->assertEqualsWithDelta(2.0, self::rest($b['X']), 0.001);
        $this->assertEqualsWithDelta(5.0, self::rest($b['Y']), 0.001);
    }

    /** debitor/ordre.php trims a reservation only while the line's quantity is above 0; a line set to 0 or turned into a return holds nothing. */
    #[DataProvider('lineQuantitiesThatHoldNothing')]
    public function test_a_reservation_on_a_line_set_to_zero_or_below_does_not_hold_stock(float $quantity): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 4, 'Y' => 5]);
        [, $heldLine] = $this->order($item, 4);
        self::reserve($heldLine, $item, $b['X'], 4);
        self::rows('UPDATE ordrelinjer SET antal = $1 WHERE id = $2', [$quantity, $heldLine]);
        [$order, $line] = $this->order($item, 2);

        $this->deliver($order, 2);

        $this->assertSame([$b['X'] => 2.0], self::soldFrom($line), 'X expires first and the emptied line holds nothing');
        $this->assertEqualsWithDelta(2.0, self::rest($b['X']), 0.001);
        $this->assertEqualsWithDelta(5.0, self::rest($b['Y']), 0.001);
    }

    public static function lineQuantitiesThatHoldNothing(): array
    {
        return ['set to 0' => [0.0], 'turned into a return' => [-2.0]];
    }

    /** A GET of a page, or a POST of its form, as support/run_debitor_order_page.php draws it. */
    private function page(string $page, string $query, array $post = []): string
    {
        $res = $this->runChildJson(
            'run_debitor_order_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), $page]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "$page?$query crashed");
        return $res['html'];
    }

    /**
     * Genfakturer with Komplet copies an invoiced subscription and delivers the copy outside genfakt()'s transaction.
     * When other orders hold the batch, the delivery stops after linjeopdat() has taken the stock off varer and
     * lagerstatus; the stock must be as it was.
     */
    public function test_a_refused_delivery_from_genfakturer_leaves_the_stock_as_it_was(): void
    {
        $item = $this->batchItem();
        $b = self::batches($item, ['X' => 6]);
        [$subscription] = $this->order($item, 2);
        self::rows("UPDATE ordrer SET procenttillag = 0, nextfakt = CURRENT_DATE + interval '1 month' WHERE id = $1", [$subscription]);
        $out = $this->runChildJson('run_order_invoice.php', ['invoice', $subscription, CharacterizationEnv::testDb()]);
        $this->assertSame('OK', $out['bogfor'], 'precondition: the subscription is invoiced');
        [$heldOrder, $heldLine] = $this->order($item, 4);
        self::reserve($heldLine, $item, $b['X'], 4);
        $stock = fn (): array => [
            (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning'],
            (float)self::one('SELECT beholdning FROM lagerstatus WHERE vare_id = $1 AND lager = 1', [$item['id']])['beholdning'],
            self::rest($b['X']),
        ];
        $this->assertEqualsWithDelta(4.0, self::rest($b['X']), 0.001, 'precondition: 4 left, all held by the other order');
        $before = $stock();

        $html = $this->page('debitor/genfakturer.php', "id=$subscription");
        $this->assertSame(1, preg_match('/name=Ok value=([^ >]+)/', $html, $ok), 'the page draws its Ok button');
        $html = $this->page('debitor/genfakturer.php', "id=$subscription", ['Ok' => $ok[1], 'org_nr' => '0', 'komplet' => '1', 'fakt_dato' => '0', 'opdat_pris' => '0', 'opdat_text' => '0', 'slet_gfdato' => '0']);

        $this->assertStringContainsString('Reserveret antal stemmer ikke overens med antal til levering', $html, 'the delivery is refused');
        $copy = (int)self::one('SELECT max(id) AS id FROM ordrer WHERE id > $1', [$heldOrder])['id'];
        $this->assertSame([], self::rows('SELECT id FROM batch_salg WHERE ordre_id = $1', [$copy]), 'nothing is delivered');
        $this->assertEqualsWithDelta($before, $stock(), 0.001, 'varer, lagerstatus and the batch are as they were');
    }
}
