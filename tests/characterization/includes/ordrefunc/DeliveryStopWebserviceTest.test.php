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
// 20261224 CL/MMR SST-1239 A return line (credit note or ordinary order) takes back only its credited line's own mark, else none (Codex rounds 2-5).
//                 A returned serial number with an apostrophe is the return stop, not an SQL error; one with a backslash is taken back as before (Codex rounds 6-7).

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

    /**
     * A returned serial number with an apostrophe went into the copy insert as stored, which failed with an SQL error
     * on the page and on the API. It is the return stop now; such a return did not post before either.
     */
    public function testAReturnedSerialNumberWithAnApostropheIsAStopNotAnSqlError(): void
    {
        [$orderId, , $items] = $this->orderFor('serial-return');
        self::rows('UPDATE ordrelinjer SET kred_linje_id = 77 WHERE ordre_id = $1', [$orderId]); // as a return of sold line 77 has it
        self::rows(
            "INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, -77, 0, 0, $2)",
            [$items[0], "SN'1239"]
        );

        $text = 'Der er sat 1 til returnering men valgt 0 serienumre (pos nr: 1)';

        $res = $this->deliver($orderId, 'webservice', 'quick');

        self::assertSame(['returned' => $text, 'printed' => '', 'exited' => false, 'writeFailed' => false], $res);
        $page = $this->deliver($orderId, 'page', 'quick');
        self::assertStringContainsString("alert('$text')", $page['printed']);
        self::assertStringNotContainsString('Uforudset', $page['printed'], 'the page got a database error');
        self::assertSame([['serienr' => "SN'1239"]], self::rows('SELECT serienr FROM serienr WHERE vare_id = $1', [$items[0]]));
        self::rows('DELETE FROM serienr WHERE vare_id = $1', [$items[0]]);
    }

    /**
     * Return lines (-1 of a serial item) on a credit note (DK) and on an ordinary order (DO, alone or after a sold line),
     * with credited line NULL, 0 or 77, and the serial numbers marked for return (salgslinje_id -<sold line>) of the
     * item or of another item. Unsold serial numbers of both items (salgslinje_id 0) are always in stock.
     * Only a line whose credited line has exactly its own mark takes a serial number back (one with an apostrophe,
     * whose copy insert always failed, stays a stop; a backslash is taken back as before).
     *
     * @return array<string, array{string, ?int, bool, list<array{string, int, string}>, bool}> art, credited line, after a sold line, marks, delivers
     */
    public static function returnLines(): array
    {
        $own = ['item', -77, 'SOLD77'];
        $otherSale = ['item', -78, "SOLD'78"];
        $otherSalePlain = ['item', -78, 'SOLD78'];
        $otherItem = ['other', -77, 'OTHER77'];
        return [
            'credit note, no credited line'                  => ['DK', null, false, [$own, $otherSale], false],
            'credit note, credited line 0'                   => ['DK', 0, false, [$own, $otherSale], false],
            'credit note, credited line 77'                  => ['DK', 77, false, [$own], true],
            'credit note, 77 also marked on another item'    => ['DK', 77, false, [$own, $otherItem], false],
            'order, no credited line'                        => ['DO', null, false, [$own, $otherSale], false],
            'order, credited line 0'                         => ['DO', 0, false, [$own, $otherSale], false],
            'order, credited line 77'                        => ['DO', 77, false, [$own], true],
            'order, 77 but only another sale marked'         => ['DO', 77, false, [$otherSale], false],
            'order, 77 but only another sale marked, plain'  => ['DO', 77, false, [$otherSalePlain], false],
            'order, 77 and another sale marked'              => ['DO', 77, false, [$own, $otherSale], false],
            'order, 77 own mark with a backslash'            => ['DO', 77, false, [['item', -77, 'SOLD\\77']], true],
            'credit note, 77 own mark with a backslash'      => ['DK', 77, false, [['item', -77, 'SOLD\\77']], true],
            'mixed order, no credited line'                  => ['DO', null, true, [$own, $otherSale], false],
            'mixed order, credited line 77'                  => ['DO', 77, true, [$own], true],
        ];
    }

    /** A return line takes back only its credited line's own mark; without one, or with another sale's or item's in the way, none. */
    #[DataProvider('returnLines')]
    public function testAReturnTakesBackOnlyTheCreditedLinesSerialNumber(string $art, ?int $kredLinjeId, bool $mixed, array $marks, bool $delivers): void
    {
        [$orderId, $itemId, $otherId] = $this->returnOrder($art, $kredLinjeId, $mixed, $marks);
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
        self::assertCount(2 + count($marks), self::rows('SELECT id FROM serienr WHERE vare_id IN ($1, $2)', [$itemId, $otherId]), 'serial numbers changed');
        self::rows('DELETE FROM serienr WHERE vare_id IN ($1, $2)', [$itemId, $otherId]);
    }

    /**
     * An order with a return line of -1 of a serial item, optionally after a sold line of a plain item.
     *
     * @param list<array{string, int, string}> $marks Marked serial numbers: 'item' or 'other', salgslinje_id, serial number.
     * @return array{0: int, 1: int, 2: int} Order id, the item, the other item.
     */
    private function returnOrder(string $art, ?int $kredLinjeId, bool $mixed, array $marks): array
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
        $stock = [['item', 0, 'UNSOLD-SAME'], ['other', 0, 'UNSOLD-OTHER']];
        foreach (array_merge($stock, $marks) as [$who, $salgslinje, $sn]) {
            self::rows(
                "INSERT INTO serienr (vare_id, kobslinje_id, salgslinje_id, batch_kob_id, batch_salg_id, serienr) VALUES ($1, 0, $2, 0, 0, $3)",
                [$who === 'item' ? $item['id'] : $other['id'], $salgslinje, $sn]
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
