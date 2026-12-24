<?php
// tests/characterization/soapserver/SoapAddOrderLineTest.test.php
//
// SST-1240: the SOAP order line (soapserver/addorderline.php) takes
// "<session id>\t<ordre_id>\t<varenr>\t<beskrivelse>\t<antal>\t<salgspris>\t<momssats>\t<posnr>"
// from the client and calls opret_ordrelinje(), which writes the description into the
// order line as it gets it (debitor/ordre.php escapes it first). The SOAP function passed it
// as it came, so a description with an apostrophe broke the insert. With the SOAP service's
// $webservice set, db_modify() answers a failed write with a text instead of stopping, and
// opret_ordrelinje() answered the line sum anyway, so the client got "0" (success) for a line
// that was never saved. The same happened for a quantity over the limit.
//
// Pins, through the real addorderline() with a session row for the class's own test database:
// a description with an apostrophe, or with other SQL characters, is stored exactly as sent;
// an item number with an apostrophe still finds its item (it is escaped once, in
// opret_ordrelinje()); a refused insert and a quantity over the limit answer "1\t<text>" and
// leave no line; a normal line answers "0\t<line sum>" as before.
//
// Codex (round 5): an order id or position that is not a whole number, and a quantity or price that is
// not a number, is answered "1\t<text>" and writes nothing (it was cut to its leading digits or to 0);
// a quantity or price with a decimal point or comma keeps its fraction, and 0 and negative quantities work.
// Codex (round 6): an empty or blank order id is answered "1\tmissing ordre ID"; the other fields keep their places.
//
// Runs against the class's own test database through support/run_soap_addorderline.php and
// skips cleanly when the database stack is not reachable.
//
// History:
// 20261224 CL/MMR SST-1240 Created.
// 20261224 CL/MMR SST-1240 Codex: malformed numbers are refused; fractions, zero and negative values are kept.
// 20261224 CL/MMR SST-1240 Codex: an empty or blank order id does not move the other fields.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class SoapAddOrderLineTest extends CharacterizationTestCase
{
    /**
     * Call addorderline() in a child process with the class's session.
     *
     * @return array{returned: ?string, output: string, warnings: list<string>}
     */
    private function addOrderLine(int $ordreId, string $varenr, string $beskrivelse, string $antal, string $salgspris, string $posnr = '1'): array
    {
        return $this->runChildJson('run_soap_addorderline.php', [
            CharacterizationEnv::sessionId(),
            json_encode([(string)$ordreId, $varenr, $beskrivelse, $antal, $salgspris, '25', $posnr]),
        ]);
    }

    /** @return list<array<string, ?string>> The order's lines. */
    private static function lines(int $ordreId): array
    {
        return self::rows('SELECT vare_id, varenr, beskrivelse, antal, pris FROM ordrelinjer WHERE ordre_id = $1 ORDER BY id', [$ordreId]);
    }

    /** What the child raised and printed, for the failure message of an unexpected answer. */
    private static function why(array $result): string
    {
        return "\nraised: " . implode("\n", $result['warnings']) . "\nprinted: " . substr(strip_tags((string)$result['output']), 0, 400);
    }

    public function test_a_description_with_an_apostrophe_is_stored_as_sent(): void
    {
        $item = self::$fx->item(['salgspris' => 45.00, 'stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), []);

        $result = $this->addOrderLine($order['id'], $item['varenr'], "Bluse 'rød'", '2', '40');

        $this->assertSame('0' . chr(9) . '80', $result['returned'], 'success and the line sum 2 x 40' . self::why($result));
        $lines = self::lines($order['id']);
        $this->assertCount(1, $lines, 'one line' . self::why($result));
        $this->assertSame($item['id'], (int)$lines[0]['vare_id']);
        $this->assertSame("Bluse 'rød'", $lines[0]['beskrivelse'], 'the text as sent');
        $this->assertEqualsWithDelta(2.0, (float)$lines[0]['antal'], 0.0001);
        $this->assertEqualsWithDelta(40.0, (float)$lines[0]['pris'], 0.001);
    }

    public function test_a_description_with_sql_characters_is_stored_as_plain_text(): void
    {
        $item = self::$fx->item(['salgspris' => 45.00, 'stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), []);
        $text = "Tekst' || (select 'anden tekst') || '";

        $result = $this->addOrderLine($order['id'], $item['varenr'], $text, '1', '40');

        $this->assertSame('0' . chr(9) . '40', $result['returned'], self::why($result));
        $lines = self::lines($order['id']);
        $this->assertCount(1, $lines);
        $this->assertSame($text, $lines[0]['beskrivelse'], 'the text is stored as it was sent, not evaluated');
    }

    public function test_an_item_number_with_an_apostrophe_finds_the_item(): void
    {
        $item = self::$fx->item(['varenr' => "SOAP'" . bin2hex(random_bytes(3)), 'salgspris' => 45.00, 'stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), []);

        $result = $this->addOrderLine($order['id'], $item['varenr'], 'Vare med apostrof i nummeret', '1', '40');

        $this->assertSame('0' . chr(9) . '40', $result['returned'], self::why($result));
        $lines = self::lines($order['id']);
        $this->assertCount(1, $lines);
        $this->assertSame($item['id'], (int)$lines[0]['vare_id'], 'the item number is escaped once and finds the item');
        $this->assertSame($item['varenr'], $lines[0]['varenr']);
    }

    public function test_an_empty_price_and_quantity_take_the_item_price_and_1(): void
    {
        $item = self::$fx->item(['salgspris' => 45.00, 'stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), []);

        $result = $this->addOrderLine($order['id'], $item['varenr'], 'Tom pris og antal', '', '', '');

        $this->assertSame('0' . chr(9) . '45', $result['returned'], self::why($result));
        $lines = self::lines($order['id']);
        $this->assertCount(1, $lines);
        $this->assertEqualsWithDelta(1.0, (float)$lines[0]['antal'], 0.0001);
        $this->assertEqualsWithDelta(45.0, (float)$lines[0]['pris'], 0.001, 'the item\'s own price');
    }

    /** A refused INSERT (here a CHECK constraint added for the test) answers 1 and the error text, not 0 and the sum. */
    public function test_a_refused_insert_answers_an_error(): void
    {
        $item = self::$fx->item(['salgspris' => 45.00, 'stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), []);
        self::rows("ALTER TABLE ordrelinjer ADD CONSTRAINT sst1240_refuse_line CHECK (beskrivelse IS DISTINCT FROM 'Afvist linje') NOT VALID");
        try {
            $result = $this->addOrderLine($order['id'], $item['varenr'], 'Afvist linje', '2', '40');
        } finally {
            self::rows('ALTER TABLE ordrelinjer DROP CONSTRAINT sst1240_refuse_line');
        }

        $this->assertIsString($result['returned'], self::why($result));
        $this->assertStringStartsWith('1' . chr(9), $result['returned'], 'the client gets an error' . self::why($result));
        $this->assertNotSame('', trim(substr($result['returned'], 2)), 'with a text');
        $this->assertSame([], self::lines($order['id']), 'no line');
    }

    public function test_a_quantity_over_the_limit_answers_an_error(): void
    {
        $item = self::$fx->item(['salgspris' => 45.00, 'stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), []);

        $result = $this->addOrderLine($order['id'], $item['varenr'], 'For mange', '100000000000', '1');

        $this->assertIsString($result['returned'], self::why($result));
        $this->assertStringStartsWith('1' . chr(9) . 'Antal (', $result['returned'], self::why($result));
        $this->assertStringNotContainsString('<BODY', (string)$result['output'], 'no browser alert in the SOAP answer');
        $this->assertSame([], self::lines($order['id']), 'no line');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     *   order id suffix, quantity, price, position, expected start of the error text
     */
    public static function malformedFields(): array
    {
        return [
            'order id with a letter' => ['A', '1', '40', '2', 'Ugyldigt ordre-id'],
            'position with a letter' => ['', '1', '40', '2A', 'Ugyldig position'],
            'position with a fraction' => ['', '1', '40', '2.5', 'Ugyldig position'],
            'quantity is text' => ['', 'oops', '40', '1', 'Ugyldigt antal'],
            'quantity with a letter' => ['', '2x', '40', '1', 'Ugyldigt antal'],
            'price is text' => ['', '2', 'oops', '1', 'Ugyldig pris'],
            'price too large to be a number' => ['', '2', '1e999', '1', 'Ugyldig pris'],
        ];
    }

    /** A malformed order id, position, quantity or price is refused before anything is written. */
    #[DataProvider('malformedFields')]
    public function test_a_malformed_number_is_refused_and_nothing_is_written(string $orderSuffix, string $antal, string $salgspris, string $posnr, string $error): void
    {
        $item = self::$fx->item(['salgspris' => 45.00, 'stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), []);
        $before = (int)self::one('SELECT count(*) AS n FROM ordrelinjer')['n'];

        $result = $this->runChildJson('run_soap_addorderline.php', [
            CharacterizationEnv::sessionId(),
            json_encode([$order['id'] . $orderSuffix, $item['varenr'], 'Forkert tal', $antal, $salgspris, '25', $posnr]),
        ]);

        $this->assertIsString($result['returned'], self::why($result));
        $this->assertStringStartsWith('1' . chr(9) . $error, $result['returned'], self::why($result));
        $this->assertSame([], self::lines($order['id']), 'no line on the order');
        $this->assertSame($before, (int)self::one('SELECT count(*) AS n FROM ordrelinjer')['n'], 'no line on any order');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: float, 4: float}>
     *   quantity, price, expected answer, expected line quantity, expected line price
     */
    public static function numbers(): array
    {
        return [
            'decimal comma' => ['1,5', '12,50', '18.75', 1.5, 12.5],
            'decimal point' => ['1.5', '12.50', '18.75', 1.5, 12.5],
            'zero price' => ['2', '0', '0', 2.0, 0.0],
            'negative quantity' => ['-1', '40', '-40', -1.0, 40.0],
        ];
    }

    /** A decimal point or comma keeps the fraction; zero and negative values work. */
    #[DataProvider('numbers')]
    public function test_a_quantity_and_price_keep_their_value(string $antal, string $salgspris, string $answer, float $lineAntal, float $linePris): void
    {
        $item = self::$fx->item(['salgspris' => 45.00, 'stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), []);

        $result = $this->addOrderLine($order['id'], $item['varenr'], 'Tal', $antal, $salgspris);

        $this->assertIsString($result['returned'], self::why($result));
        $this->assertStringStartsWith('0' . chr(9), $result['returned'], self::why($result));
        $this->assertEqualsWithDelta((float)$answer, (float)substr($result['returned'], 2), 0.0001, 'the line sum');
        $lines = self::lines($order['id']);
        $this->assertCount(1, $lines, self::why($result));
        $this->assertEqualsWithDelta($lineAntal, (float)$lines[0]['antal'], 0.0001);
        $this->assertEqualsWithDelta($linePris, (float)$lines[0]['pris'], 0.0001);
    }

    /** @return array<string, array{0: string}> The order id field as the client sends it. */
    public static function emptyOrderIds(): array
    {
        return [
            'empty' => [''],
            'one space' => [' '],
        ];
    }

    /**
     * An empty order id is refused, and the fields after it are not read one place to the left: here the item
     * number field holds an existing order's id and the description an existing item's number.
     */
    #[DataProvider('emptyOrderIds')]
    public function test_an_empty_order_id_is_refused_and_the_fields_keep_their_places(string $orderId): void
    {
        $item = self::$fx->item(['salgspris' => 45.00, 'stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), []);
        $before = (int)self::one('SELECT count(*) AS n FROM ordrelinjer')['n'];

        $result = $this->runChildJson('run_soap_addorderline.php', [
            CharacterizationEnv::sessionId(),
            json_encode([$orderId, (string)$order['id'], $item['varenr'], '1', '2', '25', '1']),
        ]);

        $this->assertSame('1' . chr(9) . 'missing ordre ID', $result['returned'], self::why($result));
        $this->assertSame([], self::lines($order['id']), 'no line on the order whose id was in the next field');
        $this->assertSame($before, (int)self::one('SELECT count(*) AS n FROM ordrelinjer')['n'], 'no line on any order');
    }

    public function test_position_0_takes_the_next_free_position(): void
    {
        $item = self::$fx->item(['salgspris' => 45.00, 'stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), []);

        $first = $this->addOrderLine($order['id'], $item['varenr'], 'Første', '1', '40', '0');
        $second = $this->addOrderLine($order['id'], $item['varenr'], 'Anden', '1', '40', '0');

        $this->assertSame('0' . chr(9) . '40', $first['returned'], self::why($first));
        $this->assertSame('0' . chr(9) . '40', $second['returned'], self::why($second));
        $positions = array_map(static fn(array $r): int => (int)$r['posnr'],
            self::rows('SELECT posnr FROM ordrelinjer WHERE ordre_id = $1 ORDER BY id', [$order['id']]));
        $this->assertSame([1, 2], $positions, 'the shop client sends 0 for its first line');
    }
}
