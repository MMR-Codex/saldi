<?php
// tests/characterization/includes/ordrefunc/SerialReturnRestoreTest.test.php
//
// A serial number sold on an invoice line and marked for return (debitor/serienummer.php sets serienr.salgslinje_id
// to minus the credited line) is put back in stock by levering(): a copy with salgslinje_id 0. Two faults:
// - with batch control (the item group's box9) krediter(), called from linjeopdat(), put a second copy in stock,
//   unescaped, so the serial number could be sold twice;
// - the mark stayed after its copy was made, so a second credit note or return line of the same invoice line took
//   the same serial number back again.
// A serial number is now put back once, and a mark that already has its copy is not taken back again.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1247 Created.
// 20261224 CL/MMR SST-1247 Another row with the same serial number, a line flag of '0' and an earlier krediter() copy (Codex round 1).
// 20261224 CL/MMR SST-1247 A return of one sale does not take another sale's pending mark (Codex round 2).
// 20261224 CL/MMR SST-1247 A return line without a credited sale line takes no serial number and stops (Codex round 3).
// 20261224 CL/MMR SST-1247 A POS line or a line flag of '0' without a credited sale line stops in krediter() and saves nothing (Codex round 4).
// 20261224 CL/MMR SST-1247 A stopped return writes nothing without a transaction, as mass invoicing delivers (Codex round 5).
// 20261224 CL/MMR SST-1247 A serial number with an apostrophe is put back once on a credit note or order line (Codex round 6).
// 20261225 CL/MMR SST-1247 A second POS or '0'-flag return of a line whose serial number is back stops without saving; a POS return without marks is delivered as before (Codex round 7).
// 20261225 CL/MMR SST-1247 With batch control the return line's $serienr text shows its serial numbers (Codex round 8).
// 20261225 CL/MMR SST-1247 The sale line's $serienr text keeps its serial numbers after a return; partial returns show their own (Codex round 9).
// 20261225 CL/MMR SST-1247 Another position's text lists only its own serial numbers (Codex round 10).

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class SerialReturnRestoreTest extends CharacterizationTestCase
{
    private static string $tempDir = '';
    private static bool $madeTempDir = false;

    /** An item group with stock and batch control, copied from the fixture's stock group. */
    private static int $batchGroup = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // levering() logs its writes to ../temp/<tenant db>/; the test makes that folder if it is missing, and removes it again.
        self::$tempDir = dirname(__DIR__, 4) . '/temp/' . CharacterizationEnv::testDb();
        self::$madeTempDir = !is_dir(self::$tempDir) && mkdir(self::$tempDir, 0700, true);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$madeTempDir) {
            foreach (array_diff(scandir(self::$tempDir) ?: [], ['.', '..']) as $name) {
                if (is_file(self::$tempDir . '/' . $name)) {
                    unlink(self::$tempDir . '/' . $name);
                }
            }
            rmdir(self::$tempDir);
        }
        self::$batchGroup = 0;
        parent::tearDownAfterClass();
    }

    /** @return array<string, array{bool}> */
    public static function batchControl(): array
    {
        return ['without batch control' => [false], 'with batch control' => [true]];
    }

    /** A credited serial number is in stock once after the credit note, with or without batch control. */
    #[DataProvider('batchControl')]
    public function testACreditedSerialNumberIsBackInStockOnce(bool $batch): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $note = $this->returnOrder($debtor, $item, [$saleLine], 'DK');
        $this->markForReturn($item, ['SN-A'], $saleLine);

        $res = $this->deliver($note, 'page');

        self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        self::assertSame(['SN-A'], $this->inStock($item), 'the serial number must be in stock exactly once');
    }

    /** Two serial numbers on one return line are both put back, once each. */
    #[DataProvider('batchControl')]
    public function testTwoMarkedSerialNumbersAreEachBackInStockOnce(bool $batch): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A', 'SN-B']);
        $note = $this->returnOrder($debtor, $item, [$saleLine], 'DK', 2);
        $this->markForReturn($item, ['SN-A', 'SN-B'], $saleLine);

        $res = $this->deliver($note, 'page');

        self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        self::assertSame(['SN-A', 'SN-B'], $this->inStock($item));
    }

    /** @return array<string, array{bool, string}> */
    public static function secondReturns(): array
    {
        return [
            'credit note, without batch control' => [false, 'DK'],
            'credit note, with batch control'    => [true, 'DK'],
            'order, without batch control'       => [false, 'DO'],
            'order, with batch control'          => [true, 'DO'],
        ];
    }

    /**
     * After the serial number has been credited, a second credit note (or a return line on an order) of the same
     * invoice line finds its mark again. The serial number is back already, so the return stops as one without a
     * serial number, and nothing is put back a second time.
     */
    #[DataProvider('secondReturns')]
    public function testASecondReturnOfTheSameLineDoesNotTakeTheSerialNumberBackAgain(bool $batch, string $art): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $first = $this->returnOrder($debtor, $item, [$saleLine], 'DK');
        $this->markForReturn($item, ['SN-A'], $saleLine);
        self::assertSame('OK', $this->deliver($first, 'page')['returned']);
        $marks = $this->serialRows($item);

        $second = $this->returnOrder($debtor, $item, [$saleLine], $art);
        $res = $this->deliver($second, 'page');

        self::assertSame(['SN-A'], $this->inStock($item), 'the second return put the serial number back again: ' . json_encode($res));
        self::assertTrue($res['exited'], 'the second return was delivered: ' . json_encode($res));
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)')", $res['printed']);
        self::assertSame($marks, $this->serialRows($item), 'serial numbers changed');
    }

    /** Two return lines of the same invoice line on one credit note, one serial number marked: the second line has none. */
    #[DataProvider('batchControl')]
    public function testASecondReturnLineOnTheSameCreditNoteFindsNoSerialNumber(bool $batch): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $note = $this->returnOrder($debtor, $item, [$saleLine, $saleLine], 'DK');
        $this->markForReturn($item, ['SN-A'], $saleLine);
        $before = $this->serialRows($item);

        $res = $this->deliver($note, 'page');

        self::assertSame([], $this->inStock($item), 'the credit note put the serial number back: ' . json_encode($res));
        self::assertTrue($res['exited'], 'the credit note was delivered: ' . json_encode($res));
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 2)')", $res['printed']);
        self::assertSame($before, $this->serialRows($item), 'serial numbers changed');
    }

    /**
     * A serial number that came back, was sold again on another invoice line and is returned from that line goes
     * back in stock: the mark of the first sale does not count for the second.
     */
    #[DataProvider('secondReturns')]
    public function testASerialNumberSoldAgainAfterAReturnCanBeReturnedAgain(bool $batch, string $art): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $first = $this->returnOrder($debtor, $item, [$saleLine], 'DK');
        $this->markForReturn($item, ['SN-A'], $saleLine);
        self::assertSame('OK', $this->deliver($first, 'page')['returned']);
        // One copy in stock is sold on a new invoice line, as debitor/serienummer.php and linjeopdat() leave it.
        $resale = self::$fx->order($debtor, [['item' => $item, 'antal' => 1]], ['status' => 3]);
        $resaleLine = self::lineIds($resale['id'])[0];
        self::rows("UPDATE ordrelinjer SET serienr = 'on' WHERE id = $1", [$resaleLine]);
        self::rows(
            'UPDATE serienr SET salgslinje_id = $1, batch_salg_id = 1 WHERE id = (SELECT min(id) FROM serienr WHERE vare_id = $2 AND salgslinje_id = 0)',
            [$resaleLine, $item['id']]
        );

        $second = $this->returnOrder($debtor, $item, [$resaleLine], $art);
        self::rows('UPDATE serienr SET salgslinje_id = $1 WHERE vare_id = $2 AND salgslinje_id = $3', [-$resaleLine, $item['id'], $resaleLine]);
        $res = $this->deliver($second, 'page');

        self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        self::assertSame(['SN-A'], $this->inStock($item));
    }

    /** @return array<string, array{string}> */
    public static function posSerials(): array
    {
        return ['plain serial number' => ['SN-PO'], 'serial number with an apostrophe' => ["SN'PO"]];
    }

    /**
     * A POS order (art PO) returning a serial number of an item with batch control: the serial number goes back once,
     * escaped. A second return of the line finds it back and stops without saving anything.
     */
    #[DataProvider('posSerials')]
    public function testAPosReturnWithBatchControlPutsTheSerialNumberBackOnce(string $sn): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem(true);
        $saleLine = $this->soldSerials($debtor, $item, [$sn]);
        $pos = $this->returnOrder($debtor, $item, [$saleLine], 'PO');
        $this->markForReturn($item, [$sn], $saleLine);

        $res = $this->deliver($pos, 'page');

        self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        self::assertSame([$sn], $this->inStock($item));

        $before = $this->stockState($item);
        $again = $this->returnOrder($debtor, $item, [$saleLine], 'PO');
        $res = $this->deliver($again, 'page');
        self::assertSame($before, $this->stockState($item), 'a second POS return saved something: ' . json_encode($res));
        self::assertTrue($res['exited']);
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)')", $res['printed']);
        self::assertStringContainsString("URL=pos_ordre.php?id=$again", $res['printed']);
    }

    /** @return array<string, array{bool, string}> */
    public static function firstReturns(): array
    {
        return [
            'credit note, without batch control' => [false, 'DK'],
            'credit note, with batch control'    => [true, 'DK'],
            'order, without batch control'       => [false, 'DO'],
            'order, with batch control'          => [true, 'DO'],
            'POS order, with batch control'      => [true, 'PO'],
        ];
    }

    /**
     * Another row of the item with the same serial number (another purchase, sold on another line) is newer than the
     * sold one. It is not a copy of this sale's return, so the first return still puts the serial number back.
     */
    #[DataProvider('firstReturns')]
    public function testAnotherRowWithTheSameSerialNumberDoesNotHideAFirstReturn(bool $batch, string $art): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $purchase = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => $item, 'antal' => 1]], ['status' => 3]);
        $otherSaleLine = $this->soldSerials($debtor, $item, []);
        self::rows(
            'INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, $2, $3, 0, 1, $4)',
            [$item['id'], self::lineIds($purchase['id'])[0], $otherSaleLine, 'SN-A']
        );
        $return = $this->returnOrder($debtor, $item, [$saleLine], $art);
        $this->markForReturn($item, ['SN-A'], $saleLine);

        $res = $this->deliver($return, 'page');

        self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        self::assertSame(['SN-A'], $this->inStock($item));
    }

    /** @return array<string, array{string}> */
    public static function zeroFlagReturns(): array
    {
        return ['credit note' => ['DK'], 'order' => ['DO']];
    }

    /**
     * A return line whose serial flag is '0' (read as not set by the serial check) of an item with batch control: the
     * serial number goes back once, and a second return of the line stops without saving anything.
     */
    #[DataProvider('zeroFlagReturns')]
    public function testALineFlagOfZeroIsPutBackOnceWithBatchControl(string $art): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem(true);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $first = $this->returnOrder($debtor, $item, [$saleLine], $art);
        self::rows("UPDATE ordrelinjer SET serienr = '0' WHERE ordre_id = $1", [$first]);
        $this->markForReturn($item, ['SN-A'], $saleLine);

        self::assertSame('OK', $this->deliver($first, 'page')['returned']);
        self::assertSame(['SN-A'], $this->inStock($item));

        $before = $this->stockState($item);
        $second = $this->returnOrder($debtor, $item, [$saleLine], $art);
        self::rows("UPDATE ordrelinjer SET serienr = '0' WHERE ordre_id = $1", [$second]);
        $res = $this->deliver($second, 'page');
        self::assertSame($before, $this->stockState($item), 'a second return saved something: ' . json_encode($res));
        self::assertTrue($res['exited']);
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)')", $res['printed']);
    }

    /**
     * A serial number put back by krediter() before this change (its copy has kobslinje_id = the return line, whose
     * kred_linje_id is the sold line) counts as back: a new return of the line does not put it back again.
     */
    #[DataProvider('historicalCopies')]
    public function testACopyMadeByKrediterBeforeCountsAsBack(string $art, string $flag, bool $batch): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $earlier = $this->returnOrder($debtor, $item, [$saleLine], 'DK');
        self::rows('UPDATE ordrer SET status = 3 WHERE id = $1', [$earlier]);
        $this->markForReturn($item, ['SN-A'], $saleLine);
        self::rows(
            'INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, $2, 0, 0, 0, $3)',
            [$item['id'], self::lineIds($earlier)[0], 'SN-A']
        );
        $before = $this->stockState($item);

        $again = $this->returnOrder($debtor, $item, [$saleLine], $art);
        self::rows('UPDATE ordrelinjer SET serienr = $1 WHERE ordre_id = $2', [$flag, $again]);
        $res = $this->deliver($again, 'page');

        self::assertSame($before, $this->stockState($item), 'the return saved something: ' . json_encode($res));
        self::assertTrue($res['exited']);
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)')", $res['printed']);
    }

    /** @return array<string, array{string, string, bool}> art, line flag, batch control */
    public static function historicalCopies(): array
    {
        return [
            'credit note, without batch control'       => ['DK', 'on', false],
            "POS order, flag 'on', with batch control"  => ['PO', 'on', true],
            "credit note, flag '0', with batch control" => ['DK', '0', true],
            "order, flag '0', with batch control"       => ['DO', '0', true],
        ];
    }

    /**
     * A POS return of an item with batch control and serial numbers, crediting a sale line that has no marks (the POS
     * cannot choose serial numbers): delivered as before, the stock goes up and no serial number is put back.
     */
    public function testAPosReturnWithoutMarksIsDeliveredAsBefore(): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem(true);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $pos = $this->returnOrder($debtor, $item, [$saleLine], 'PO');

        $res = $this->deliver($pos, 'page');

        self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        self::assertEquals(101, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning']);
        self::assertSame([], $this->inStock($item));
    }

    /**
     * Two separate orders returning the same sale line with a line flag of '0', delivered without a transaction as mass
     * invoicing does: the first puts the serial number back, the second stops and writes nothing.
     */
    public function testASecondZeroFlagReturnWritesNothingWithoutATransaction(): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem(true);
        $saleLine = $this->soldSerials($debtor, $item, ["SN'Z"]);
        $first = $this->returnOrder($debtor, $item, [$saleLine], 'DO');
        self::rows("UPDATE ordrelinjer SET serienr = '0' WHERE ordre_id = $1", [$first]);
        $this->markForReturn($item, ["SN'Z"], $saleLine);
        self::assertSame('OK', $this->deliverWithoutTransaction($first)['returned']);
        self::assertSame(["SN'Z"], $this->inStock($item));
        $before = $this->stockState($item);

        $second = $this->returnOrder($debtor, $item, [$saleLine], 'DO');
        self::rows("UPDATE ordrelinjer SET serienr = '0' WHERE ordre_id = $1", [$second]);
        $res = $this->deliverWithoutTransaction($second);

        self::assertSame($before, $this->stockState($item), 'the second return wrote something: ' . json_encode($res));
        self::assertTrue($res['exited']);
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)')", $res['printed']);
    }

    /**
     * Two sales of the item: A is returned on a credit note, B is marked on a credit note not delivered yet. A return
     * line on an order crediting A's sale line finds A back already and must not take B's mark: it stops and changes
     * nothing. B's own credit note then puts B back once.
     */
    #[DataProvider('batchControl')]
    public function testAReturnOfOneSaleDoesNotTakeAnotherSalesPendingMark(bool $batch): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $lineA = $this->soldSerials($debtor, $item, ['SN-A']);
        $lineB = $this->soldSerials($debtor, $item, ['SN-B']);
        $noteA = $this->returnOrder($debtor, $item, [$lineA], 'DK');
        $this->markForReturn($item, ['SN-A'], $lineA);
        self::assertSame('OK', $this->deliver($noteA, 'page')['returned']);
        $noteB = $this->returnOrder($debtor, $item, [$lineB], 'DK');
        $this->markForReturn($item, ['SN-B'], $lineB);
        $before = $this->serialRows($item);

        $orderA = $this->returnOrder($debtor, $item, [$lineA], 'DO');
        $res = $this->deliver($orderA, 'page');

        self::assertSame(['SN-A'], $this->inStock($item), 'the return of A put another serial number back: ' . json_encode($res));
        self::assertTrue($res['exited'], 'the return of A was delivered: ' . json_encode($res));
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)')", $res['printed']);
        self::assertSame($before, $this->serialRows($item), 'serial numbers changed');

        self::assertSame('OK', $this->deliver($noteB, 'page')['returned']);
        self::assertSame(['SN-A', 'SN-B'], $this->inStock($item));
    }

    /** @return array<string, array{bool, string, ?int, bool}> batch control, art, credited line, the mark already back */
    public static function unlinkedReturns(): array
    {
        $cases = [];
        foreach (['DO' => 'order', 'DK' => 'credit note'] as $art => $name) {
            foreach ([[-1, '-1 (Opret som indkøb)'], [0, '0'], [null, 'none']] as [$kred, $kredName]) {
                foreach ([false, true] as $batch) {
                    foreach ([false, true] as $back) {
                        $label = "$name, credited line $kredName, " . ($batch ? 'with' : 'without') . ' batch control, mark ' . ($back ? 'back already' : 'pending');
                        $cases[$label] = [$batch, $art, $kred, $back];
                    }
                }
            }
        }
        return $cases;
    }

    /**
     * A return line without a credited sale line (none, 0, or -1 from "Opret som indkøb" in the batch window) has no
     * serial number to take back: it stops and changes nothing, whether the item's mark is pending on a credit note or
     * already back in stock, and an unsold serial number stays where it is. The pending credit note then puts its serial
     * number back once.
     */
    #[DataProvider('unlinkedReturns')]
    public function testAReturnWithoutACreditedLineTakesNoSerialNumber(bool $batch, string $art, ?int $kred, bool $back): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $note = $this->returnOrder($debtor, $item, [$saleLine], 'DK');
        $this->markForReturn($item, ['SN-A'], $saleLine);
        if ($back) {
            self::assertSame('OK', $this->deliver($note, 'page')['returned']);
        }
        self::rows('INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, 0, 0, 0, $2)', [$item['id'], 'SN-UNSOLD']);
        $before = $this->serialRows($item);

        $unlinked = $this->returnOrder($debtor, $item, [$saleLine], $art);
        self::rows('UPDATE ordrelinjer SET kred_linje_id = $1 WHERE ordre_id = $2', [$kred, $unlinked]);
        $res = $this->deliver($unlinked, 'page');

        self::assertSame($before, $this->serialRows($item), 'serial numbers changed: ' . json_encode($res));
        self::assertTrue($res['exited'], 'the return was delivered: ' . json_encode($res));
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)')", $res['printed']);
        self::assertSame([], self::rows('SELECT id FROM batch_salg WHERE ordre_id = $1', [$unlinked]), 'a delivery row is left');

        if (!$back) {
            self::assertSame('OK', $this->deliver($note, 'page')['returned']);
        }
        self::assertSame(['SN-A', 'SN-UNSOLD'], $this->inStock($item));
    }

    /** @return array<string, array{string, string, ?int}> art, line flag, credited line */
    public static function fallbackWithoutCreditedLine(): array
    {
        $cases = [];
        foreach ([['DO', '0'], ['DK', '0'], ['PO', '0'], ['PO', 'on']] as [$art, $flag]) {
            foreach ([[-1, '-1'], [0, '0'], [null, 'none']] as [$kred, $kredName]) {
                $cases["$art, line flag '$flag', credited line $kredName"] = [$art, $flag, $kred];
            }
        }
        return $cases;
    }

    /**
     * A POS line, or a line flag of '0' (read as not set by the serial check), of an item with batch control and serial
     * numbers without a credited sale line stops with the return alert and saves nothing: stock, batches and serial
     * numbers are as before, and the pending credit note still puts its serial number back once.
     */
    #[DataProvider('fallbackWithoutCreditedLine')]
    public function testAKrediterReturnWithoutACreditedLineStops(string $art, string $flag, ?int $kred): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem(true);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $note = $this->returnOrder($debtor, $item, [$saleLine], 'DK');
        $this->markForReturn($item, ['SN-A'], $saleLine);
        self::rows('INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, 0, 0, 0, $2)', [$item['id'], 'SN-UNSOLD']);
        $before = $this->stockState($item);

        $unlinked = $this->returnOrder($debtor, $item, [$saleLine], $art);
        self::rows('UPDATE ordrelinjer SET serienr = $1, kred_linje_id = $2 WHERE ordre_id = $3', [$flag, $kred, $unlinked]);
        $res = $this->deliver($unlinked, 'page');

        self::assertSame($before, $this->stockState($item), 'the return saved something: ' . json_encode($res));
        self::assertTrue($res['exited'], 'the return was delivered: ' . json_encode($res));
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)')", $res['printed']);
        $page = $art === 'PO' ? 'pos_ordre.php' : 'ordre.php';
        self::assertStringContainsString("<meta http-equiv=\"refresh\" content=\"0;URL=$page?id=$unlinked\">", $res['printed']);

        self::assertSame('OK', $this->deliver($note, 'page')['returned']);
        self::assertSame(['SN-A', 'SN-UNSOLD'], $this->inStock($item));
    }

    /**
     * Mass invoicing (debitor/massefakt.php) delivers without a transaction, so a stop must come before any write. Two
     * return lines of the same sale line on one order with one marked serial number: the second line stops and nothing
     * is written (the first line's copy is not inserted yet). With the second line removed the order delivers once.
     */
    #[DataProvider('batchControl')]
    public function testAStoppedReturnWritesNothingWithoutATransaction(bool $batch): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $order = $this->returnOrder($debtor, $item, [$saleLine, $saleLine], 'DO');
        $this->markForReturn($item, ['SN-A'], $saleLine);
        $before = $this->stockState($item);

        $res = $this->deliverWithoutTransaction($order);

        self::assertSame($before, $this->stockState($item), 'the stopped delivery wrote something: ' . json_encode($res));
        self::assertTrue($res['exited'], 'the order was delivered: ' . json_encode($res));
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 2)')", $res['printed']);

        self::rows('DELETE FROM ordrelinjer WHERE id = $1', [self::lineIds($order)[1]]);
        self::assertSame('OK', $this->deliverWithoutTransaction($order)['returned']);
        self::assertSame(['SN-A'], $this->inStock($item));
    }

    /** @return array<string, array{string, string, int}> art, line flag, credited line */
    public static function fallbackWithoutTransaction(): array
    {
        return [
            "order, line flag '0', credited line -1"      => ['DO', '0', -1],
            "order, line flag '0', credited line 0"       => ['DO', '0', 0],
            "credit note, line flag '0', credited line -1" => ['DK', '0', -1],
            "POS order, line flag 'on', credited line 0"  => ['PO', 'on', 0],
        ];
    }

    /** A POS line or a line flag of '0' without a credited line stops before any write, also without a transaction. */
    #[DataProvider('fallbackWithoutTransaction')]
    public function testAKrediterReturnWithoutACreditedLineWritesNothingWithoutATransaction(string $art, string $flag, int $kred): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem(true);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A']);
        $note = $this->returnOrder($debtor, $item, [$saleLine], 'DK');
        $this->markForReturn($item, ['SN-A'], $saleLine);
        $before = $this->stockState($item);

        $unlinked = $this->returnOrder($debtor, $item, [$saleLine], $art);
        self::rows('UPDATE ordrelinjer SET serienr = $1, kred_linje_id = $2 WHERE ordre_id = $3', [$flag, $kred, $unlinked]);
        $res = $this->deliverWithoutTransaction($unlinked);

        self::assertSame($before, $this->stockState($item), 'the stopped delivery wrote something: ' . json_encode($res));
        self::assertTrue($res['exited'], 'the return was delivered: ' . json_encode($res));
        self::assertStringContainsString("alert('Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)')", $res['printed']);
        self::assertSame('OK', $this->deliver($note, 'page')['returned']);
        self::assertSame(['SN-A'], $this->inStock($item));
    }

    /**
     * A serial number with an apostrophe, returned on a credit note or an order line crediting its sale, is put back once
     * with its exact text, and a second return of the line does not put it back again.
     */
    #[DataProvider('secondReturns')]
    public function testASerialNumberWithAnApostropheIsPutBackOnce(bool $batch, string $art): void
    {
        $sn = "SN'7";
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, [$sn]);
        $first = $this->returnOrder($debtor, $item, [$saleLine], $art);
        $this->markForReturn($item, [$sn], $saleLine);

        $res = $this->deliver($first, 'page');

        self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        self::assertSame([$sn], $this->inStock($item));

        $second = $this->returnOrder($debtor, $item, [$saleLine], $art);
        $again = $this->deliver($second, 'page');
        self::assertSame([$sn], $this->inStock($item), 'a second return put it back again: ' . json_encode($again));
        self::assertTrue($again['exited']);
        self::assertStringNotContainsString('Uforudset', $again['printed']);
    }

    /** @return array<string, array{string, list<string>}> art, serial numbers */
    public static function returnLineTexts(): array
    {
        return [
            'credit note, one serial number'  => ['DK', ['SN-A']],
            'credit note, two serial numbers' => ['DK', ['SN-A', 'SN-B']],
            'order, two serial numbers'       => ['DO', ['SN-A', 'SN-B']],
            'POS order, two serial numbers'   => ['PO', ['SN-A', 'SN-B']],
        ];
    }

    /**
     * With batch control the return line's text ($serienr, filled in by includes/var2str.php on the order page and the
     * printed document) shows the serial numbers it took back, as it did when krediter() made the copy, and the sale
     * line keeps showing the serial numbers it sold.
     *
     * @param list<string> $serials
     */
    #[DataProvider('returnLineTexts')]
    public function testTheReturnLineTextShowsItsSerialNumbers(string $art, array $serials): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem(true);
        $saleLine = $this->soldSerials($debtor, $item, $serials);
        $sale = (int)self::one('SELECT ordre_id FROM ordrelinjer WHERE id = $1', [$saleLine])['ordre_id'];
        self::assertSame('Solgt ' . implode(', ', $serials), $this->lineText($sale, 'Solgt $serienr'));
        $return = $this->returnOrder($debtor, $item, [$saleLine], $art, count($serials));
        $this->markForReturn($item, $serials, $saleLine);

        self::assertSame('OK', $this->deliver($return, 'page')['returned']);

        self::assertSame('Returneret ' . implode(', ', $serials), $this->lineText($return, 'Returneret $serienr'));
        self::assertSame('Solgt ' . implode(', ', $serials), $this->lineText($sale, 'Solgt $serienr'), 'the sale line lost its serial numbers');
        self::assertSame($serials, $this->inStock($item));
    }

    /**
     * Two partial returns of one sale line: each return line's text shows the serial number it took back, the sale line
     * keeps both. Without batch control the sale line keeps both and a return line shows none, as before.
     */
    #[DataProvider('batchControl')]
    public function testPartialReturnsKeepTheirOwnSerialNumbersInTheText(bool $batch): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem($batch);
        $saleLine = $this->soldSerials($debtor, $item, ['SN-A', 'SN-B']);
        $sale = (int)self::one('SELECT ordre_id FROM ordrelinjer WHERE id = $1', [$saleLine])['ordre_id'];
        $first = $this->returnOrder($debtor, $item, [$saleLine], 'DK');
        $this->markForReturn($item, ['SN-A'], $saleLine);
        self::assertSame('OK', $this->deliver($first, 'page')['returned']);
        $second = $this->returnOrder($debtor, $item, [$saleLine], 'DK');
        $this->markForReturn($item, ['SN-B'], $saleLine);
        self::assertSame('OK', $this->deliver($second, 'page')['returned']);

        self::assertSame('Solgt SN-A, SN-B', $this->lineText($sale, 'Solgt $serienr'));
        self::assertSame($batch ? 'Retur SN-A' : 'Retur ', $this->lineText($first, 'Retur $serienr'));
        self::assertSame($batch ? 'Retur SN-B' : 'Retur ', $this->lineText($second, 'Retur $serienr'));
        self::assertSame(['SN-A', 'SN-B'], $this->inStock($item));
    }

    /** A serial item on position 2 of the sale, a plain item on position 1: each position's text lists only its own. */
    public function testTheTextOfAnotherPositionListsOnlyItsOwnSerialNumbers(): void
    {
        $debtor = self::$fx->debtor();
        $item = $this->serialItem(true);
        $plain = self::$fx->item(['salgspris' => 100]);
        $sale = self::$fx->order($debtor, [['item' => $plain, 'antal' => 1], ['item' => $item, 'antal' => 1]], ['status' => 3]);
        $saleLine = self::lineIds($sale['id'])[1];
        self::rows("UPDATE ordrelinjer SET serienr = 'on', leveret = antal WHERE id = $1", [$saleLine]);
        self::rows('INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, $2, 0, 1, $3)', [$item['id'], $saleLine, 'SN-P2']);
        $note = $this->returnOrder($debtor, $item, [$saleLine], 'DK');
        $this->markForReturn($item, ['SN-P2'], $saleLine);

        self::assertSame('OK', $this->deliver($note, 'page')['returned']);

        self::assertSame('Solgt SN-P2', $this->lineText($sale['id'], 'Solgt $serienr', 2));
        self::assertSame('Solgt ', $this->lineText($sale['id'], 'Solgt $serienr', 1));
        self::assertSame('Retur SN-P2', $this->lineText($note, 'Retur $serienr'));
    }

    /** The text of the order's line on position $posnr with its variables filled in by includes/var2str.php. */
    private function lineText(int $orderId, string $text, int $posnr = 1): string
    {
        return $this->runChildJson('run_var2str.php', [$orderId, $posnr, $text, CharacterizationEnv::testDb()])['text'];
    }

    /**
     * A stock item with serial numbers, in an item group with batch control when asked.
     *
     * @return array{id:int, varenr:string, salgspris:float, kostpris:float, gruppe:int}
     */
    private function serialItem(bool $batch): array
    {
        $item = self::$fx->item(['salgspris' => 100, 'kostpris' => 50]);
        self::rows("UPDATE varer SET serienr = 'on' WHERE id = $1", [$item['id']]);
        if (!$batch) {
            return $item;
        }
        if (self::$batchGroup === 0) {
            $from = self::one("SELECT * FROM grupper WHERE art = 'VG' AND kodenr::text = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$regnaar]);
            unset($from['id']);
            $from['kodenr'] = (string)(9340 + random_int(0, 99));
            $from['beskrivelse'] = 'Batch-kontrol (test)';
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
     * An invoiced sale of the serial numbers on one line, as debitor/serienummer.php and linjeopdat() leave it.
     *
     * @param list<string> $serials
     * @return int The sale line.
     */
    private function soldSerials(array $debtor, array $item, array $serials): int
    {
        $sale = self::$fx->order($debtor, [['item' => $item, 'antal' => count($serials)]], ['status' => 3]);
        $line = self::lineIds($sale['id'])[0];
        self::rows("UPDATE ordrelinjer SET serienr = 'on', leveret = antal WHERE id = $1", [$line]);
        foreach ($serials as $sn) {
            self::rows(
                'INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, $2, 0, 1, $3)',
                [$item['id'], $line, $sn]
            );
        }
        return $line;
    }

    /**
     * A credit note (DK) or an order (DO) with one return line per credited line.
     *
     * @param list<int> $creditedLines
     */
    private function returnOrder(array $debtor, array $item, array $creditedLines, string $art, int $qty = 1): int
    {
        $lines = array_map(static fn (int $l): array => ['item' => $item, 'antal' => -$qty], $creditedLines);
        $order = self::$fx->order($debtor, $lines, ['art' => $art]);
        foreach (self::lineIds($order['id']) as $i => $line) {
            self::rows("UPDATE ordrelinjer SET serienr = 'on', kred_linje_id = $1 WHERE id = $2", [$creditedLines[$i], $line]);
        }
        return $order['id'];
    }

    /** @param list<string> $serials Marked for return from the sale line, as debitor/serienummer.php does. */
    private function markForReturn(array $item, array $serials, int $saleLine): void
    {
        foreach ($serials as $sn) {
            self::rows('UPDATE serienr SET salgslinje_id = $1 WHERE vare_id = $2 AND serienr = $3 AND salgslinje_id = $4', [-$saleLine, $item['id'], $sn, $saleLine]);
        }
    }

    /** @return list<int> */
    private static function lineIds(int $orderId): array
    {
        return array_map(static fn (array $r): int => (int)$r['id'], self::rows('SELECT id FROM ordrelinjer WHERE ordre_id = $1 ORDER BY posnr, id', [$orderId]));
    }

    /** @return list<string> The item's serial numbers in stock (salgslinje_id 0), one entry per row. */
    private function inStock(array $item): array
    {
        return array_map(static fn (array $r): string => $r['serienr'], self::rows('SELECT serienr FROM serienr WHERE vare_id = $1 AND salgslinje_id = 0 ORDER BY serienr, id', [$item['id']]));
    }

    /** @return list<array<string,string>> */
    private function serialRows(array $item): array
    {
        return self::rows('SELECT id, kobslinje_id, salgslinje_id, batch_salg_id, serienr FROM serienr WHERE vare_id = $1 ORDER BY id', [$item['id']]);
    }

    /** @return array<string, mixed> The item's stock, lagerstatus, batches, deliveries and serial numbers. */
    private function stockState(array $item): array
    {
        return [
            'varer' => self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']]),
            'lagerstatus' => self::rows('SELECT id, lager, beholdning FROM lagerstatus WHERE vare_id = $1 ORDER BY id', [$item['id']]),
            'batch_kob' => self::rows('SELECT id, antal, rest FROM batch_kob WHERE vare_id = $1 ORDER BY id', [$item['id']]),
            'batch_salg' => self::rows('SELECT id, antal FROM batch_salg WHERE vare_id = $1 ORDER BY id', [$item['id']]),
            'serienr' => $this->serialRows($item),
        ];
    }

    /** @return array{returned: ?string, printed: string, exited: bool} As debitor/massefakt.php delivers: no transaction. */
    private function deliverWithoutTransaction(int $orderId): array
    {
        return $this->runChildJson('run_levering_no_transaction.php', [$orderId, CharacterizationEnv::testDb()]);
    }

    /** @return array{returned: ?string, printed: string, exited: bool, writeFailed: bool} */
    private function deliver(int $orderId, string $mode): array
    {
        return $this->runChildJson('run_levering_call.php', [$orderId, CharacterizationEnv::testDb(), $mode, 'quick', 'commit']);
    }
}
