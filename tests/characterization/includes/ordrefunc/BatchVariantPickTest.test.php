<?php
// tests/characterization/includes/ordrefunc/BatchVariantPickTest.test.php
//
// SST-1174: the batch window (debitor/batch.php), batch() and linjeopdat() picked purchase batches (batch_kob) by
// item only, not by the order line's variant. A line with variant A was delivered from variant B's batch: B's rest went
// down while A's stock went down. They now take only the line's own variant's batches; a line without a variant
// takes any batch of the item, as before. All data is made up.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1174 Created.
// 20261219 CL/MMR SST-1174 Codex round 1: Gem with one unit of each variant, and with a later batch of the line's variant, then delivery.
// 20261219 CL/MMR SST-1174 Codex round 2: stock another order reserved, an incoming purchase choice and the saved warehouse are kept.
// 20261224 CL/MMR SST-1174 Codex round 3: a part delivery with a stale choice and an incoming purchase, next to the same with a valid choice.
// 20261224 CL/MMR SST-1174 Codex round 4: too little free stock of the variant stops the delivery; a deleted or 0/-1 line's reservation holds nothing.

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

final class BatchVariantPickTest extends CharacterizationTestCase
{
    /** An item group with stock and batch control, copied from the fixture's stock group. */
    private static int $batchGroup = 0;

    private function deliver(int $orderId, float $qty): array
    {
        return $this->runChildJson('run_order_lifecycle.php', ['deliver', $orderId, $qty, CharacterizationEnv::testDb()]);
    }

    private static function lineId(int $orderId): int
    {
        return (int)self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0', [$orderId])['id'];
    }

    /** A stock item, in an item group with batch control when $batchControl. */
    private function stockItem(bool $batchControl): array
    {
        $item = self::$fx->item(['beholdning' => 9.0, 'kostpris' => 50.00]);
        if (!$batchControl) {
            return $item;
        }
        if (self::$batchGroup === 0) {
            $from = self::one("SELECT * FROM grupper WHERE art = 'VG' AND kodenr::text = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$regnaar]);
            unset($from['id']);
            $from['kodenr'] = (string)(9340 + random_int(0, 99));
            $from['beskrivelse'] = 'Batch-kontrol (SST-1174 test)';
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
     * Variants A and B of $item on warehouse 1: 5 of A and 4 of B, each with its own batch and lagerstatus row.
     * B's batch is made first and expires first, so an item-only pick (lowest id, FEFO or FIFO) takes B's.
     * Without $variants both batches are the item's own (variant 0).
     *
     * @return array{A: array{variant: int, batch: int}, B: array{variant: int, batch: int}}
     */
    private static function twoBatches(array $item, bool $variants = true): array
    {
        $out = [];
        foreach (['B' => [4, '-3 days', '+10 days'], 'A' => [5, '-2 days', '+60 days']] as $name => [$qty, $bought, $expires]) {
            $variant = $variants ? (int)self::one(
                'INSERT INTO variant_varer (vare_id, variant_type, variant_beholdning, variant_stregkode, lager) VALUES ($1, 0, $2, $3, 0) RETURNING id',
                [$item['id'], $qty, "SST1174-{$item['id']}-$name"]
            )['id'] : 0;
            $batch = (int)self::one(
                'INSERT INTO batch_kob (linje_id, vare_id, ordre_id, kobsdate, fakturadate, due_date, antal, rest, pris, lager, variant_id)
                 VALUES (0, $1, 0, $2, $2, $3, $4, $4, 100, 1, $5) RETURNING id',
                [$item['id'], date('Y-m-d', strtotime($bought)), date('Y-m-d', strtotime($expires)), $qty, $variant]
            )['id'];
            self::rows('INSERT INTO lagerstatus (vare_id, variant_id, beholdning, lager) VALUES ($1, $2, $3, 1)', [$item['id'], $variant, $qty]);
            $out[$name] = ['variant' => $variant, 'batch' => $batch];
        }
        return $out;
    }

    /** An order with $qty of $item's $variant on warehouse 1; returns [order id, line id]. */
    private function order(array $item, float $qty, int $variant): array
    {
        $sale = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => $qty]]);
        $line = self::lineId($sale['id']);
        self::rows('UPDATE ordrelinjer SET lager = 1, variant_id = $1 WHERE id = $2', [$variant, $line]);
        return [$sale['id'], $line];
    }

