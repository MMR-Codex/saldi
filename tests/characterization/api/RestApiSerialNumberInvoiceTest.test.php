<?php
// tests/characterization/api/RestApiSerialNumberInvoiceTest.test.php
//
// SST-1239: api/rest_api.php action fakturer_ordre on a shop order whose line is an item with serial numbers
// (varer.serienr = 'on'). A shop cannot choose serial numbers, so levering() stops the delivery. It printed an
// alert and a redirect to ordre.php and ended the request: the shop got HTML instead of the JSON answer, and the
// order was left uninvoiced with fakturadate and levdate set (they were committed before the delivery began).
// Now the shop gets levering()'s text as the JSON answer and the order keeps no dates.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1239 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class RestApiSerialNumberInvoiceTest extends CharacterizationTestCase
{
    private static string $key;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$key = bin2hex(random_bytes(16));
        self::rows("DELETE FROM grupper WHERE art = 'API'");
        self::rows(
            "INSERT INTO grupper (beskrivelse, art, kodenr, box1, box2) VALUES ($1, 'API', '1', $2, '*')",
            [Fixtures::TAG, self::$key]
        );
    }

    public function testAnOrderWithASerialNumberItemIsRefusedWithAJsonAnswer(): void
    {
        [$orderId, $itemId] = $this->shopOrder(true);

        $res = $this->rest(['action' => 'fakturer_ordre', 'saldi_ordre_id' => (string)$orderId, 'udskriv_til' => '']);

        $answer = json_decode(trim($res['stdout']), true);
        self::assertSame(
            'Der er sat 1 til levering men valgt 0 serienumre (pos nr: 1)',
            $answer,
            "the shop did not get levering()'s reason as JSON:\n" . $res['stdout']
        );
        $order = self::one('SELECT status, fakturanr, fakturadate, levdate FROM ordrer WHERE id = $1', [$orderId]);
        self::assertSame(0, (int)$order['status'], 'the refused order changed status');
        self::assertSame('', (string)$order['fakturanr'], 'the refused order got an invoice number');
        self::assertNull($order['fakturadate'], 'the refused order kept the fakturadate the call wrote');
        self::assertNull($order['levdate'], 'the refused order kept the levdate the call wrote');
        self::assertSame([], self::rows('SELECT id FROM batch_salg WHERE ordre_id = $1', [$orderId]), 'a delivery row is left');
        self::assertEquals(100, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$itemId])['beholdning']);
        self::assertEquals(1, (float)self::one('SELECT leveres FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $itemId])['leveres']);
    }

    /** The same order without serial numbers is still invoiced, and the next call in the same tenant is not affected. */
    public function testAPlainItemIsStillInvoiced(): void
    {
        [$orderId, $itemId] = $this->shopOrder(false);

        $res = $this->rest(['action' => 'fakturer_ordre', 'saldi_ordre_id' => (string)$orderId, 'udskriv_til' => '']);

        self::assertSame((string)$orderId, (string)json_decode(trim($res['stdout']), true), $res['stdout']);
        $order = self::one('SELECT status, fakturanr, fakturadate FROM ordrer WHERE id = $1', [$orderId]);
        self::assertGreaterThanOrEqual(3, (int)$order['status']);
        self::assertNotSame('', (string)$order['fakturanr']);
        self::assertSame(date('Y-m-d'), $order['fakturadate']);
        self::assertCount(1, self::rows('SELECT id FROM batch_salg WHERE ordre_id = $1', [$orderId]));
        self::assertEquals(99, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$itemId])['beholdning']);
    }

    /**
     * A shop order of 100 + 25 VAT made the way a shop makes it: the header, then the line through insert_shop_orderline.
     *
     * @return array{0: int, 1: int} Order id and item id.
     */
    private function shopOrder(bool $serial): array
    {
        $item = self::$fx->item(['salgspris' => 100]);
        if ($serial) {
            self::rows("UPDATE varer SET serienr = 'on' WHERE id = $1", [$item['id']]);
        }
        $order = self::$fx->order(self::$fx->debtor(), [], ['status' => 0]);
        // No dates yet: fakturer_ordre() sets fakturadate and levdate from the order date. No mail address, so nothing is mailed.
        self::rows("UPDATE ordrer SET sum = 100, moms = 25, email = '', udskriv_til = '', levdate = NULL, fakturadate = NULL WHERE id = $1", [$order['id']]);
        $line = $this->rest([
            'action' => 'insert_shop_orderline', 'saldi_ordre_id' => (string)$order['id'], 'lager' => '1', 'rabat' => '0',
            'momsfri' => '', 'varenr' => $item['varenr'], 'beskrivelse' => Fixtures::TAG . ' vare', 'antal' => '1', 'pris' => '100',
        ]);
        $row = self::one('SELECT serienr FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$order['id'], $item['id']]);
        self::assertNotNull($row, "insert_shop_orderline made no line:\n" . $line['stdout']);
        self::assertSame($serial ? 'on' : '', trim((string)$row['serienr']));
        return [$order['id'], $item['id']];
    }

    /** @return array{exit:int, stdout:string, stderr:string} */
    private function rest(array $fields): array
    {
        return self::runChild('run_rest_api.php', [json_encode([
            'db' => CharacterizationEnv::testDb(),
            'saldiuser' => 'chartest',
            'key' => self::$key,
        ] + $fields)]);
    }
}
