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
// 20261224 CL/MMR SST-1239 A credit note of a serial item without a credited line is refused; it took another item's unsold serial number (Codex round 2).
// 20261224 CL/MMR SST-1239 The same for a return line on an ordinary order; it took the serial number marked for another return (Codex round 3).
// 20261224 CL/MMR SST-1239 A return of sale 1 is refused when only sale 2's serial number is marked, quoted or plain, with and without batch control (Codex round 5).
// 20261224 CL/MMR SST-1239 A correctly marked serial number with a backslash is still returned and invoiced, with its bytes kept (Codex round 7).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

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

    /** A credit note line without a credited line took an unsold serial number of another item and was posted. */
    public function testACreditNoteWithoutACreditedLineIsRefused(): void
    {
        $item = self::$fx->item(['salgspris' => 100]);
        $other = self::$fx->item(['salgspris' => 100]);
        self::rows("UPDATE varer SET serienr = 'on' WHERE id IN ($1, $2)", [$item['id'], $other['id']]);
        self::rows(
            "INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, 0, 0, 0, 'OTHER-ITEM')",
            [$other['id']]
        );
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => -1]], ['art' => 'DK', 'status' => 0]);
        $orderId = $order['id'];
        self::rows("UPDATE ordrer SET email = '', udskriv_til = '', levdate = NULL, fakturadate = NULL WHERE id = $1", [$orderId]);
        self::rows("UPDATE ordrelinjer SET serienr = 'on', kred_linje_id = NULL WHERE ordre_id = $1", [$orderId]);

        $res = $this->rest(['action' => 'fakturer_ordre', 'saldi_ordre_id' => (string)$orderId, 'udskriv_til' => '']);

        self::assertSame('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)', json_decode(trim($res['stdout']), true), $res['stdout']);
        $row = self::one('SELECT status, fakturanr, fakturadate, levdate FROM ordrer WHERE id = $1', [$orderId]);
        self::assertSame(0, (int)$row['status']);
        self::assertSame('', (string)$row['fakturanr']);
        self::assertNull($row['fakturadate']);
        self::assertNull($row['levdate']);
        self::assertEquals(100, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning']);
        self::assertSame([['vare_id' => (string)$other['id'], 'serienr' => 'OTHER-ITEM']], self::rows('SELECT vare_id, serienr FROM serienr WHERE vare_id IN ($1, $2)', [$item['id'], $other['id']]));
        foreach (['batch_salg', 'batch_kob', 'openpost', 'transaktioner'] as $table) {
            $column = $table === 'openpost' ? 'refnr' : 'ordre_id';
            self::assertSame([], self::rows("SELECT 1 FROM $table WHERE $column = $1", [$orderId]), "$table has rows for the refused credit note");
        }
    }

    /** A return line on an ordinary order without a credited line took the serial number another return had marked. */
    public function testAnOrderReturnWithoutACreditedLineIsRefused(): void
    {
        $item = self::$fx->item(['salgspris' => 100]);
        self::rows("UPDATE varer SET serienr = 'on' WHERE id = $1", [$item['id']]);
        // Marked for return from sold line 3 by another credit note (debitor/serienummer.php marks it -3).
        self::rows(
            "INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, -3, 0, 0, 'OTHER-RETURN')",
            [$item['id']]
        );
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => -1]], ['art' => 'DO', 'status' => 0]);
        $orderId = $order['id'];
        self::rows("UPDATE ordrer SET email = '', udskriv_til = '', levdate = NULL, fakturadate = NULL WHERE id = $1", [$orderId]);
        self::rows("UPDATE ordrelinjer SET serienr = 'on', kred_linje_id = NULL WHERE ordre_id = $1", [$orderId]);

        $res = $this->rest(['action' => 'fakturer_ordre', 'saldi_ordre_id' => (string)$orderId, 'udskriv_til' => '']);

        self::assertSame('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)', json_decode(trim($res['stdout']), true), $res['stdout']);
        $row = self::one('SELECT art, status, fakturanr, fakturadate, levdate FROM ordrer WHERE id = $1', [$orderId]);
        self::assertSame('DO', $row['art'], 'the refused return became a credit note');
        self::assertSame(0, (int)$row['status']);
        self::assertSame('', (string)$row['fakturanr']);
        self::assertNull($row['fakturadate']);
        self::assertNull($row['levdate']);
        self::assertEquals(100, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning']);
        self::assertSame([['salgslinje_id' => '-3', 'serienr' => 'OTHER-RETURN']], self::rows('SELECT salgslinje_id, serienr FROM serienr WHERE vare_id = $1', [$item['id']]));
        foreach (['batch_salg', 'batch_kob', 'openpost', 'transaktioner'] as $table) {
            $column = $table === 'openpost' ? 'refnr' : 'ordre_id';
            self::assertSame([], self::rows("SELECT 1 FROM $table WHERE $column = $1", [$orderId]), "$table has rows for the refused return");
        }
    }

    /** @return array<string, array{string, bool}> serial number marked on the other sale, batch control */
    public static function otherSaleMarks(): array
    {
        return [
            'quoted serial'                    => ["SN'2", false],
            'plain serial'                     => ['SN2', false],
            'quoted serial, batch control'     => ["SN'2", true],
            'plain serial, batch control'      => ['SN2', true],
        ];
    }

    /** A return of sale 1's line took the serial number marked for return from sale 2, once escaping let its copy be written. */
    #[DataProvider('otherSaleMarks')]
    public function testAReturnOfOneSaleDoesNotTakeAnotherSalesMark(string $markedSerial, bool $batchControl): void
    {
        $item = self::$fx->item(['salgspris' => 100]);
        self::rows("UPDATE varer SET serienr = 'on' WHERE id = $1", [$item['id']]);
        $sale1 = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 1]], ['status' => 3]);
        $sale2 = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 1]], ['status' => 3]);
        $line1 = (int)self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1', [$sale1['id']])['id'];
        $line2 = (int)self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1', [$sale2['id']])['id'];
        // Sale 1's serial number is sold and not marked; sale 2's is marked for return (debitor/serienummer.php: -<sold line>).
        self::rows(
            "INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, $2, 0, 0, 'SN1'), ($1, 0, $3, 0, 0, $4)",
            [$item['id'], $line1, -$line2, $markedSerial]
        );
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => -1]], ['art' => 'DO', 'status' => 0]);
        $orderId = $order['id'];
        self::rows("UPDATE ordrer SET email = '', udskriv_til = '', levdate = NULL, fakturadate = NULL WHERE id = $1", [$orderId]);
        self::rows("UPDATE ordrelinjer SET serienr = 'on', kred_linje_id = $1 WHERE ordre_id = $2", [$line1, $orderId]);
        $box9 = self::one("SELECT box9 FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$regnaar])['box9'] ?? null;
        self::rows("UPDATE grupper SET box9 = $3 WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$regnaar, $batchControl ? 'on' : '']);
        try {
            $res = $this->rest(['action' => 'fakturer_ordre', 'saldi_ordre_id' => (string)$orderId, 'udskriv_til' => '']);
        } finally {
            self::rows("UPDATE grupper SET box9 = $3 WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$regnaar, $box9]);
        }

        self::assertSame('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)', json_decode(trim($res['stdout']), true), $res['stdout']);
        $row = self::one('SELECT art, status, fakturanr, fakturadate, levdate FROM ordrer WHERE id = $1', [$orderId]);
        self::assertSame('DO', $row['art']);
        self::assertSame(0, (int)$row['status']);
        self::assertSame('', (string)$row['fakturanr']);
        self::assertNull($row['fakturadate']);
        self::assertNull($row['levdate']);
        self::assertEquals(100, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning']);
        self::assertSame(
            [['salgslinje_id' => (string)-$line2, 'serienr' => $markedSerial], ['salgslinje_id' => (string)$line1, 'serienr' => 'SN1']],
            self::rows('SELECT salgslinje_id, serienr FROM serienr WHERE vare_id = $1 ORDER BY salgslinje_id', [$item['id']])
        );
        foreach (['batch_salg', 'batch_kob', 'openpost', 'transaktioner'] as $table) {
            $column = $table === 'openpost' ? 'refnr' : 'ordre_id';
            self::assertSame([], self::rows("SELECT 1 FROM $table WHERE $column = $1", [$orderId]), "$table has rows for the refused return");
        }
    }

    /** @return array<string, array{string}> */
    public static function returnArts(): array
    {
        return ['credit note' => ['DK'], 'ordinary order' => ['DO']];
    }

    /** A return of a sold serial number with a backslash, marked from its credited line, is invoiced as on origin. */
    #[DataProvider('returnArts')]
    public function testAMarkedSerialNumberWithABackslashIsReturned(string $art): void
    {
        $item = self::$fx->item(['salgspris' => 100]);
        self::rows("UPDATE varer SET serienr = 'on' WHERE id = $1", [$item['id']]);
        $sale = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 1]], ['status' => 3]);
        $saleLine = (int)self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1', [$sale['id']])['id'];
        self::rows(
            "INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, $2, 0, 0, $3)",
            [$item['id'], -$saleLine, 'SOLD\\77']
        );
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => -1]], ['art' => $art, 'status' => 0]);
        $orderId = $order['id'];
        self::rows("UPDATE ordrer SET email = '', udskriv_til = '', levdate = NULL, fakturadate = NULL WHERE id = $1", [$orderId]);
        self::rows("UPDATE ordrelinjer SET serienr = 'on', kred_linje_id = $1 WHERE ordre_id = $2", [$saleLine, $orderId]);

        $res = $this->rest(['action' => 'fakturer_ordre', 'saldi_ordre_id' => (string)$orderId, 'udskriv_til' => '']);

        self::assertSame((string)$orderId, (string)json_decode(trim($res['stdout']), true), $res['stdout']);
        $row = self::one('SELECT status, fakturanr FROM ordrer WHERE id = $1', [$orderId]);
        self::assertGreaterThanOrEqual(3, (int)$row['status']);
        self::assertNotSame('', (string)$row['fakturanr']);
        self::assertEquals(101, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning']);
        self::assertSame(
            [['salgslinje_id' => (string)-$saleLine, 'kobslinje_id' => '0', 'hex' => '534f4c445c3737'], ['salgslinje_id' => '0', 'kobslinje_id' => (string)$saleLine, 'hex' => '534f4c445c3737']],
            self::rows("SELECT salgslinje_id, kobslinje_id, encode(convert_to(serienr, 'UTF8'), 'hex') AS hex FROM serienr WHERE vare_id = $1 ORDER BY salgslinje_id", [$item['id']]),
            'one available copy with the original bytes'
        );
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
