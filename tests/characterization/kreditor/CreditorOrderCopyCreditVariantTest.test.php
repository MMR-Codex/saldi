<?php
// tests/characterization/kreditor/CreditorOrderCopyCreditVariantTest.test.php
//
// SST-1193: «Kopiér», «Kreditér» and the back order on a purchase order keep the variant of the line.
//
// The three inserts in kreditor/ordre.php that make a line from an existing line left out variant_id. The new line
// still read «Farve:Rød», but it held no variant, so «Returnér» (kreditor/modtag.php) took the goods off the main item
// (lagerstatus row with variant 0, which went negative) and the variant kept its stock. A credited line also counted
// the receipts of every variant of the item, so two variants of one item each got the quantity of both.
//
// Each test drives kreditor/ordre.php in a child process (support/run_kreditor_ordre_page.php) and receives with
// kreditor/modtag.php (support/run_modtag_page.php), against its own tenant with made-up items, and reads the
// database back. A request fails the test on an SQL error, a fatal, or a PHP diagnostic in the code SST-1193 added.
//
// Requires the test PostgreSQL server - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1193 Created: credit and return of two variants of one item, copy, back order, a line without variant, and the source line lookup (another order, another item, no variant).
// 20261224 CL/MMR SST-1193 Codex round 1: a batch-tracked variant (receipt without variant_id in batch_kob), a second credit after a full return, and a credit after a partial return.
//                 The diagnostics check also covers the two inserts, whose form values are now cast or escaped.
// 20261224 CL/MMR SST-1193 Codex round 2: the back order line's position, for an ordinary position and for a «+» command in Pos.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class CreditorOrderCopyCreditVariantTest extends CharacterizationTestCase
{
    private static int $request = 0;

    /**
     * One request to kreditor/ordre.php; returns the page it rendered.
     *
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private static function page(array $get, array $post = []): string
    {
        $dir = sys_get_temp_dir() . '/chartest-sst1193-' . getmypid();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $n = ++self::$request;
        $requestFile = "$dir/request$n.json";
        $pageFile = "$dir/page$n.html";
        file_put_contents($requestFile, json_encode(['get' => $get, 'post' => $post]));
        $res = self::runChild('run_kreditor_ordre_page.php', [$requestFile, CharacterizationEnv::sessionId(), $pageFile]);
        self::assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page did not finish.\nstderr: {$res['stderr']}");
        $page = (string)file_get_contents($pageFile);
        $diagnostics = json_decode((string)file_get_contents("$pageFile.diagnostics.json"), true);
        self::assertIsArray($diagnostics, 'the runner wrote no diagnostics');
        foreach ([$requestFile, $pageFile, "$pageFile.diagnostics.json"] as $file) {
            self::assertTrue(unlink($file), "could not remove $file");
        }
        self::assertTrue(rmdir($dir), "could not remove $dir");

        $request = json_encode(['get' => $get, 'post' => array_keys($post)]);
        self::assertStringNotContainsString('db_select failed', $res['stderr'], "SQL error in $request");
        self::assertStringNotContainsString('db_modify failed', $res['stderr'], "SQL error in $request");
        $ticketLines = self::ticketLines();
        foreach ($diagnostics as $d) {
            $where = "{$d['message']} at {$d['file']}:{$d['line']} in $request";
            self::assertStringNotContainsString('Query failed', $d['message'], "SQL error: $where");
            self::assertNotContains($d['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], "fatal: $where");
            $file = realpath($d['file']) ?: $d['file'];
            self::assertFalse(isset($ticketLines[$file][$d['line']]), "diagnostic in the code SST-1193 added: $where");
        }
        return $page;
    }

    /** @var array<string, array<int, true>>|null */
    private static ?array $ticketLines = null;

    /**
     * The lines SST-1193 added: all of kreditor/orderIncludes/sourceLineVariant.php, and every line of
     * kreditor/ordre.php that uses a value SST-1193 reads, casts or escapes, including the two inserts.
     *
     * @return array<string, array<int, true>> realpath => line number => true
     */
    private static function ticketLines(): array
    {
        if (self::$ticketLines !== null) {
            return self::$ticketLines;
        }
        $root = CharacterizationEnv::repoRoot();
        $ordre = realpath($root . '/kreditor/ordre.php');
        $helper = realpath($root . '/kreditor/orderIncludes/sourceLineVariant.php');
        $result = [$ordre => [], $helper => []];
        foreach (explode("\n", (string)file_get_contents($ordre)) as $i => $text) {
            if (preg_match('/\$(variantId|variantColumn|variantValue|sourceOrderId|sourceLineId|lineItemId|lineQuantity|lineUnit|lineSerial|lineVatFree|lineProject|lineVatRate|lineWarehouse|linePosition)\b/', $text)) {
                $result[$ordre][$i + 1] = true;
            }
        }
        foreach (array_keys(explode("\n", (string)file_get_contents($helper))) as $i) {
            $result[$helper][$i + 1] = true;
        }
        return self::$ticketLines = $result;
    }

    /** The diagnostics check above only means something while it finds the code SST-1193 added. */
    public function test_the_diagnostics_check_finds_the_ticket_code(): void
    {
        $lines = array_values(self::ticketLines());
        $this->assertGreaterThanOrEqual(25, count($lines[0]), 'the SST-1193 code is no longer found in kreditor/ordre.php');
        $this->assertGreaterThan(20, count($lines[1]), 'kreditor/orderIncludes/sourceLineVariant.php is not found');
    }

    /**
     * A stock item with no stock, the variant group «Farve» and the variants «Rød» and «Blå».
     *
     * @return array{item: array, red: int, blue: int}
     */
    private static function itemWithVariants(string $tag): array
    {
        $item = self::$fx->item(['beskrivelse' => "Kuffert $tag", 'beholdning' => 0]);
        $group = self::one('INSERT INTO varianter (beskrivelse) VALUES ($1) RETURNING id', ['Farve']);
        $variants = ['item' => $item];
        foreach (['red' => 'Rød', 'blue' => 'Blå'] as $key => $value) {
            $type = self::one('INSERT INTO variant_typer (variant_id, beskrivelse) VALUES ($1, $2) RETURNING id', [$group['id'], $value]);
            $row = self::one(
                'INSERT INTO variant_varer (vare_id, variant_type, variant_stregkode, variant_beholdning) VALUES ($1, $2, $3, 0) RETURNING id',
                [$item['id'], $type['id'], strtoupper("VAR1193$tag$key")]
            );
            $variants[$key] = (int)$row['id'];
        }
        return $variants;
    }

    /**
     * An approved purchase order with one line per entry, each with its variant (0 = none), as a line picked with its
     * variant is stored.
     *
     * @param list<array{item: array, variant: int, antal: float, text: string}> $lines
     * @return array{id: int, lines: list<int>} order id and line ids in the given order
     */
    private static function approvedOrder(array $lines): array
    {
        $fxLines = [];
        foreach ($lines as $line) {
            $fxLines[] = ['item' => $line['item'], 'antal' => $line['antal'], 'pris' => 60.0, 'beskrivelse' => $line['text']];
        }
        $order = self::$fx->creditorOrder(self::$fx->creditor(), $fxLines, ['status' => 1]);
        $ids = [];
        foreach (self::rows('SELECT id FROM ordrelinjer WHERE ordre_id = $1 ORDER BY posnr', [$order['id']]) as $i => $row) {
            $ids[] = (int)$row['id'];
            if ($lines[$i]['variant']) {
                self::rows('UPDATE ordrelinjer SET variant_id = $1 WHERE id = $2', [(string)$lines[$i]['variant'], $row['id']]);
            }
        }
        return ['id' => $order['id'], 'lines' => $ids];
    }

    /** «Modtag» / «Returnér»: kreditor/modtag.php receives what each line's leveres says. */
    private static function receive(int $orderId, ?array $quantities = null): void
    {
        foreach (self::rows('SELECT id, antal FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0 ORDER BY posnr', [$orderId]) as $i => $row) {
            $qty = $quantities === null ? (float)$row['antal'] : (float)$quantities[$i];
            self::rows('UPDATE ordrelinjer SET leveres = $1 WHERE id = $2', [$qty, $row['id']]);
        }
        $res = self::runChild('run_modtag_page.php', [$orderId, CharacterizationEnv::sessionId()]);
        self::assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "modtag.php did not finish.\nstderr: {$res['stderr']}");
        self::assertStringNotContainsString('failed', $res['stderr'], 'modtag.php reported an SQL error');
    }

    /** Posts the order the way the ticket did before «Kreditér»: the status is set to posted in the database. */
    private static function markPosted(int $orderId): void
    {
        self::rows("UPDATE ordrer SET status = 3, fakturanr = '1193', fakturadate = CURRENT_DATE WHERE id = $1", [$orderId]);
    }

    /** Clicks a button (copy, credit) on the closed order page, as the browser posts the form. */
    private static function clickOnClosedOrder(int $orderId, string $button): void
    {
        $fields = PageForm::fields(self::page(['id' => (string)$orderId]), 'ordre');
        self::assertArrayHasKey('linje_id', array_flip(array_map(fn ($k) => preg_replace('/\[.*$/', '', $k), array_keys($fields))), 'the closed order form posts no line ids');
        self::page([], self::formPost($fields) + [$button => 'x']);
    }

    /**
     * PageForm gives «linje_id[1]» style names as keys; PHP reads them as arrays.
     *
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private static function formPost(array $fields): array
    {
        parse_str(http_build_query($fields), $post);
        return $post;
    }

    /** @return list<array{variant_id: ?string, antal: float, vare_id: int, kred_linje_id: ?string}> the item lines of an order, by position */
    private static function lines(int $orderId): array
    {
        $out = [];
        foreach (self::rows('SELECT variant_id, antal, vare_id, kred_linje_id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0 ORDER BY posnr, id', [$orderId]) as $r) {
            $out[] = ['variant_id' => $r['variant_id'], 'antal' => (float)$r['antal'], 'vare_id' => (int)$r['vare_id'], 'kred_linje_id' => $r['kred_linje_id']];
        }
        return $out;
    }

    private static function variantStock(int $variantId): float
    {
        return (float)self::one('SELECT variant_beholdning FROM variant_varer WHERE id = $1', [$variantId])['variant_beholdning'];
    }

    private static function itemStock(array $item): float
    {
        return (float)self::one('SELECT beholdning FROM varer WHERE id = $1', [$item['id']])['beholdning'];
    }

    /** The item's lagerstatus figure for one variant (0 = the main item without variant). */
    private static function stockRow(array $item, int $variantId): float
    {
        $r = self::one('SELECT COALESCE(SUM(beholdning), 0) AS b FROM lagerstatus WHERE vare_id = $1 AND COALESCE(variant_id, 0) = $2', [$item['id'], $variantId]);
        return (float)$r['b'];
    }

    private static function newOrderFrom(int $sourceId, string $art): int
    {
        if ($art === 'KK') {
            $row = self::one("SELECT id FROM ordrer WHERE kred_ord_id = $1 AND art = 'KK' ORDER BY id DESC LIMIT 1", [$sourceId]);
        } else {
            $source = self::one('SELECT ordrenr, konto_id FROM ordrer WHERE id = $1', [$sourceId]);
            $row = self::one("SELECT id FROM ordrer WHERE konto_id = $1 AND art = 'KO' AND id > $2 ORDER BY id DESC LIMIT 1", [$source['konto_id'], $sourceId]);
        }
        self::assertNotNull($row, "no new $art order was made from order $sourceId");
        return (int)$row['id'];
    }

    /** The ticket: receive 5 red and 3 blue, credit the order and return the goods; every figure goes back to 0. */
    public function test_a_credit_note_keeps_each_variant_and_the_return_takes_it_off_that_variant(): void
    {
        $v = self::itemWithVariants('A');
        $order = self::approvedOrder([
            ['item' => $v['item'], 'variant' => $v['red'], 'antal' => 5, 'text' => 'Kuffert A, Farve:Rød'],
            ['item' => $v['item'], 'variant' => $v['blue'], 'antal' => 3, 'text' => 'Kuffert A, Farve:Blå'],
        ]);
        self::receive($order['id']);
        $this->assertSame(5.0, self::variantStock($v['red']));
        $this->assertSame(3.0, self::variantStock($v['blue']));
        $this->assertSame(8.0, self::itemStock($v['item']));
        self::markPosted($order['id']);

        self::clickOnClosedOrder($order['id'], 'credit');

        $credit = self::newOrderFrom($order['id'], 'KK');
        $lines = self::lines($credit);
        $this->assertCount(2, $lines);
        $this->assertSame((string)$v['red'], $lines[0]['variant_id'], 'the red credit line lost its variant');
        $this->assertSame((string)$v['blue'], $lines[1]['variant_id'], 'the blue credit line lost its variant');
        $this->assertSame(-5.0, $lines[0]['antal'], 'the red line credits only the red receipts');
        $this->assertSame(-3.0, $lines[1]['antal'], 'the blue line credits only the blue receipts');
        $this->assertSame((string)$order['lines'][0], $lines[0]['kred_linje_id']);
        $this->assertSame((string)$order['lines'][1], $lines[1]['kred_linje_id']);

        self::rows('UPDATE ordrer SET status = 1 WHERE id = $1', [$credit]);
        self::receive($credit);

        $this->assertSame(0.0, self::variantStock($v['red']), 'the red return is taken off the red variant');
        $this->assertSame(0.0, self::variantStock($v['blue']), 'the blue return is taken off the blue variant');
        $this->assertSame(0.0, self::itemStock($v['item']));
        $this->assertSame(0.0, self::stockRow($v['item'], $v['red']));
        $this->assertSame(0.0, self::stockRow($v['item'], $v['blue']));
        $this->assertSame(0.0, self::stockRow($v['item'], 0), 'the main item row without variant is not touched');
    }

    /** «Kopiér» makes a new purchase order whose lines keep their variants. */
    public function test_copy_keeps_the_variant(): void
    {
        $v = self::itemWithVariants('B');
        $order = self::approvedOrder([
            ['item' => $v['item'], 'variant' => $v['red'], 'antal' => 2, 'text' => 'Kuffert B, Farve:Rød'],
            ['item' => $v['item'], 'variant' => $v['blue'], 'antal' => 4, 'text' => 'Kuffert B, Farve:Blå'],
        ]);
        self::receive($order['id']);
        self::markPosted($order['id']);

        self::clickOnClosedOrder($order['id'], 'copy');

        $copy = self::newOrderFrom($order['id'], 'KO');
        $lines = self::lines($copy);
        $this->assertCount(2, $lines);
        $this->assertSame((string)$v['red'], $lines[0]['variant_id']);
        $this->assertSame((string)$v['blue'], $lines[1]['variant_id']);
        $this->assertSame(2.0, $lines[0]['antal']);
        $this->assertSame(4.0, $lines[1]['antal']);
    }

    /** A line without variant is copied and credited as before: no variant, and the credit counts the item's receipts. */
    public function test_a_line_without_variant_is_credited_as_before(): void
    {
        $item = self::$fx->item(['beholdning' => 0]);
        $order = self::approvedOrder([['item' => $item, 'variant' => 0, 'antal' => 6, 'text' => 'Uden variant']]);
        self::receive($order['id']);
        self::markPosted($order['id']);

        self::clickOnClosedOrder($order['id'], 'credit');

        $credit = self::newOrderFrom($order['id'], 'KK');
        $lines = self::lines($credit);
        $this->assertCount(1, $lines);
        $this->assertNull($lines[0]['variant_id'], 'a line without variant gets no variant_id, as before');
        $this->assertSame(-6.0, $lines[0]['antal']);

        self::rows('UPDATE ordrer SET status = 1 WHERE id = $1', [$credit]);
        self::receive($credit);
        $this->assertSame(0.0, self::itemStock($item));
        $this->assertSame(0.0, self::stockRow($item, 0));
    }

    /**
     * The back order: an approved order saved with «Godkend» after a partial receipt splits the missing quantity off
     * to a new order (kreditor/ordre.php, `$godkend == 'on' && $status == 2`). The new line keeps the variant and
     * the position of its source line. The second line is received in full, which is what leaves the status at 2
     * for the split.
     *
     * @param string|null $position what the user types in Pos. of the red line, or null to keep what the form shows
     * @return array{source: array, rest: array} the red source line and the back order line (posnr, antal, variant_id)
     */
    private function backOrder(string $tag, ?string $position): array
    {
        $v = self::itemWithVariants($tag);
        $order = self::approvedOrder([
            ['item' => $v['item'], 'variant' => $v['red'], 'antal' => 5, 'text' => "Kuffert $tag, Farve:Rød"],
            ['item' => $v['item'], 'variant' => $v['blue'], 'antal' => 2, 'text' => "Kuffert $tag, Farve:Blå"],
        ]);
        self::rows('UPDATE ordrelinjer SET posnr = posnr * 100 WHERE ordre_id = $1', [$order['id']]);
        self::receive($order['id'], [3, 2]);

        $fields = PageForm::fields(self::page(['id' => (string)$order['id']]), 'ordre');
        $post = self::formPost($fields);
        if ($position !== null) {
            $post['posn1'] = $position;
        }
        $post['godkend'] = 'on';
        $post['save'] = 'x';
        self::page([], $post);

        $rest = self::one("SELECT id FROM ordrer WHERE art = 'KO' AND id > $1 AND ordrenr = (SELECT ordrenr FROM ordrer WHERE id = $1) ORDER BY id DESC LIMIT 1", [$order['id']]);
        $this->assertNotNull($rest, 'no back order was made');
        $restLines = self::rows('SELECT posnr, antal, variant_id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0', [$rest['id']]);
        $this->assertCount(1, $restLines, 'only the red line has a missing quantity');
        $source = self::one('SELECT posnr, antal, variant_id FROM ordrelinjer WHERE id = $1', [$order['lines'][0]]);
        $this->assertSame((string)$v['red'], $restLines[0]['variant_id'], 'the back order line lost its variant');
        $this->assertSame(2.0, (float)$restLines[0]['antal']);
        $this->assertSame(3.0, (float)$source['antal'], 'the source line keeps what was received');
        return ['source' => $source, 'rest' => $restLines[0]];
    }

    public function test_the_back_order_keeps_the_variant(): void
    {
        $r = $this->backOrder('C', null);
        $this->assertSame('100', $r['source']['posnr']);
        $this->assertSame('100', $r['rest']['posnr'], 'the back order line takes the source line position');
    }

    /** An ordinary position typed with the save (2 → posnr 200) goes to both lines. */
    public function test_the_back_order_takes_a_typed_position(): void
    {
        $r = $this->backOrder('H', '2');
        $this->assertSame('200', $r['source']['posnr']);
        $this->assertSame('200', $r['rest']['posnr']);
    }

    /** A «+» command in Pos. is no position: both lines keep the stored position (the insert used to get the text). */
    public function test_the_back_order_ignores_a_plus_command_in_the_position(): void
    {
        $r = $this->backOrder('I', "1+1'");
        $this->assertSame('100', $r['source']['posnr']);
        $this->assertSame('100', $r['rest']['posnr']);
    }

    /** Puts the item in a copy of its item group with batch control (box9 on), as ReceiptDeliveredQuantityTest does. */
    private static function makeBatchTracked(array $item): void
    {
        $group = self::one("SELECT * FROM grupper WHERE art = 'VG' AND fiscal_year = $1 AND kodenr = $2", [self::$regnaar, (string)$item['gruppe']]);
        $batchGroup = (string)(9100 + (int)$item['gruppe']);
        if (!self::one("SELECT id FROM grupper WHERE art = 'VG' AND fiscal_year = $1 AND kodenr = $2", [self::$regnaar, $batchGroup])) {
            unset($group['id']);
            $group['kodenr'] = $batchGroup;
            $group['beskrivelse'] = 'SST-1193 batchstyret';
            $group['box9'] = 'on';
            $columns = array_keys($group);
            $placeholders = array_map(fn ($n) => '$' . $n, range(1, count($columns)));
            self::rows('INSERT INTO grupper (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')', array_values($group));
        }
        self::rows('UPDATE varer SET gruppe = $1 WHERE id = $2', [(int)$batchGroup, $item['id']]);
    }

    /** Red 5 and blue 3 received, the order posted, credited and the whole credit note returned. */
    private static function creditedAndReturned(string $tag): array
    {
        $v = self::itemWithVariants($tag);
        $order = self::approvedOrder([
            ['item' => $v['item'], 'variant' => $v['red'], 'antal' => 5, 'text' => "Kuffert $tag, Farve:Rød"],
            ['item' => $v['item'], 'variant' => $v['blue'], 'antal' => 3, 'text' => "Kuffert $tag, Farve:Blå"],
        ]);
        self::receive($order['id']);
        self::markPosted($order['id']);
        self::clickOnClosedOrder($order['id'], 'credit');
        $credit = self::newOrderFrom($order['id'], 'KK');
        self::rows('UPDATE ordrer SET status = 1 WHERE id = $1', [$credit]);
        return ['v' => $v, 'order' => $order, 'credit' => $credit];
    }

    /**
     * Batch control (box9): kreditor/modtag.php receives through reservation(), whose batch_kob row has no variant_id.
     * The credit line still gets the receipt of its own source line, and the return takes it off the variant.
     */
    public function test_a_batch_tracked_variant_is_credited_and_returned(): void
    {
        $v = self::itemWithVariants('E');
        self::makeBatchTracked($v['item']);
        $order = self::approvedOrder([['item' => $v['item'], 'variant' => $v['red'], 'antal' => 5, 'text' => 'Kuffert E, Farve:Rød']]);
        self::rows("UPDATE ordrelinjer SET batch_batch_no = 'LOT-1193', batch_due_date = CURRENT_DATE + 365 WHERE ordre_id = $1", [$order['id']]);
        self::receive($order['id']);
        $this->assertSame(5.0, self::variantStock($v['red']));
        $receipt = self::one('SELECT variant_id, rest FROM batch_kob WHERE linje_id = $1', [$order['lines'][0]]);
        $this->assertNotNull($receipt, 'the batch receipt was written');
        $this->assertSame(5.0, (float)$receipt['rest']);
        self::markPosted($order['id']);

        self::clickOnClosedOrder($order['id'], 'credit');

        $credit = self::newOrderFrom($order['id'], 'KK');
        $lines = self::lines($credit);
        $this->assertCount(1, $lines);
        $this->assertSame((string)$v['red'], $lines[0]['variant_id']);
        $this->assertSame(-5.0, $lines[0]['antal'], 'the batch receipt of the source line is credited');

        self::rows('UPDATE ordrer SET status = 1 WHERE id = $1', [$credit]);
        self::rows("UPDATE ordrelinjer SET batch_batch_no = 'LOT-1193', batch_due_date = CURRENT_DATE + 365 WHERE ordre_id = $1", [$credit]);
        self::receive($credit);
        $this->assertSame(0.0, self::variantStock($v['red']), 'the batch return is taken off the red variant');
        $this->assertSame(0.0, self::itemStock($v['item']));
        $this->assertSame(0.0, self::stockRow($v['item'], 0), 'the main item row without variant is not touched');
    }

    /** After a full return, crediting the order again gives no positive (debit) line for any variant. */
    public function test_a_second_credit_after_a_full_return_credits_nothing(): void
    {
        $c = self::creditedAndReturned('F');
        self::receive($c['credit']);
        $this->assertSame(0.0, self::variantStock($c['v']['red']));
        $this->assertSame(0.0, self::variantStock($c['v']['blue']));

        self::clickOnClosedOrder($c['order']['id'], 'credit');

        $again = self::newOrderFrom($c['order']['id'], 'KK');
        $this->assertNotSame($c['credit'], $again);
        foreach (self::lines($again) as $line) {
            $this->assertSame(0.0, $line['antal'], 'a returned variant is not credited again, and never charged');
        }
    }

    /**
     * Only 2 of the 5 red are returned on the first credit note (blue not at all); a second credit never gives a
     * positive line. (What is left to credit after a partial return depends on the return allocation in
     * kreditor/modtag.php, which spreads a return over other receipts of the item; that is outside SST-1193.)
     */
    public function test_a_credit_after_a_partial_return_is_never_positive(): void
    {
        $c = self::creditedAndReturned('G');
        self::receive($c['credit'], [-2, 0]);
        $this->assertSame(3.0, self::variantStock($c['v']['red']));
        $this->assertSame(3.0, self::variantStock($c['v']['blue']));

        self::clickOnClosedOrder($c['order']['id'], 'credit');

        $again = self::newOrderFrom($c['order']['id'], 'KK');
        $lines = self::lines($again);
        $this->assertCount(2, $lines);
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(0.0, $line['antal'], 'a credit line is never a debit');
            $this->assertGreaterThanOrEqual(-3.0, $line['antal'], 'no more than is left of a variant is credited');
        }
        $this->assertSame((string)$c['v']['red'], $lines[0]['variant_id']);
        $this->assertSame((string)$c['v']['blue'], $lines[1]['variant_id']);
    }

    /** The source line lookup gives a variant only for a line of the given order that still holds the given item. */
    public function test_the_source_line_lookup_checks_order_and_item(): void
    {
        $v = self::itemWithVariants('D');
        $other = self::$fx->item();
        $order = self::approvedOrder([
            ['item' => $v['item'], 'variant' => $v['red'], 'antal' => 1, 'text' => 'Rød'],
            ['item' => $v['item'], 'variant' => 0, 'antal' => 1, 'text' => 'Ingen'],
        ]);
        $another = self::approvedOrder([['item' => $other, 'variant' => 0, 'antal' => 1, 'text' => 'x']]);
        self::rows("UPDATE ordrelinjer SET variant_id = '' WHERE id = $1", [$order['lines'][1]]);

        $out = $this->runChildJson('run_source_line_variant.php', [json_encode([
            'match' => [$order['lines'][0], $order['id'], $v['item']['id']],
            'other order' => [$order['lines'][0], $another['id'], $v['item']['id']],
            'other item' => [$order['lines'][0], $order['id'], $other['id']],
            'empty text' => [$order['lines'][1], $order['id'], $v['item']['id']],
            'no line' => [0, $order['id'], $v['item']['id']],
            'text ids' => [(string)$order['lines'][0], (string)$order['id'], (string)$v['item']['id']],
        ]), CharacterizationEnv::testDb()]);

        $this->assertSame([
            'match' => $v['red'],
            'other order' => 0,
            'other item' => 0,
            'empty text' => 0,
            'no line' => 0,
            'text ids' => $v['red'],
        ], $out);
    }
}