    private static function rest(int $batchId): float
    {
        return (float)self::one('SELECT rest FROM batch_kob WHERE id = $1', [$batchId])['rest'];
    }

    /** The batch ids the line's delivery was taken from. @return list<int> */
    private static function soldFrom(int $line): array
    {
        return array_map(fn (array $r): int => (int)$r['batch_kob_id'], self::rows('SELECT batch_kob_id FROM batch_salg WHERE linje_id = $1 ORDER BY id', [$line]));
    }

    public function test_a_batch_item_variant_is_delivered_automatically_from_its_own_batch(): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        [$order, $line] = $this->order($item, 2, $b['A']['variant']);

        $this->deliver($order, 2);

        $this->assertSame([$b['A']['batch']], self::soldFrom($line), "A is delivered from A's batch");
        $this->assertEqualsWithDelta(3.0, self::rest($b['A']['batch']), 0.001, "A's batch");
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's batch is not touched");
    }

    public function test_a_reservation_on_another_variants_batch_is_not_used(): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        [$order, $line] = $this->order($item, 2, $b['A']['variant']);
        // As the batch window saved it before it showed only the line's variant
        self::rows('INSERT INTO reservation (linje_id, vare_id, batch_kob_id, antal, lager) VALUES ($1, $2, $3, 2, 0)', [$line, $item['id'], $b['B']['batch']]);

        $this->deliver($order, 2);

        $this->assertSame([$b['A']['batch']], self::soldFrom($line));
        $this->assertEqualsWithDelta(3.0, self::rest($b['A']['batch']), 0.001, "A's batch");
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's batch");
        $this->assertNull(self::one('SELECT linje_id FROM reservation WHERE linje_id = $1', [$line]), 'no reservation is left behind');
    }

    public function test_a_reservation_on_the_lines_own_variants_batch_is_used(): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        // A second batch of A that expires last, picked by hand
        $second = (int)self::one(
            "INSERT INTO batch_kob (linje_id, vare_id, ordre_id, kobsdate, fakturadate, due_date, antal, rest, pris, lager, variant_id)
             VALUES (0, $1, 0, now(), now(), now() + interval '90 days', 3, 3, 100, 1, $2) RETURNING id",
            [$item['id'], $b['A']['variant']]
        )['id'];
        [$order, $line] = $this->order($item, 2, $b['A']['variant']);
        self::rows('INSERT INTO reservation (linje_id, vare_id, batch_kob_id, antal, lager) VALUES ($1, $2, $3, 2, 0)', [$line, $item['id'], $second]);

        $this->deliver($order, 2);

        $this->assertSame([$second], self::soldFrom($line), 'the batch picked by hand');
        $this->assertEqualsWithDelta(1.0, self::rest($second), 0.001);
        $this->assertEqualsWithDelta(5.0, self::rest($b['A']['batch']), 0.001);
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001);
    }

    /**
     * Saves the batch window (Gem) for $line with $picks as batch id => quantity, as a form drawn before SST-1174
     * (which listed every variant's batches) posts it.
     *
     * @param array<int, float> $picks
     */
    private function saveWindow(int $line, int $itemId, float $qty, array $picks, array $rests, array $incoming = [], int $lager = 0): void
    {
        $body = ['submit' => 'Gem', 'vare_id' => $itemId, 'antal' => $qty, 'lager' => $lager ?: '', 'art' => 'DO', 'status' => 1, 'batch_antal' => count($picks) + count($incoming)];
        $x = 0;
        foreach ($picks as $batchId => $antal) {
            $x++;
            $body["batch_kob_id_$x"] = $batchId;
            $body["valg_$x"] = $antal;
            $body["rest_$x"] = $rests[$batchId];
        }
        // A purchase not received yet, as the window lists it under «Varer på vej»
        foreach ($incoming as $purchaseLine => $antal) {
            $x++;
            $body["batch_kob_id_$x"] = 0;
            $body["res_linje_id_$x"] = $purchaseLine;
            $body["valg_$x"] = $antal;
            $body["rest_$x"] = $antal;
        }
        $this->runChildJson('run_batch_window_page.php', ["linje_id=$line", http_build_query($body), CharacterizationEnv::sessionId()]);
    }

    public function test_a_choice_of_one_of_each_variant_is_delivered_from_the_lines_own_variant(): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        [$order, $line] = $this->order($item, 2, $b['A']['variant']);
        $this->saveWindow($line, $item['id'], 2, [$b['B']['batch'] => 1, $b['A']['batch'] => 1], [$b['B']['batch'] => 4, $b['A']['batch'] => 5]);
        $this->assertSame('2', self::one('SELECT count(*) AS n FROM reservation WHERE linje_id = $1', [$line])['n'], 'Gem saved both choices');

        $this->deliver($order, 2);

        $this->assertSame([$b['A']['batch']], self::soldFrom($line), "both units from A's batch");
        $this->assertEqualsWithDelta(3.0, self::rest($b['A']['batch']), 0.001, "A's batch");
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's batch");
        $this->assertSame('0', self::one('SELECT count(*) AS n FROM reservation WHERE linje_id = $1', [$line])['n'], 'no reservation is left behind');
    }

    public function test_a_choice_of_a_later_batch_of_the_variant_is_kept_when_the_other_variants_part_is_dropped(): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        $later = (int)self::one(
            "INSERT INTO batch_kob (linje_id, vare_id, ordre_id, kobsdate, fakturadate, due_date, antal, rest, pris, lager, variant_id)
             VALUES (0, $1, 0, now(), now(), now() + interval '90 days', 3, 3, 100, 1, $2) RETURNING id",
            [$item['id'], $b['A']['variant']]
        )['id'];
        [$order, $line] = $this->order($item, 2, $b['A']['variant']);
        $this->saveWindow($line, $item['id'], 2, [$b['B']['batch'] => 1, $later => 1], [$b['B']['batch'] => 4, $later => 3]);

        $this->deliver($order, 2);

        $this->assertEqualsWithDelta(2.0, self::rest($later), 0.001, 'the batch picked by hand gives its 1');
        $this->assertEqualsWithDelta(4.0, self::rest($b['A']['batch']), 0.001, "the missing 1 from A's first-expiring batch");
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's batch");
        $this->assertEqualsWithDelta(2.0, (float)self::one('SELECT sum(antal) AS n FROM batch_salg WHERE linje_id = $1', [$line])['n'], 0.001);
    }

    public function test_a_batch_another_order_has_reserved_is_not_taken(): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        $late = (int)self::one(
            "INSERT INTO batch_kob (linje_id, vare_id, ordre_id, kobsdate, fakturadate, due_date, antal, rest, pris, lager, variant_id)
             VALUES (0, $1, 0, now(), now(), now() + interval '90 days', 3, 3, 100, 1, $2) RETURNING id",
            [$item['id'], $b['A']['variant']]
        )['id'];
        [$other, $otherLine] = $this->order($item, 5, $b['A']['variant']);
        $this->saveWindow($otherLine, $item['id'], 5, [$b['A']['batch'] => 5], [$b['A']['batch'] => 5]);
        [$order, $line] = $this->order($item, 2, $b['A']['variant']);
        $this->saveWindow($line, $item['id'], 2, [$b['B']['batch'] => 2], [$b['B']['batch'] => 4]);

        $this->deliver($order, 2);
        $this->deliver($other, 5);

        $this->assertSame([$late], self::soldFrom($line), 'the stale B choice is replaced from A stock nobody has reserved');
        $this->assertSame([$b['A']['batch']], self::soldFrom($otherLine), 'the other order gets the 5 it reserved');
        $this->assertEqualsWithDelta(0.0, self::rest($b['A']['batch']), 0.001, 'never below 0');
        $this->assertEqualsWithDelta(1.0, self::rest($late), 0.001);
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001);
    }

    /** @return array<string, array{0: list<string>, 1: float, 2: float}> picks besides 1 incoming, quantity, A's rest after */
    public static function withIncoming(): array
    {
        return [
            '1 A + 1 B + 1 incoming for 3' => [['A', 'B'], 3.0, 3.0],
            '1 B + 1 incoming for 2' => [['B'], 2.0, 4.0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('withIncoming')]
    public function test_an_incoming_purchase_choice_keeps_its_link(array $picks, float $qty, float $restA): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        $purchase = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => $item, 'antal' => 5, 'pris' => 100.00]]);
        $purchaseLine = self::lineId($purchase['id']);
        [$order, $line] = $this->order($item, $qty, $b['A']['variant']);
        $chosen = [];
        $rests = [];
        foreach ($picks as $name) {
            $chosen[$b[$name]['batch']] = 1;
            $rests[$b[$name]['batch']] = $name === 'A' ? 5 : 4;
        }
        $this->saveWindow($line, $item['id'], $qty, $chosen, $rests, [$purchaseLine => 1]);

        $this->deliver($order, $qty);

        $this->assertEqualsWithDelta($restA, self::rest($b['A']['batch']), 0.001, "A's batch gives what the incoming 1 does not");
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's batch");
        $unbatched = self::one('SELECT id, antal FROM batch_salg WHERE linje_id = $1 AND COALESCE(batch_kob_id, 0) = 0', [$line]);
        $this->assertNotNull($unbatched, 'the incoming unit is delivered as before, without a batch');
        $this->assertEqualsWithDelta(1.0, (float)$unbatched['antal'], 0.001);
        $this->assertSame(
            (int)$unbatched['id'],
            (int)self::one('SELECT batch_salg_id FROM reservation WHERE linje_id = $1', [$purchaseLine])['batch_salg_id'],
            'the purchase keeps its link to the sale'
        );
        $this->assertEqualsWithDelta($qty, (float)self::one('SELECT sum(antal) AS n FROM batch_salg WHERE linje_id = $1', [$line])['n'], 0.001);
    }

    /**
     * @return array<string, array{0: string, 1: float, 2: float, 3: float}>
     * the variant picked by hand, its quantity, the incoming quantity, the first (part) delivery; the order is for 3
     */
    public static function partDeliveryWithIncoming(): array
    {
        return [
            'stale 1 B + 2 incoming, deliver 1' => ['B', 1.0, 2.0, 1.0],
            'valid 1 A + 2 incoming, deliver 1' => ['A', 1.0, 2.0, 1.0],
            'stale 2 B + 1 incoming, deliver 2' => ['B', 2.0, 1.0, 2.0],
            'valid 2 A + 1 incoming, deliver 2' => ['A', 2.0, 1.0, 2.0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('partDeliveryWithIncoming')]
    public function test_a_part_delivery_takes_the_picked_stock_and_leaves_the_incoming_purchase_waiting(string $picked, float $pickQty, float $incomingQty, float $first): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        $purchase = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => $item, 'antal' => 5, 'pris' => 100.00]]);
        $purchaseLine = self::lineId($purchase['id']);
        [$order, $line] = $this->order($item, 3, $b['A']['variant']);
        $this->saveWindow($line, $item['id'], 3, [$b[$picked]['batch'] => $pickQty], [$b[$picked]['batch'] => $picked === 'A' ? 5 : 4], [$purchaseLine => $incomingQty]);

        $this->deliver($order, $first);

        $this->assertEqualsWithDelta(5.0 - $first, self::rest($b['A']['batch']), 0.001, "the part delivery comes from A's batch");
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's batch");
        $this->assertSame([$b['A']['batch']], self::soldFrom($line), 'no unit without a batch yet');
        $this->assertEqualsWithDelta($first, (float)self::one('SELECT sum(antal) AS n FROM batch_salg WHERE linje_id = $1', [$line])['n'], 0.001);
        $this->assertSame(
            -$line,
            (int)self::one('SELECT batch_salg_id FROM reservation WHERE linje_id = $1', [$purchaseLine])['batch_salg_id'],
            'the incoming purchase still waits for the line'
        );
        $this->assertSame('0', self::one('SELECT count(*) AS n FROM reservation WHERE linje_id = $1 AND batch_kob_id = $2', [$line, $b['B']['batch']])['n'], "no reservation on B's batch is left");

        $this->deliver($order, 3 - $first);

        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's batch after the last delivery");
        $this->assertEqualsWithDelta(3.0, (float)self::one('SELECT sum(antal) AS n FROM batch_salg WHERE linje_id = $1', [$line])['n'], 0.001, 'all 3 delivered');
        // The rest has no choice left, so batch() takes it from A's stock, the same with a stale and a valid choice
        $this->assertEqualsWithDelta(2.0, self::rest($b['A']['batch']), 0.001, "A's batch after the last delivery");
        $this->assertSame([$b['A']['batch'], $b['A']['batch']], self::soldFrom($line), 'both deliveries from A');
    }

    /** @return array<string, array{0: float, 1: bool}> units of A's 5 another active order holds, whether the part delivery goes through */
    public static function heldByAnotherOrder(): array
    {
        return [
            '3 held: 2 free' => [3.0, true],
            '4 held: 1 free' => [4.0, false],
            '5 held: none free' => [5.0, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('heldByAnotherOrder')]
    public function test_a_stale_choice_the_variant_cannot_cover_stops_instead_of_using_the_incoming_purchase(float $held, bool $delivered): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        $purchase = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => $item, 'antal' => 5, 'pris' => 100.00]]);
        $purchaseLine = self::lineId($purchase['id']);
        [, $otherLine] = $this->order($item, $held, $b['A']['variant']);
        $this->saveWindow($otherLine, $item['id'], $held, [$b['A']['batch'] => $held], [$b['A']['batch'] => 5]);
        [$order, $line] = $this->order($item, 3, $b['A']['variant']);
        $this->saveWindow($line, $item['id'], 3, [$b['B']['batch'] => 2], [$b['B']['batch'] => 4], [$purchaseLine => 1]);

        self::runChild('run_order_lifecycle.php', ['deliver', $order, 2, CharacterizationEnv::testDb()]);

        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's batch");
        $this->assertSame(-$line, (int)self::one('SELECT batch_salg_id FROM reservation WHERE linje_id = $1', [$purchaseLine])['batch_salg_id'], 'the incoming purchase still waits for the line');
        $this->assertSame('0', self::one('SELECT count(*) AS n FROM batch_salg WHERE linje_id = $1 AND COALESCE(batch_kob_id, 0) = 0', [$line])['n'], 'no unit is sold from the incoming purchase');
        if ($delivered) {
            $this->assertSame([$b['A']['batch']], self::soldFrom($line), 'the 2 free units of A');
            $this->assertEqualsWithDelta(3.0, self::rest($b['A']['batch']), 0.001, "A's batch");
        } else {
            $this->assertSame([], self::soldFrom($line), 'not enough free A: the delivery stops, as for any batch item without stock');
            $this->assertEqualsWithDelta(5.0, self::rest($b['A']['batch']), 0.001, "A's batch");
            $this->assertSame('1', self::one('SELECT count(*) AS n FROM reservation WHERE linje_id = $1 AND batch_kob_id = $2', [$line, $b['B']['batch']])['n'], 'rolled back: the saved choice is still there');
        }
    }

    public function test_a_stale_choice_without_any_stock_of_the_variant_stops_although_an_incoming_purchase_matches(): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        self::rows('UPDATE batch_kob SET rest = 0 WHERE id = $1', [$b['A']['batch']]);
        $purchase = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => $item, 'antal' => 5, 'pris' => 100.00]]);
        $purchaseLine = self::lineId($purchase['id']);
        [$order, $line] = $this->order($item, 2, $b['A']['variant']);
        $this->saveWindow($line, $item['id'], 2, [$b['B']['batch'] => 1], [$b['B']['batch'] => 4], [$purchaseLine => 1]);

        self::runChild('run_order_lifecycle.php', ['deliver', $order, 1, CharacterizationEnv::testDb()]);

        $this->assertSame('0', self::one('SELECT count(*) AS n FROM batch_salg WHERE linje_id = $1', [$line])['n'], 'nothing is sold');
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's batch");
        $this->assertSame(-$line, (int)self::one('SELECT batch_salg_id FROM reservation WHERE linje_id = $1', [$purchaseLine])['batch_salg_id'], 'the incoming purchase still waits for the line');
    }

    /** @return array<string, array{0: string}> what happened to the other order's line that reserved all of A */
    public static function inactiveHolder(): array
    {
        return [
            'its order is deleted' => ['deleted'],
            'its quantity is 0' => ['zero'],
            'its quantity is -1' => ['negative'],
            'it is active (control)' => ['active'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('inactiveHolder')]
    public function test_a_reservation_of_a_line_that_no_longer_wants_units_does_not_block_the_replacement(string $holder): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        [$other, $otherLine] = $this->order($item, 5, $b['A']['variant']);
        $this->saveWindow($otherLine, $item['id'], 5, [$b['A']['batch'] => 5], [$b['A']['batch'] => 5]);
        if ($holder === 'deleted') {
            // slet_ordre() deletes the order and its lines but leaves their reservations behind
            self::rows('DELETE FROM ordrelinjer WHERE ordre_id = $1', [$other]);
            self::rows('DELETE FROM ordrer WHERE id = $1', [$other]);
        } elseif ($holder !== 'active') {
            self::rows('UPDATE ordrelinjer SET antal = $1 WHERE id = $2', [$holder === 'zero' ? 0 : -1, $otherLine]);
        }
        [$order, $line] = $this->order($item, 2, $b['A']['variant']);
        $this->saveWindow($line, $item['id'], 2, [$b['B']['batch'] => 2], [$b['B']['batch'] => 4]);

        self::runChild('run_order_lifecycle.php', ['deliver', $order, 2, CharacterizationEnv::testDb()]);

        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's batch");
        if ($holder === 'active') {
            $this->assertSame([], self::soldFrom($line), 'all of A is held by an active line: the delivery stops');
            $this->assertEqualsWithDelta(5.0, self::rest($b['A']['batch']), 0.001, "A's batch");
        } else {
            $this->assertSame([$b['A']['batch']], self::soldFrom($line), 'the left-over reservation holds nothing');
            $this->assertEqualsWithDelta(3.0, self::rest($b['A']['batch']), 0.001, "A's batch");
        }
    }

    public function test_a_stale_choice_saved_for_a_warehouse_is_only_replaced_from_that_warehouse(): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        self::rows('UPDATE batch_kob SET lager = 2 WHERE id = $1', [$b['A']['batch']]); # A only in warehouse 2
        [$order, $line] = $this->order($item, 2, $b['A']['variant']);
        $this->saveWindow($line, $item['id'], 2, [$b['B']['batch'] => 2], [$b['B']['batch'] => 4], [], 1);
        $this->assertSame('1', self::one('SELECT lager FROM reservation WHERE linje_id = $1', [$line])['lager'], 'Gem saved warehouse 1');

        self::runChild('run_order_lifecycle.php', ['deliver', $order, 2, CharacterizationEnv::testDb()]);

        $this->assertSame([], self::soldFrom($line), 'no A in warehouse 1: the delivery stops, as for any batch item without stock');
        $this->assertEqualsWithDelta(5.0, self::rest($b['A']['batch']), 0.001, "A's batch in warehouse 2 is not taken");
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001);
    }

    public function test_a_variant_without_batch_control_is_sold_from_its_own_purchase(): void
    {
        $item = $this->stockItem(false);
        $b = self::twoBatches($item);
        [$order, $line] = $this->order($item, 2, $b['A']['variant']);

        $this->deliver($order, 2);

        $this->assertSame([$b['A']['batch']], self::soldFrom($line));
        $this->assertEqualsWithDelta(3.0, self::rest($b['A']['batch']), 0.001, "A's purchase");
        $this->assertEqualsWithDelta(4.0, self::rest($b['B']['batch']), 0.001, "B's purchase");
    }

    /** @return array<string, array{0: bool}> */
    public static function batchControl(): array
    {
        return ['with batch control' => [true], 'without batch control' => [false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('batchControl')]
    public function test_an_item_without_variants_is_delivered_as_before(bool $batchControl): void
    {
        $item = $this->stockItem($batchControl);
        $b = self::twoBatches($item, false);
        [$order, $line] = $this->order($item, 6, 0);

        $this->deliver($order, 6);

        // The batch made first (and expiring first) is emptied, then the next
        $this->assertSame([$b['B']['batch'], $b['A']['batch']], self::soldFrom($line));
        $this->assertEqualsWithDelta(0.0, self::rest($b['B']['batch']), 0.001);
        $this->assertEqualsWithDelta(3.0, self::rest($b['A']['batch']), 0.001);
    }

    public function test_the_batch_window_offers_only_the_lines_variant(): void
    {
        $item = $this->stockItem(true);
        $b = self::twoBatches($item);
        foreach ($b as $name => ['batch' => $batch]) {
            self::rows("UPDATE batch_kob SET batch_no = $1 WHERE id = $2", ["SST1174-$name-{$item['id']}", $batch]);
        }
        [, $lineA] = $this->order($item, 2, $b['A']['variant']);
        [, $lineNone] = $this->order($item, 2, 0);

        $html = $this->runChildJson('run_batch_window_page.php', ["linje_id=$lineA", '', CharacterizationEnv::sessionId()])['html'];
        $this->assertStringContainsString("SST1174-A-{$item['id']}", $html, "A's batch is offered");
        $this->assertStringNotContainsString("SST1174-B-{$item['id']}", $html, "B's batch is not offered for A");

        $html = $this->runChildJson('run_batch_window_page.php', ["linje_id=$lineNone", '', CharacterizationEnv::sessionId()])['html'];
        $this->assertStringContainsString("SST1174-A-{$item['id']}", $html, 'a line without a variant is offered every batch');
        $this->assertStringContainsString("SST1174-B-{$item['id']}", $html);
    }
}
