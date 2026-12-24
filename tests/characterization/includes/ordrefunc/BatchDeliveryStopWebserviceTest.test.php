<?php
// tests/characterization/includes/ordrefunc/BatchDeliveryStopWebserviceTest.test.php
//
// An item with batch control (the item group's box9) is delivered by batch_salg_lev() and returned by krediter(),
// both called from linjeopdat(). Their stops (the reserved quantity does not match, the reserved purchase is gone,
// the credited sale has a delivery without a batch) printed an alert and a redirect to ordre.php and ended the
// request, also when an API caller (webservice set: REST, SOAP, booking) delivered the order, so the caller got a
// page instead of an answer. With webservice set levering() now returns the text; from the order page (webservice
// empty) nothing changed.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1248 Created.

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class BatchDeliveryStopWebserviceTest extends CharacterizationTestCase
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

    /**
     * Each stop: how the order is set up, the text an API caller gets, and the alert the order page gets.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function stops(): array
    {
        return [
            'nothing reserved for the sale' => [
                'unreserved',
                'Reserveret antal stemmer ikke overens med antal til levering (pos nr: 2)',
                "alert('Reserveret antal stemmer ikke overens med antal til levering (pos nr: 2)')",
            ],
            'the reserved purchase is gone' => [
                'gone',
                'Indkøbsordre kan ikke findes - levering kan ikke foretages - Kontakt systemadministrator (pos nr: 2)',
                "alert('Hmm - Indkbsordre kan ikke findes - levering kan ikke foretages - Kontakt systemadministrator')",
            ],
            'the credited sale has a delivery without a batch' => [
                'unbatched',
                'Der er observeret en uoverensstemmelse mellem oprindelig ordre og denne (pos nr: 2). Rapporter venligst til udviklingsteamet.',
                'alert ("Der er observeret en uoverensstemmelse mellem mellem oprindelig ordre og denne (pos nr: 2)',
            ],
        ];
    }

    /** An API caller gets the stop as levering()'s answer; nothing is printed, the request goes on, and the caller's rollback leaves nothing. */
    #[DataProvider('stops')]
    public function testAWebserviceCallGetsTheStopBack(string $case, string $text, string $alert): void
    {
        [$orderId, $items] = $this->orderFor($case);
        $before = $this->stock($items);

        $res = $this->deliver($orderId, 'webservice');

        self::assertSame(['returned' => $text, 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        self::assertSame([], self::rows('SELECT id FROM batch_salg WHERE ordre_id = $1', [$orderId]), 'a delivery row is left');
        self::assertSame($before, $this->stock($items), 'stock moved');
    }

    /** From the order page (webservice empty) the stop is the alert and the redirect it always was. */
    #[DataProvider('stops')]
    public function testTheOrderPageStillGetsTheAlert(string $case, string $text, string $alert): void
    {
        [$orderId] = $this->orderFor($case);

        $res = $this->deliver($orderId, 'page');

        self::assertTrue($res['exited'], 'levering() returned to the order page instead of stopping it: ' . json_encode($res));
        self::assertNull($res['returned']);
        self::assertStringContainsString($alert, $res['printed']);
        self::assertStringContainsString("<meta http-equiv=\"refresh\" content=\"0;URL=ordre.php?id=$orderId\">", $res['printed']);
    }

    /** A batch item with stock on a received batch is delivered as before, in both modes. */
    public function testABatchItemInStockIsDelivered(): void
    {
        foreach (['webservice', 'page'] as $mode) {
            $item = $this->batchItem();
            $this->receivedBatch($item, 5);
            $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 1]]);

            $res = $this->deliver($order['id'], $mode);

            self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res, $mode);
        }
    }

    /**
     * Makes the order for one stop. A plain item on line 1 is delivered before the stop on line 2.
     *
     * @return array{0: int, 1: list<int>} Order id, the items whose stock is checked.
     */
    private function orderFor(string $case): array
    {
        $debtor = self::$fx->debtor();
        $plain = self::$fx->item(['salgspris' => 100]);
        $item = $this->batchItem();
        switch ($case) {
            case 'unreserved':
                // No batch has stock, so nothing can be reserved for the line.
                $order = self::$fx->order($debtor, [['item' => $plain, 'antal' => 1], ['item' => $item, 'antal' => 1]]);
                return [$order['id'], [$plain['id'], $item['id']]];
            case 'gone':
                // The line's reservation names a batch that no longer exists.
                $order = self::$fx->order($debtor, [['item' => $plain, 'antal' => 1], ['item' => $item, 'antal' => 1]]);
                $line = self::lineIds($order['id'])[1];
                $missing = (int)self::one('SELECT COALESCE(max(id), 0) + 1000 AS id FROM batch_kob')['id'];
                self::rows('INSERT INTO reservation (linje_id, vare_id, batch_kob_id, antal, lager) VALUES ($1, $2, $3, 1, 0)', [$line, $item['id'], $missing]);
                return [$order['id'], [$plain['id'], $item['id']]];
            case 'unbatched':
                // The credited sale line was delivered without a batch (batch_salg.batch_kob_id 0).
                $sale = self::$fx->order($debtor, [['item' => $item, 'antal' => 1]], ['status' => 3]);
                $saleLine = self::lineIds($sale['id'])[0];
                self::rows(
                    "INSERT INTO batch_salg (batch_kob_id, vare_id, linje_id, salgsdate, ordre_id, antal, lev_nr, lager, variant_id) VALUES (0, $1, $2, CURRENT_DATE, $3, 1, 1, 0, 0)",
                    [$item['id'], $saleLine, $sale['id']]
                );
                $order = self::$fx->order($debtor, [['item' => $plain, 'antal' => 1], ['item' => $item, 'antal' => -1]], ['art' => 'DK']);
                self::rows('UPDATE ordrelinjer SET kred_linje_id = $1 WHERE ordre_id = $2 AND vare_id = $3', [$saleLine, $order['id'], $item['id']]);
                return [$order['id'], [$plain['id'], $item['id']]];
        }
        self::fail("unknown case $case");
    }

    /** @return array{id:int, varenr:string, salgspris:float, kostpris:float, gruppe:int} A stock item in an item group with batch control. */
    private function batchItem(): array
    {
        $item = self::$fx->item(['salgspris' => 100, 'kostpris' => 50]);
        if (self::$batchGroup === 0) {
            $from = self::one("SELECT * FROM grupper WHERE art = 'VG' AND kodenr::text = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$regnaar]);
            unset($from['id']);
            $from['kodenr'] = (string)(9440 + random_int(0, 99));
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

    /** A received purchase batch of the item with $qty in stock. */
    private function receivedBatch(array $item, float $qty): void
    {
        self::rows(
            "INSERT INTO batch_kob (vare_id, linje_id, ordre_id, kobsdate, fakturadate, antal, rest, pris, lager, variant_id) VALUES ($1, 0, 0, CURRENT_DATE, CURRENT_DATE, $2, $2, 50, 0, 0)",
            [$item['id'], $qty]
        );
    }

    /** @return list<int> */
    private static function lineIds(int $orderId): array
    {
        return array_map(static fn (array $r): int => (int)$r['id'], self::rows('SELECT id FROM ordrelinjer WHERE ordre_id = $1 ORDER BY posnr, id', [$orderId]));
    }

    /**
     * @param list<int> $items
     * @return array<int, array{string, string}> Per item: varer.beholdning and the sum of lagerstatus.
     */
    private function stock(array $items): array
    {
        $out = [];
        foreach ($items as $id) {
            $out[$id] = [
                (string)self::one('SELECT beholdning FROM varer WHERE id = $1', [$id])['beholdning'],
                (string)self::one('SELECT COALESCE(sum(beholdning), 0) AS b FROM lagerstatus WHERE vare_id = $1', [$id])['b'],
            ];
        }
        return $out;
    }

    /** @return array{returned: ?string, printed: string, exited: bool, writeFailed: bool} */
    private function deliver(int $orderId, string $mode): array
    {
        // As the API callers do before levering(): every line is set to be delivered in full.
        self::rows('UPDATE ordrelinjer SET leveres = antal WHERE ordre_id = $1', [$orderId]);
        return $this->runChildJson('run_levering_call.php', [$orderId, CharacterizationEnv::testDb(), $mode, 'quick', 'rollback']);
    }
}
