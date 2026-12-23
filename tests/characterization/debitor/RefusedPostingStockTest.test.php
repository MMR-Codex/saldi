<?php
// tests/characterization/debitor/RefusedPostingStockTest.test.php
//
// SST-1046: bulk invoicing (debitor/massefakt.php) and Genfakturer with «Gennemfør komplet fakturering»
// (debitor/genfakturer.php) deliver an order with levering() and then post it with bogfor(). levering() ran outside
// any transaction, so when bogfor() refused the order the delivery stayed: the item's stock was taken and batch_salg
// rows were written for an invoice that was never posted. Bulk invoicing also sent the refused order to the print.
//
// The order here is refused because it is in a currency with no exchange rate on the invoice date («Der er ikke
// nogen valutakurs for …»): bogfor() rolls its own work back and returns the message. The pages now deliver and
// post in one transaction and roll the refused order back, so its delivery leaves the stock as it was. The orders
// before and after it are invoiced as before.
//
// Each page is driven as a user drives it, through support/run_debitor_order_page.php.
// BulkInvoiceRefusedPostingTest checks the page's transaction calls with doubles, including a posting that stops the page.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261223 CL/MMR SST-1046 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class RefusedPostingStockTest extends CharacterizationTestCase
{
    /** A currency code no tenant has a rate for (ISO 4217's code for testing). */
    private const NO_RATE_CURRENCY = 'XTS';

    /**
     * A page, through support/run_debitor_order_page.php: a GET, or a POST of its form.
     *
     * @param array<string, string> $post
     */
    private function page(string $page, string $query, array $post = []): string
    {
        $res = $this->runChildJson(
            'run_debitor_order_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), $page]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "$page?$query crashed");
        return $res['html'];
    }

    private static function lastOrderId(): int
    {
        return (int)self::one('SELECT coalesce(max(id), 0) AS id FROM ordrer')['id'];
    }

    /**
     * The id bulk invoicing starts after. A closed order is made first, so the run only meets this test's orders.
     */
    private static function startAfter(): int
    {
        self::$fx->order(self::$fx->debtor(), [], ['status' => 9]);
        return self::lastOrderId();
    }

    private static function stock(int $itemId): float
    {
        return (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$itemId])['beholdning'];
    }

    /** What the order's delivery and posting left: its status, its batch_salg rows and its vouchers. */
    private static function invoiced(int $orderId): array
    {
        $order = self::one('SELECT status, fakturanr FROM ordrer WHERE id = $1', [$orderId]);
        return [
            'status' => (int)$order['status'],
            'delivered' => (float)self::one('SELECT coalesce(sum(antal), 0) AS antal FROM batch_salg WHERE ordre_id = $1', [$orderId])['antal'],
            'posted' => (int)self::one('SELECT count(*) AS n FROM transaktioner WHERE ordre_id = $1', [$orderId])['n'] > 0,
        ];
    }

    /** No exchange rate for the test currency, so bogfor() refuses an order in it. */
    private function assertNoRate(): void
    {
        $this->assertNull(
            self::one("SELECT id FROM grupper WHERE art = 'VK' AND box1 = $1", [self::NO_RATE_CURRENCY]),
            'the tenant has no exchange rate for ' . self::NO_RATE_CURRENCY
        );
    }

    public function test_bulk_invoicing_rolls_back_the_delivery_of_an_order_bogfor_refuses(): void
    {
        $this->assertNoRate();
        $item = self::$fx->item(['beholdning' => 10]);
        $after = self::startAfter();
        $before = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 2]]);
        $refused = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 4]], ['valuta' => self::NO_RATE_CURRENCY]);
        $afterIt = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 1]]);

        $html = $this->page('debitor/massefakt.php', "valg=ordrer&ordre_id=$after");

        $this->assertSame(
            ['status' => 2, 'delivered' => 0.0, 'posted' => false],
            self::invoiced($refused['id']),
            'the refused order is neither delivered nor posted (it was delivered: batch_salg 4, and left at status 2)'
        );
        $this->assertEqualsWithDelta(7.0, self::stock($item['id']), 0.001, 'only the two invoiced orders took stock: 10 - 2 - 1 (it was 3: the refused order took 4)');
        foreach ([$before, $afterIt] as $order) {
            $state = self::invoiced($order['id']);
            $this->assertGreaterThanOrEqual(3, $state['status'], "order {$order['ordrenr']} before or after the refused one is invoiced");
            $this->assertTrue($state['posted'], "order {$order['ordrenr']} is posted");
        }

        $this->assertSame(1, preg_match('~URL=\.\./debitor/formularprint\.php\?([^"]*)"~', $html, $m), 'the invoiced orders are printed');
        parse_str(html_entity_decode($m[1]), $print);
        $this->assertSame("{$before['id']},{$afterIt['id']}", $print['skriv'], 'the refused order is not printed (formularprint.php stopped the whole print at it: «Fakturanr mangler»)');
        $this->assertSame(1, preg_match("~alert\((\".*?\")\); \}\);~", $html, $alert), 'the user is told about the refused order');
        $text = (string)json_decode($alert[1]);
        $this->assertStringContainsString("Ordre {$refused['ordrenr']}: Der er ikke nogen valutakurs for " . self::NO_RATE_CURRENCY, $text);
    }

    /**
     * An invoiced subscription order: $antal x $item, next invoice in a month, in $valuta. procenttillag 0, as the
     * order page saves it: genfakt() copies the column as text, and NULL becomes '', which the numeric column refuses.
     */
    private function invoicedSubscription(array $item, float $antal, string $valuta = 'DKK'): int
    {
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => $antal]], ['valuta' => $valuta]);
        self::rows("UPDATE ordrer SET status = 4, fakturadate = CURRENT_DATE, nextfakt = CURRENT_DATE + interval '1 month',
            udskriv_til = 'PDF', mail_fakt = '', procenttillag = 0 WHERE id = $1", [$order['id']]);
        return $order['id'];
    }

    public function test_genfakturer_komplet_rolls_back_the_delivery_of_a_copy_bogfor_refuses(): void
    {
        $this->assertNoRate();
        $item = self::$fx->item(['beholdning' => 10]);
        $valid = $this->invoicedSubscription($item, 2);
        $refused = $this->invoicedSubscription($item, 4, self::NO_RATE_CURRENCY);
        $last = self::lastOrderId();

        $query = "id=-1&ordre_antal=2&genfakt=$valid,$refused";
        $form = $this->page('debitor/genfakturer.php', $query);
        $this->assertSame(1, preg_match('/name=Ok value=([^ >]+)/', $form, $ok), 'the page draws its Ok button');
        $html = $this->page('debitor/genfakturer.php', $query, [
            'Ok' => $ok[1], 'org_nr' => '0', 'komplet' => '1', 'fakt_dato' => '0', 'opdat_pris' => '0',
            'opdat_text' => '0', 'slet_gfdato' => '0',
        ]);

        $copies = array_map(fn ($r) => (int)$r['id'], self::rows('SELECT id FROM ordrer WHERE id > $1 ORDER BY id', [$last]));
        $this->assertCount(2, $copies, 'Genfakturer copied both subscriptions');
        [$validCopy, $refusedCopy] = $copies;
        $this->assertSame(self::NO_RATE_CURRENCY, self::one('SELECT valuta FROM ordrer WHERE id = $1', [$refusedCopy])['valuta']);

        $valid = self::invoiced($validCopy);
        $this->assertSame(4, $valid['status'], 'the copy before the refused one is invoiced');
        $this->assertSame(2.0, $valid['delivered']);
        $this->assertTrue($valid['posted']);
        $refusedState = self::invoiced($refusedCopy);
        $this->assertSame(0.0, $refusedState['delivered'], 'the refused copy is not delivered (it was: batch_salg 4)');
        $this->assertFalse($refusedState['posted']);
        $this->assertLessThan(3, $refusedState['status']);
        $this->assertEqualsWithDelta(8.0, self::stock($item['id']), 0.001, 'only the invoiced copy took stock: 10 - 2 (it was 4: the refused copy took 4)');
        $this->assertStringContainsString('Der er ikke nogen valutakurs for ' . self::NO_RATE_CURRENCY, $html, 'the receipt says why the run stopped');
    }
}
