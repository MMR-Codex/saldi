<?php
// tests/characterization/includes/ordrefunc/DeleteOrderWithDeliveryTest.test.php
//
// SST-1121: «Massehandlinger: Slet» in Debitor > Ordrer calls slet_ordre() for each marked order. slet_ordre() only
// refused an order with a delivery when the first batch_salg row's id was above 2, so an order whose delivery is one
// of the ledger's first two rows went on to the stock reversal. That reversal used an undefined $variant_id, which
// PostgreSQL refuses for the integer column, and the page stopped with a database error.
// Now any delivery stops the deletion with «Der er leveret varer på ordre N - den kan ikke slettes», and the order,
// its lines, the delivery and the stock stay as they were. An order without a delivery is still deleted, and an order
// id that is not a whole positive number deletes nothing.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261223 CL/MMR SST-1121 Created.
// 20261223 CL/MMR SST-1121 A delivery row with id 0 is refused too, and the refused order keeps its shop link (Codex).

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class DeleteOrderWithDeliveryTest extends CharacterizationTestCase
{
    /** @var list<int> batch_salg rows made by the test, removed again so ids 1 and 2 are free for the next case. */
    private array $deliveries = [];

    protected function tearDown(): void
    {
        foreach ($this->deliveries as $id) {
            self::rows('DELETE FROM batch_salg WHERE id = $1', [$id]);
        }
        $this->deliveries = [];
        parent::tearDown();
    }

    /** @return array<string, array{0: int}> The delivery's batch_salg id. */
    public static function deliveryIds(): array
    {
        return [
            'a delivery row with id 0' => [0],
            'the first delivery in the ledger (id 1)' => [1],
            'the second delivery in the ledger (id 2)' => [2],
            'a later delivery (id 900001)' => [900001],
        ];
    }

    /**
     * An order with a delivery is refused whatever the delivery's id, and nothing changes. Before the fix ids 1 and 2
     * went on to the stock reversal, and the child stopped on the database error without JSON.
     */
    #[DataProvider('deliveryIds')]
    public function test_an_order_with_a_delivery_is_refused_and_left_as_it_was(int $deliveryId): void
    {
        $item = self::$fx->item(['beholdning' => 78.0]);
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 18]], ['status' => 2]);
        $line = self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1', [$order['id']]);
        $this->assertNull(self::one('SELECT id FROM batch_salg WHERE id = $1', [$deliveryId]), "batch_salg id $deliveryId is free");
        self::rows(
            'INSERT INTO batch_salg (id, salgsdate, batch_kob_id, vare_id, variant_id, linje_id, ordre_id, pris, antal, lager)
             VALUES ($1, CURRENT_DATE, 0, $2, 0, $3, $4, 125, 18, 1)',
            [$deliveryId, $item['id'], $line['id'], $order['id']]
        );
        $this->deliveries[] = $deliveryId;
        self::rows('INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, 0, 1, 78)', [$item['id']]);
        self::rows('INSERT INTO shop_ordrer (saldi_id, shop_id) VALUES ($1, 4711)', [$order['id']]);
        $before = $this->snapshot($order['id'], $item['id']);

        $out = $this->runChildJson('run_slet_ordre.php', [(string)$order['id'], CharacterizationEnv::testDb()]);

        $message = "Der er leveret varer på ordre {$order['ordrenr']} - den kan ikke slettes";
        $this->assertSame($message, $out['returned'], 'slet_ordre() returns the refusal');
        $this->assertStringContainsString($message, $out['printed'], 'the refusal is shown to the user');
        $this->assertSame($before, $this->snapshot($order['id'], $item['id']), 'the order, its line, its shop link, the delivery and the stock are unchanged');
    }

    /** An order without a delivery is deleted with its lines and its shop link, and the stock is not touched. */
    public function test_an_order_without_a_delivery_is_deleted(): void
    {
        $item = self::$fx->item(['beholdning' => 78.0]);
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 3]]);
        self::rows('INSERT INTO shop_ordrer (saldi_id, shop_id) VALUES ($1, 4711)', [$order['id']]);

        $out = $this->runChildJson('run_slet_ordre.php', [(string)$order['id'], CharacterizationEnv::testDb()]);

        $this->assertSame('', (string)$out['returned'], 'slet_ordre() reports no refusal');
        $this->assertNull(self::one('SELECT id FROM ordrer WHERE id = $1', [$order['id']]), 'the order is deleted');
        $this->assertSame([], self::rows('SELECT id FROM ordrelinjer WHERE ordre_id = $1', [$order['id']]), 'its lines are deleted');
        $this->assertSame([], self::rows('SELECT id FROM shop_ordrer WHERE saldi_id = $1', [$order['id']]), 'its shop link is deleted');
        $this->assertEqualsWithDelta(78.0, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning'], 0.0001, 'the stock is unchanged');
    }

    /** An invoiced order is refused as before. */
    public function test_an_invoiced_order_is_refused(): void
    {
        $item = self::$fx->item();
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 1]], ['status' => 3]);

        $out = $this->runChildJson('run_slet_ordre.php', [(string)$order['id'], CharacterizationEnv::testDb()]);

        $this->assertSame("Ordre {$order['ordrenr']} er faktureret og kan ikke slettes", $out['returned']);
        $this->assertNotNull(self::one('SELECT id FROM ordrer WHERE id = $1', [$order['id']]), 'the order is kept');
    }

    /** @return array<string, array{0: string}> Order id texts that are not a whole positive number; %d is a real order's id. */
    public static function malformedIds(): array
    {
        return [
            'id with a trailing letter' => ['%dx'],
            'id with a leading space' => [' %d'],
            'id with a decimal part' => ['%d.5'],
            'zero' => ['0'],
            'negative' => ['-%d'],
            'text' => ['abc'],
            'out of the integer range' => ['99999999999'],
        ];
    }

    /** An order id that is not a whole positive number deletes nothing, also when it starts with a real order's id. */
    #[DataProvider('malformedIds')]
    public function test_a_malformed_order_id_deletes_nothing(string $pattern): void
    {
        $item = self::$fx->item();
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 1]]);

        $out = $this->runChildJson('run_slet_ordre.php', [sprintf($pattern, $order['id']), CharacterizationEnv::testDb()]);

        $this->assertSame('', (string)$out['returned'], 'slet_ordre() does nothing');
        $this->assertNotNull(self::one('SELECT id FROM ordrer WHERE id = $1', [$order['id']]), 'the order is kept');
        $this->assertCount(1, self::rows('SELECT id FROM ordrelinjer WHERE ordre_id = $1', [$order['id']]), 'its line is kept');
    }

    /** @return array<string, mixed> The rows slet_ordre() could change for the order and its item. */
    private function snapshot(int $orderId, int $itemId): array
    {
        return [
            'order' => self::rows('SELECT id, status, ordrenr FROM ordrer WHERE id = $1', [$orderId]),
            'lines' => self::rows('SELECT id, antal FROM ordrelinjer WHERE ordre_id = $1 ORDER BY id', [$orderId]),
            'shop link' => self::rows('SELECT id, shop_id FROM shop_ordrer WHERE saldi_id = $1 ORDER BY id', [$orderId]),
            'deliveries' => self::rows('SELECT id, antal, vare_id, variant_id, lager FROM batch_salg WHERE ordre_id = $1 ORDER BY id', [$orderId]),
            'item stock' => self::rows('SELECT beholdning FROM varer WHERE id = $1', [$itemId]),
            'warehouse stock' => self::rows('SELECT lager, variant_id, beholdning FROM lagerstatus WHERE vare_id = $1 ORDER BY id', [$itemId]),
        ];
    }
}
