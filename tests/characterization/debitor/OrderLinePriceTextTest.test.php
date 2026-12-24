<?php
// tests/characterization/debitor/OrderLinePriceTextTest.test.php
//
// SST-1243: on a sales order (debitor/ordre.php) a line price that is no number, e.g. «100,00 kr.», was read by
// usdecimal() as 0 and saved as 0,00 without a word, on a new line and on a line being changed, on orders excl. and
// incl. VAT. Now the line keeps its price, a new line gets the item's price (as with an empty field), and an alert
// shows what was typed. Fakturér with such a price only saves, as when Antal is regulated.
// OrderLinePriceTextLatin9Test runs the alert on a LATIN9 installation, in its own tenant and session.
// Valid prices (100, 100,00, 1.000,50) and a typed 0 are saved as before.
//
// Each case is driven as a user drives it, through support/run_debitor_order_page.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1243 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class OrderLinePriceTextTest extends CharacterizationTestCase
{
    /** The item's price excl. VAT; its group's VAT rate is the order's 25 %. */
    private const ITEM_PRICE = 40.0;

    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** @var list<int> adresser.id of the customers a test made */
    private array $debtors = [];
    /** @var list<int> settings.id of the settings a test made */
    private array $settings = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;

    protected function setUp(): void
    {
        $max = self::one('SELECT COALESCE(max(id), 0) AS id FROM ordrer');
        $this->lastOrderId = (int)$max['id'];
    }

    protected function tearDown(): void
    {
        self::rows('DELETE FROM ordrelinjer WHERE ordre_id > $1', [$this->lastOrderId]);
        self::rows('DELETE FROM ordrer WHERE id > $1', [$this->lastOrderId]);
        if ($this->items) {
            $ids = '{' . implode(',', $this->items) . '}';
            self::rows('DELETE FROM batch_salg WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM reservation WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM varer WHERE id = ANY($1::int[])', [$ids]);
        }
        if ($this->debtors) {
            self::rows('DELETE FROM adresser WHERE id = ANY($1::int[])', ['{' . implode(',', $this->debtors) . '}']);
        }
        if ($this->settings) {
            self::rows('DELETE FROM settings WHERE id = ANY($1::int[])', ['{' . implode(',', $this->settings) . '}']);
        }
        $this->items = $this->debtors = $this->settings = [];
    }

    /** @return array<string, array{bool}> orders excl. VAT (the default) and incl. VAT (vatPrivateCustomers) */
    public static function vatModes(): array
    {
        return ['excl. VAT' => [false], 'incl. VAT' => [true]];
    }

    /** Orders for private customers are shown and typed incl. VAT from now on in this test. */
    private function pricesInclVat(bool $inclVat): void
    {
        if (!$inclVat) {
            return;
        }
        self::rows("DELETE FROM settings WHERE var_name = 'vatPrivateCustomers' AND var_grp = 'ordre'");
        $row = self::one("INSERT INTO settings (var_name, var_grp, var_value, var_description, user_id) VALUES ('vatPrivateCustomers', 'ordre', 'on', '', 0) RETURNING id");
        $this->settings[] = (int)$row['id'];
    }

    /** @return array{id:int, varenr:string} an item at ITEM_PRICE excl. VAT, in a group with 25 % VAT */
    private function item(): array
    {
        $item = self::$fx->item(['salgspris' => self::ITEM_PRICE, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        return ['id' => (int)$item['id'], 'varenr' => (string)$item['varenr']];
    }

    /** @return int ordrer.id of a new open order without lines, for a private customer */
    private function emptyOrder(): int
    {
        $debtor = self::$fx->debtor();
        $this->debtors[] = (int)$debtor['id'];
        return (int)self::$fx->order($debtor, [], ['status' => 0])['id'];
    }

    /**
     * debitor/ordre.php: a GET of ordre.php?id=, or a POST of the order form to it.
     *
     * @param array<string, string> $post the form as the page drew it
     * @return string what the page printed
     */
    private function page(int $orderId, array $post = []): string
    {
        $res = $this->runChildJson('run_debitor_order_page.php',
            ["id=$orderId", CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), 'debitor/ordre.php']);
        $html = (string)$res['html'];
        $this->assertStringNotContainsString('Fatal error', $html, "ordre.php?id=$orderId crashed");
        $this->assertSame([], array_values(array_filter($res['warnings'] ?? [], static fn(string $w): bool => stripos($w, 'pg_query') !== false)),
            'the request runs no broken SQL');
        return $html;
    }

    /** @return list<float> the prices (excl. VAT) of the order's item lines */
    private static function prices(int $orderId): array
    {
        return array_map(static fn(array $r): float => round((float)$r['pris'], 3),
            self::rows('SELECT pris FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0 ORDER BY id', [$orderId]));
    }

    /** @return list<string> the texts of the alerts the page shows on load */
    private static function alerts(string $html): array
    {
        preg_match_all('/alert\(("(?:[^"\\\\]|\\\\.)*")\)/', $html, $m);
        return array_map(static fn(string $js) => (string)json_decode($js), $m[1]);
    }

    /** The price a user types for $net excl. VAT: as it is on an order excl. VAT, plus 25 % on one incl. VAT. */
    private static function typed(float $net, bool $inclVat): string
    {
        return number_format($inclVat ? $net * 1.25 : $net, 2, ',', '.');
    }

    /**
     * An order with one line of the item, at $net excl. VAT, as Gem saved it.
     *
     * @return array{0:int, 1:array<string,string>} the order id and its form as the page then drew it
     */
    private function orderWithLine(float $net, bool $inclVat): array
    {
        $item = $this->item();
        $orderId = $this->emptyOrder();
        $form = PageForm::fields($this->page($orderId), 'ordre');
        $form['vare0'] = $item['varenr'];
        $form['dkan0'] = '1';
        $form['pris0'] = self::typed($net, $inclVat);
        $form['save'] = 'Gem';
        $form = PageForm::fields($this->page($orderId, $form), 'ordre');
        $this->assertSame([$net], self::prices($orderId), 'the order has its line at the typed price');
        $this->assertArrayHasKey('pris1', $form, 'the line shows its Pris field');
        return [$orderId, $form];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('vatModes')]
    public function test_a_new_line_with_price_text_gets_the_items_price_and_an_alert(bool $inclVat): void
    {
        $this->pricesInclVat($inclVat);
        $item = $this->item();
        $orderId = $this->emptyOrder();
        $form = PageForm::fields($this->page($orderId), 'ordre');

        $form['vare0'] = $item['varenr'];
        $form['dkan0'] = '1';
        $form['pris0'] = '100,00 kr.';
        $form['save'] = 'Gem';
        $html = $this->page($orderId, $form);

        $this->assertSame([self::ITEM_PRICE], self::prices($orderId), 'the new line gets the item\'s price, not 0,00');
        $this->assertSame(['Prisen på den nye linje er ikke et tal og er ikke gemt. Linjen får varens pris, som når feltet er tomt. Skriv kun tallet, fx 100,00. Du skrev: 100,00 kr.'],
            self::alerts($html), 'the user is told what was typed and what the line got');
    }

    public function test_a_new_text_line_without_an_item_number_is_added_as_before(): void
    {
        $this->item();
        $this->item(); // two items, so the page does not take the only item for a line without a number
        $orderId = $this->emptyOrder();
        $form = PageForm::fields($this->page($orderId), 'ordre');

        $form['beskrivelse0'] = 'SST1243 tekstlinje';
        $form['pris0'] = '100,00 kr.';
        $form['save'] = 'Gem';
        $html = $this->page($orderId, $form);

        $lines = self::rows('SELECT vare_id, beskrivelse, pris FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0', [$orderId]);
        $this->assertCount(1, $lines, 'the text line is added');
        $this->assertSame('SST1243 tekstlinje', $lines[0]['beskrivelse']);
        $this->assertSame(0, (int)$lines[0]['vare_id'], 'as a text line, without an item');
        $this->assertSame(0.0, (float)$lines[0]['pris'], 'without a price, as with any price typed on a text line');
        $this->assertSame([], self::alerts($html), 'a text line has no price to keep, so there is nothing to tell');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('vatModes')]
    public function test_a_changed_line_with_price_text_keeps_its_price_and_alerts(bool $inclVat): void
    {
        $this->pricesInclVat($inclVat);
        [$orderId, $form] = $this->orderWithLine(50.0, $inclVat);

        foreach (['90,00 kr.', '1 000,00', '4o,00'] as $text) {
            $form['pris1'] = $text;
            $form['save'] = 'Gem';
            $html = $this->page($orderId, $form);
            $this->assertSame([50.0], self::prices($orderId), "«{$text}» leaves the line's price as it was, not 0,00");
            $this->assertSame(["Prisen er ikke et tal og er ikke gemt. Linjen beholder sin pris. Skriv kun tallet, fx 100,00. Du skrev: $text"],
                self::alerts($html), 'the user is told what was typed');
            $form = PageForm::fields($html, 'ordre');
            $this->assertSame(self::typed(50.0, $inclVat), $form['pris1'] ?? '', 'the Pris field shows the kept price again');
        }
    }

    /** @return array<string, array{bool, string, float}> prices that are numbers: what is typed, and its value excl. VAT */
    public static function validPrices(): array
    {
        $cases = [];
        foreach (['excl. VAT' => false, 'incl. VAT' => true] as $mode => $inclVat) {
            $divisor = $inclVat ? 1.25 : 1;
            $cases["100, $mode"] = [$inclVat, '100', round(100 / $divisor, 3)];
            $cases["100,00, $mode"] = [$inclVat, '100,00', round(100 / $divisor, 3)];
            $cases["1.000,50, $mode"] = [$inclVat, '1.000,50', round(1000.50 / $divisor, 3)];
            $cases["0, $mode"] = [$inclVat, '0', 0.0];
            $cases["0,00, $mode"] = [$inclVat, '0,00', 0.0];
        }
        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('validPrices')]
    public function test_a_valid_price_on_a_changed_line_is_saved_as_before(bool $inclVat, string $typed, float $net): void
    {
        $this->pricesInclVat($inclVat);
        [$orderId, $form] = $this->orderWithLine(50.0, $inclVat);

        $form['pris1'] = $typed;
        $form['save'] = 'Gem';
        $html = $this->page($orderId, $form);

        $this->assertSame([$net], self::prices($orderId), "«{$typed}» is saved as its value");
        $this->assertSame([], self::alerts($html), 'a valid price gives no alert');
    }

    /** @return array<string, array{string, float}> on an order excl. VAT: what is typed on the new line and its value */
    public static function validNewLinePrices(): array
    {
        return [
            '100'      => ['100', 100.0],
            '100,00'   => ['100,00', 100.0],
            '1.000,50' => ['1.000,50', 1000.5],
            '0'        => ['0', 0.0],
            '0,00'     => ['0,00', 0.0],
            'empty'    => ['', self::ITEM_PRICE],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('validNewLinePrices')]
    public function test_a_valid_price_on_a_new_line_is_saved_as_before(string $typed, float $net): void
    {
        $item = $this->item();
        $orderId = $this->emptyOrder();
        $form = PageForm::fields($this->page($orderId), 'ordre');

        $form['vare0'] = $item['varenr'];
        $form['dkan0'] = '1';
        $form['pris0'] = $typed;
        $form['save'] = 'Gem';
        $html = $this->page($orderId, $form);

        $this->assertSame([$net], self::prices($orderId), "«{$typed}» is saved as before");
        $this->assertSame([], self::alerts($html), 'a valid price gives no alert');
    }

    public function test_a_valid_price_incl_vat_on_a_new_line_is_saved_as_before(): void
    {
        $this->pricesInclVat(true);
        $item = $this->item();
        $orderId = $this->emptyOrder();
        $form = PageForm::fields($this->page($orderId), 'ordre');

        $form['vare0'] = $item['varenr'];
        $form['dkan0'] = '1';
        $form['pris0'] = '1.000,50';
        $form['save'] = 'Gem';
        $html = $this->page($orderId, $form);

        $this->assertSame([800.4], self::prices($orderId), '1.000,50 incl. VAT is saved as 800,40 excl. VAT');
        $this->assertSame([], self::alerts($html), 'a valid price gives no alert');
    }

    public function test_price_text_before_a_cost_in_parentheses_keeps_the_price_and_alerts(): void
    {
        [$orderId, $form] = $this->orderWithLine(50.0, false);

        $form['pris1'] = '60 kr.(30)';
        $form['save'] = 'Gem';
        $html = $this->page($orderId, $form);

        $this->assertSame([50.0], self::prices($orderId), 'the line keeps its price');
        $this->assertSame(['Prisen er ikke et tal og er ikke gemt. Linjen beholder sin pris. Skriv kun tallet, fx 100,00. Du skrev: 60 kr.'],
            self::alerts($html), 'the alert shows the price part that was typed');
    }

    /** How many times the page sends the browser on to the invoice step after Fakturér (levering.php or bogfor.php). */
    private static function invoiceStep(string $html): int
    {
        return preg_match_all('/http-equiv="refresh" content="0;URL=(?:levering|bogfor)\.php\?id=/', $html);
    }

    public function test_fakturer_with_price_text_only_saves(): void
    {
        [$orderId, $form] = $this->orderWithLine(50.0, false);
        unset($form['save']);

        $form['pris1'] = '90,00 kr.';
        $form['doInvoice'] = 'Fakturér';
        $html = $this->page($orderId, $form);

        $this->assertSame([50.0], self::prices($orderId), 'the line keeps its price');
        $this->assertSame(0, self::invoiceStep($html), 'Fakturér does not go on to the invoice step (levering.php or bogfor.php)');
        $this->assertCount(1, self::alerts($html), 'the user is told why');

        // The control: the same Fakturér with a price that is a number goes on to the invoice step.
        $form = PageForm::fields($html, 'ordre');
        unset($form['save']);
        $form['pris1'] = '90,00';
        $form['doInvoice'] = 'Fakturér';
        $html = $this->page($orderId, $form);
        $this->assertSame([90.0], self::prices($orderId), 'a valid price is saved');
        $this->assertSame([], self::alerts($html), 'without an alert');
        $this->assertSame(1, self::invoiceStep($html), 'Fakturér goes on to the invoice step');
    }
}
