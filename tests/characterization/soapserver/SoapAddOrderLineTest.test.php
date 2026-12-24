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
// Runs against the class's own test database through support/run_soap_addorderline.php and
// skips cleanly when the database stack is not reachable.
//
// History:
// 20261224 CL/MMR SST-1240 Created.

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
}
