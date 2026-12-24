<?php
// tests/characterization/includes/ordrefunc/DeliveryStopWebserviceTest.test.php
//
// SST-1239: levering() stops a delivery for an item with serial numbers when the chosen serial numbers do not match
// the quantity (delivery and return), for an item variant without a variant, for too much to deliver and for an item
// without varegruppe. It printed an alert and a redirect to ordre.php and ended the request, also when an API caller
// (webservice set: REST, SOAP, booking) made the call, so the caller never answered and could not roll back.
// With webservice set levering() now returns the text; from the order page (webservice empty) nothing changed.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1239 Created.
// 20261224 CL/MMR SST-1239 The order's ref and a returned serial number with an apostrophe reach SQL escaped (Codex).
// 20261224 CL/MMR SST-1239 A return line (credit note or ordinary order) takes back only the serial number marked from its credited line, of its item (Codex rounds 2-3).

require_once __DIR__ . '/../../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class DeliveryStopWebserviceTest extends CharacterizationTestCase
{
    private static string $tempDir = '';
    private static bool $madeTempDir = false;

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
        parent::tearDownAfterClass();
    }

    /**
     * Each stop: how the order is set up, how levering() is called, and the text it stops with.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function stops(): array
    {
        return [
            'serial numbers not chosen' => ['serial', 'quick', 'Der er sat 1 til levering men valgt 0 serienumre (pos nr: 1)'],
            'serial numbers on a return' => ['serial-return', 'quick', 'Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)'],
            'variant item without variant' => ['variant', 'quick', 'Ingen variantinformation for varenr: %varenr%, variantvarer skal indsættes med stregkode'],
            'too much to deliver' => ['too-much', 'lines', 'Der er sat for meget til levering (pos nr. 1)'],
            'item without varegruppe' => ['no-group', 'quick', 'Vare tilhører ikke nogen varegruppe - kontroller vare og indstillinger! (pos nr: 2)'],
        ];
    }

    /** An API caller gets the stop as levering()'s answer; nothing is printed and the request goes on. */
    #[DataProvider('stops')]
    public function testAWebserviceCallGetsTheStopBack(string $case, string $how, string $text): void
    {
        [$orderId, $varenr, $items] = $this->orderFor($case);

        $res = $this->deliver($orderId, 'webservice', $how);

        self::assertFalse($res['exited'], "levering() ended the request:\n" . $res['printed']);
        self::assertSame(str_replace('%varenr%', $varenr, $text), $res['returned']);
        self::assertSame('', $res['printed'], 'levering() printed a page to an API caller');
        self::assertFalse($res['writeFailed'], 'a write in levering() failed');
        $this->assertNothingDelivered($orderId, $items);
    }

    /** From the order page (webservice empty) the stop is the alert and the redirect it always was. */
    #[DataProvider('stops')]
    public function testTheOrderPageStillGetsTheAlert(string $case, string $how, string $text): void
    {
        [$orderId, $varenr] = $this->orderFor($case);

        $res = $this->deliver($orderId, 'page', $how);

        self::assertTrue($res['exited'], 'levering() returned to the order page instead of stopping it');
        self::assertNull($res['returned']);
        $alert = str_replace(['%varenr%', 'tilhører'], [$varenr, 'tilh&oslash;rer'], $text);
        self::assertStringContainsString($alert, $res['printed']);
        self::assertStringContainsString("<meta http-equiv=\"refresh\" content=\"0;URL=ordre.php?id=$orderId\">", $res['printed']);
    }

    /** An order without a stop is delivered as before, in both modes. */
    public function testAPlainOrderIsDelivered(): void
    {
        foreach (['webservice', 'page'] as $mode) {
            $item = self::$fx->item(['salgspris' => 100]);
            $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 1]]);

            $res = $this->deliver($order['id'], $mode, 'quick');

            self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res, $mode);
        }
    }

    /** The order's ref (the employee who made it) went into the department lookup as stored; an apostrophe broke it. */
    public function testAReferenceWithAnApostropheIsLookedUp(): void
    {
        $item = self::$fx->item(['salgspris' => 100]);
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => 1]]);
        self::rows("UPDATE ordrer SET afd = NULL, ref = $1 WHERE id = $2", [Fixtures::TAG . " O'Brien", $order['id']]);

        $res = $this->deliver($order['id'], 'webservice', 'quick');

        self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
    }

    /** A return takes back the serial number marked from its credited line; its text went into the insert as stored. */
    public function testAReturnedSerialNumberWithAnApostropheIsTakenBack(): void
    {
        [$orderId, , $items] = $this->orderFor('serial-return');
        self::rows('UPDATE ordrelinjer SET kred_linje_id = 77 WHERE ordre_id = $1', [$orderId]); // as a return of sold line 77 has it
        self::rows(
            "INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, -77, 0, 0, $2)",
            [$items[0], "SN'1239"]
        );

        $res = $this->deliver($orderId, 'webservice', 'quick');

        self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        self::rows('DELETE FROM serienr WHERE vare_id = $1', [$items[0]]);
    }

    /**
     * Return lines (-1 of a serial item) on a credit note (DK) and on an ordinary order (DO, alone or after a sold line),
     * with credited line NULL, 0, 77 or 79. In stock: unsold serial numbers of the item and of another item
     * (salgslinje_id 0), the item's serial numbers marked for return from lines 77 and 78, and the other item's from 77.
     * Only credited line 77 has exactly one serial number to take back.
     *
     * @return array<string, array{string, ?int, bool, bool}> art, credited line, after a sold line, delivers
     */
    public static function returnLines(): array
    {
        return [
            'credit note, no credited line'      => ['DK', null, false, false],
            'credit note, credited line 0'       => ['DK', 0, false, false],
            'credit note, credited line 77'      => ['DK', 77, false, true],
            'credit note, nothing marked on 79'  => ['DK', 79, false, false],
            'order, no credited line'            => ['DO', null, false, false],
            'order, credited line 0'             => ['DO', 0, false, false],
            'order, credited line 77'            => ['DO', 77, false, true],
            'order, nothing marked on 79'        => ['DO', 79, false, false],
            'mixed order, no credited line'      => ['DO', null, true, false],
            'mixed order, credited line 77'      => ['DO', 77, true, true],
        ];
    }

    /** Only the serial number marked from the credited line, of the line's item, is taken back; never unsold stock or another return's. */
    #[DataProvider('returnLines')]
    public function testAReturnTakesBackOnlyTheCreditedLinesSerialNumber(string $art, ?int $kredLinjeId, bool $mixed, bool $delivers): void
    {
        [$orderId, $itemId, $otherId] = $this->returnOrder($art, $kredLinjeId, $mixed);
        $text = 'Der er sat 1 til returnering men valgt 0 serienumre (pos nr: ' . ($mixed ? 2 : 1) . ')';

        $res = $this->deliver($orderId, 'webservice', 'quick');

        if ($delivers) {
            self::assertSame(['returned' => 'OK', 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        } else {
            self::assertSame(['returned' => $text, 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
            $page = $this->deliver($orderId, 'page', 'quick');
            self::assertTrue($page['exited']);
            self::assertStringContainsString("alert('$text')", $page['printed']);
            self::assertStringNotContainsString('Uforudset', $page['printed'], 'the page got a database error');
        }
        self::assertCount(5, self::rows('SELECT id FROM serienr WHERE vare_id IN ($1, $2)', [$itemId, $otherId]), 'serial numbers changed');
        self::rows('DELETE FROM serienr WHERE vare_id IN ($1, $2)', [$itemId, $otherId]);
    }

    /**
     * An order with a return line of -1 of a serial item, optionally after a sold line of a plain item.
     *
     * @return array{0: int, 1: int, 2: int} Order id, the item, the other item.
     */
    private function returnOrder(string $art, ?int $kredLinjeId, bool $mixed): array
    {
        $item = self::$fx->item(['salgspris' => 100]);
        $other = self::$fx->item(['salgspris' => 100]);
        self::rows("UPDATE varer SET serienr = 'on' WHERE id IN ($1, $2)", [$item['id'], $other['id']]);
        $lines = [['item' => $item, 'antal' => -1]];
        if ($mixed) {
            array_unshift($lines, ['item' => self::$fx->item(['salgspris' => 100]), 'antal' => 1]);
        }
        $order = self::$fx->order(self::$fx->debtor(), $lines, ['art' => $art]);
        self::rows(
            "UPDATE ordrelinjer SET serienr = 'on', kred_linje_id = $1 WHERE ordre_id = $2 AND vare_id = $3",
            [$kredLinjeId, $order['id'], $item['id']]
        );
        $stock = [
            [$item['id'], 0, 'UNSOLD-SAME'], [$other['id'], 0, 'UNSOLD-OTHER'],
            [$item['id'], -77, "SOLD'77"], [$item['id'], -78, 'SOLD78'], [$other['id'], -77, 'OTHER77'],
        ];
        foreach ($stock as [$vareId, $salgslinje, $sn]) {
            self::rows(
                "INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, $2, 0, 0, $3)",
                [$vareId, $salgslinje, $sn]
            );
        }
        return [$order['id'], $item['id'], $other['id']];
    }

    /**
     * Makes the order for one stop.
     *
     * @return array{0: int, 1: string, 2: list<int>} Order id, the item number in the stop's text, the items to check.
     */
    private function orderFor(string $case): array
    {
        $debtor = self::$fx->debtor();
        $item = self::$fx->item(['salgspris' => 100]);
        switch ($case) {
            case 'serial':
            case 'serial-return':
                self::rows("UPDATE varer SET serienr = 'on' WHERE id = $1", [$item['id']]);
                $order = self::$fx->order($debtor, [['item' => $item, 'antal' => $case === 'serial' ? 1 : -1]]);
                self::rows("UPDATE ordrelinjer SET serienr = 'on' WHERE ordre_id = $1", [$order['id']]);
                return [$order['id'], $item['varenr'], [$item['id']]];
            case 'variant':
                self::rows(
                    "INSERT INTO variant_varer (vare_id, variant_type, variant_beholdning, variant_stregkode, lager) VALUES ($1, 0, 0, $2, 1)",
                    [$item['id'], Fixtures::TAG . $item['id']]
                );
                $order = self::$fx->order($debtor, [['item' => $item, 'antal' => 1]]);
                return [$order['id'], $item['varenr'], [$item['id']]];
            case 'too-much':
                $order = self::$fx->order($debtor, [['item' => $item, 'antal' => 1]]);
                self::rows('UPDATE ordrelinjer SET leveres = 2 WHERE ordre_id = $1', [$order['id']]);
                return [$order['id'], $item['varenr'], [$item['id']]];
            case 'no-group':
                // The first line is delivered before levering() reaches the second; the caller's rollback undoes it.
                $noGroup = self::$fx->item(['salgspris' => 100]);
                self::rows('UPDATE varer SET gruppe = 0 WHERE id = $1', [$noGroup['id']]);
                $order = self::$fx->order($debtor, [['item' => $item, 'antal' => 1], ['item' => $noGroup, 'antal' => 1]]);
                return [$order['id'], $noGroup['varenr'], [$item['id'], $noGroup['id']]];
        }
        self::fail("unknown case $case");
    }

    /** @param list<int> $items */
    private function assertNothingDelivered(int $orderId, array $items): void
    {
        self::assertSame([], self::rows('SELECT id FROM batch_salg WHERE ordre_id = $1', [$orderId]), 'a delivery row is left');
        foreach ($items as $itemId) {
            self::assertEquals(100, (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$itemId])['beholdning'], "stock of item $itemId moved");
            self::assertSame([], self::rows('SELECT id FROM serienr WHERE vare_id = $1', [$itemId]), "serial numbers of item $itemId are left");
        }
    }

    /** @return array{returned: ?string, printed: string, exited: bool, writeFailed: bool} */
    private function deliver(int $orderId, string $mode, string $how): array
    {
        return $this->runChildJson('run_levering_stop.php', [$orderId, CharacterizationEnv::testDb(), $mode, $how]);
    }
}
