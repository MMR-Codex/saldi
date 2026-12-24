<?php
// tests/characterization/kreditor/CreditNoteReturnCheckTest.test.php
//
// SST-1234: the check a credit note to a supplier (KK) makes before a line can be returned.
//
// When a credit note is saved, kreditor/ordre.php checks each line: «Du kan ikke returnere X når der er købt Y på ordre
// nr: N» (or «... tilbage fra ordre nr» with batch control) and, when negative stock is not allowed, «Du kan ikke
// returnere X når lagerbeholdningen er Y». The first check added up the receipts of every variant of the item and only
// fired for receipts on warehouse 0, which kreditor/modtag.php never writes (a line without warehouse gets 1). The second
// read the stock of the whole item. So a credit note could return 7 red when 5 red and 3 blue were bought, and the red
// variant went to -2.
//
// Each test drives kreditor/ordre.php in a child process (support/run_kreditor_ordre_page.php) and receives with
// kreditor/modtag.php (support/run_modtag_page.php), against its own tenant with made-up items, and reads the alerts
// the save prints. A request fails the test on an SQL error, a fatal, or a PHP diagnostic in the code SST-1234 added.
//
// Requires the test PostgreSQL server - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1234 Created: a variant line checked against its own variant's receipts and stock, batch control with receipts that have no variant_id, and an item without variants received on warehouse 1.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class CreditNoteReturnCheckTest extends CharacterizationTestCase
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
        $dir = sys_get_temp_dir() . '/chartest-sst1234-' . getmypid();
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
            self::assertFalse(isset($ticketLines[$file][$d['line']]), "diagnostic in the code SST-1234 added: $where");
        }
        return $page;
    }

    /** @var array<string, array<int, true>>|null */
    private static ?array $ticketLines = null;

    /**
     * The lines of kreditor/ordre.php that use a value the SST-1234 check reads.
     *
     * @return array<string, array<int, true>> realpath => line number => true
     */
    private static function ticketLines(): array
    {
        if (self::$ticketLines !== null) {
            return self::$ticketLines;
        }
        $ordre = realpath(CharacterizationEnv::repoRoot() . '/kreditor/ordre.php');
        $result = [$ordre => []];
        foreach (explode("\n", (string)file_get_contents($ordre)) as $i => $text) {
            if (preg_match('/\$(returnItemId|returnOrderId|returnVariantId|returnStock)\b/', $text)) {
                $result[$ordre][$i + 1] = true;
            }
        }
        return self::$ticketLines = $result;
    }

    /** The diagnostics check above only means something while it finds the code SST-1234 added. */
    public function test_the_diagnostics_check_finds_the_ticket_code(): void
    {
        $lines = array_values(self::ticketLines());
        $this->assertGreaterThanOrEqual(8, count($lines[0]), 'the SST-1234 code is no longer found in kreditor/ordre.php');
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
                [$item['id'], $type['id'], strtoupper("VAR1234$tag$key")]
            );
            $variants[$key] = (int)$row['id'];
        }
        return $variants;
    }

    /** Puts the item in a copy of its item group with batch control (box9 on), as ReceiptDeliveredQuantityTest does. */
    private static function makeBatchTracked(array $item): void
    {
        $group = self::one("SELECT * FROM grupper WHERE art = 'VG' AND fiscal_year = $1 AND kodenr = $2", [self::$regnaar, (string)$item['gruppe']]);
        $batchGroup = (string)(9200 + (int)$item['gruppe']);
        if (!self::one("SELECT id FROM grupper WHERE art = 'VG' AND fiscal_year = $1 AND kodenr = $2", [self::$regnaar, $batchGroup])) {
            unset($group['id']);
            $group['kodenr'] = $batchGroup;
            $group['beskrivelse'] = 'SST-1234 batchstyret';
            $group['box9'] = 'on';
            $columns = array_keys($group);
            $placeholders = array_map(fn ($n) => '$' . $n, range(1, count($columns)));
            self::rows('INSERT INTO grupper (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')', array_values($group));
        }
        self::rows('UPDATE varer SET gruppe = $1 WHERE id = $2', [(int)$batchGroup, $item['id']]);
    }

    /**
     * An approved purchase order with one line per entry, each with its variant (0 = none), as a line picked with its
     * variant is stored.
     *
     * @param list<array{item: array, variant: int, antal: float, text: string}> $lines
     * @return int the order id
     */
    private static function approvedOrder(array $lines): int
    {
        $fxLines = [];
        foreach ($lines as $line) {
            $fxLines[] = ['item' => $line['item'], 'antal' => $line['antal'], 'pris' => 60.0, 'beskrivelse' => $line['text']];
        }
        $order = self::$fx->creditorOrder(self::$fx->creditor(), $fxLines, ['status' => 1]);
        foreach (self::rows('SELECT id FROM ordrelinjer WHERE ordre_id = $1 ORDER BY posnr', [$order['id']]) as $i => $row) {
            if ($lines[$i]['variant']) {
                self::rows('UPDATE ordrelinjer SET variant_id = $1 WHERE id = $2', [(string)$lines[$i]['variant'], $row['id']]);
            }
        }
        return (int)$order['id'];
    }

    /** «Modtag»: kreditor/modtag.php receives every line of the order. */
    private static function receive(int $orderId): void
    {
        self::rows('UPDATE ordrelinjer SET leveres = antal WHERE ordre_id = $1 AND vare_id > 0', [$orderId]);
        $res = self::runChild('run_modtag_page.php', [$orderId, CharacterizationEnv::sessionId()]);
        self::assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "modtag.php did not finish.\nstderr: {$res['stderr']}");
        self::assertStringNotContainsString('failed', $res['stderr'], 'modtag.php reported an SQL error');
    }

    /**
     * The order is posted (status set in the database, as SST-1193's test does), «Kreditér» is clicked on the closed
     * page's own form, and the credit note is set to approved.
     *
     * @return int the credit note's id
     */
    private static function creditNoteFor(int $orderId): int
    {
        self::rows("UPDATE ordrer SET status = 3, fakturanr = '1234', fakturadate = CURRENT_DATE WHERE id = $1", [$orderId]);
        $fields = PageForm::fields(self::page(['id' => (string)$orderId]), 'ordre');
        self::page([], self::formPost($fields) + ['credit' => 'x']);
        $row = self::one("SELECT id FROM ordrer WHERE kred_ord_id = $1 AND art = 'KK' ORDER BY id DESC LIMIT 1", [$orderId]);
        self::assertNotNull($row, "no credit note was made from order $orderId");
        self::rows('UPDATE ordrer SET status = 1 WHERE id = $1', [$row['id']]);
        return (int)$row['id'];
    }

    /**
     * Types the quantities to return on the credit note's lines (line 1, 2, ... in the form) and clicks Gem.
     *
     * @param list<int> $quantities
     * @return list<string> the alerts the save printed
     */
    private static function saveReturn(int $creditId, array $quantities): array
    {
        $fields = PageForm::fields(self::page(['id' => (string)$creditId]), 'ordre');
        foreach ($quantities as $i => $quantity) {
            $n = $i + 1;
            self::assertArrayHasKey("anta$n", $fields, "the credit note form has no line $n");
            $fields["anta$n"] = (string)$quantity;
            $fields["leve$n"] = (string)$quantity;
        }
        $html = self::page([], self::formPost($fields) + ['save' => 'Gem']);
        preg_match_all("/alert\\('([^']*)'\\)/", $html, $m);
        return array_map(fn ($a) => html_entity_decode($a, ENT_QUOTES, 'UTF-8'), $m[1]);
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

    private static function orderNo(int $orderId): string
    {
        return (string)self::one('SELECT ordrenr FROM ordrer WHERE id = $1', [$orderId])['ordrenr'];
    }

    /** @return array{v: array, order: int, credit: int} red 5 and blue 3 of one item bought, received and credited */
    private static function creditedVariants(string $tag, bool $batch = false): array
    {
        $v = self::itemWithVariants($tag);
        if ($batch) {
            self::makeBatchTracked($v['item']);
        }
        $order = self::approvedOrder([
            ['item' => $v['item'], 'variant' => $v['red'], 'antal' => 5, 'text' => "Kuffert $tag, Farve:Rød"],
            ['item' => $v['item'], 'variant' => $v['blue'], 'antal' => 3, 'text' => "Kuffert $tag, Farve:Blå"],
        ]);
        if ($batch) {
            self::rows("UPDATE ordrelinjer SET batch_batch_no = 'LOT-1234', batch_due_date = CURRENT_DATE + 365 WHERE ordre_id = $1", [$order]);
        }
        self::receive($order);
        $credit = self::creditNoteFor($order);
        if ($batch) {
            self::rows("UPDATE ordrelinjer SET batch_batch_no = 'LOT-1234', batch_due_date = CURRENT_DATE + 365 WHERE ordre_id = $1", [$credit]);
        }
        $lines = self::rows('SELECT variant_id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0 ORDER BY posnr, id', [$credit]);
        self::assertSame([(string)$v['red'], (string)$v['blue']], array_column($lines, 'variant_id'), 'Kreditér keeps the variants (SST-1193)');
        return ['v' => $v, 'order' => $order, 'credit' => $credit];
    }

    /** The ticket: 5 red and 3 blue bought; returning 7 red is refused, though 8 of the item were bought. */
    public function test_a_variant_line_cannot_return_more_than_was_bought_of_that_variant(): void
    {
        $c = self::creditedVariants('A');
        $varenr = $c['v']['item']['varenr'];

        $alerts = self::saveReturn($c['credit'], [7, 3]);

        $orderNo = self::orderNo($c['order']);
        $this->assertSame(["Du kan ikke returnere 7 når der er købt 5 på ordre nr: $orderNo! (Varenr: $varenr)"], $alerts);
    }

    /** What was bought of each variant can be returned without a warning. */
    public function test_variants_within_what_was_bought_save_without_a_warning(): void
    {
        $c = self::creditedVariants('B');

        $this->assertSame([], self::saveReturn($c['credit'], [5, 3]));
    }

    /** The stock check (negative stock not allowed) reads the variant's stock, not the whole item's. */
    public function test_a_variant_line_is_checked_against_the_variant_stock(): void
    {
        $c = self::creditedVariants('C');
        // 3 red have been sold since: red 2 left, the item 5.
        self::rows('UPDATE variant_varer SET variant_beholdning = 2 WHERE id = $1', [$c['v']['red']]);
        self::rows('UPDATE varer SET beholdning = 5 WHERE id = $1', [$c['v']['item']['id']]);
        $varenr = $c['v']['item']['varenr'];

        $alerts = self::saveReturn($c['credit'], [4, 3]);

        $this->assertCount(1, $alerts, 'only the red line is refused: ' . json_encode($alerts, JSON_UNESCAPED_UNICODE));
        $this->assertMatchesRegularExpression('/^Du kan ikke returnere 4 når lagerbeholdningen er 2(\.0+)?! \(Varenr: ' . preg_quote($varenr, '/') . '\)$/u', $alerts[0]);
    }

    /**
     * Batch control: kreditor/modtag.php receives through reservation(), whose batch_kob row has no variant_id. The
     * variant's receipts are still found, so its own quantity can be returned, and more than that cannot.
     */
    public function test_a_batch_tracked_variant_is_checked_against_its_own_receipts(): void
    {
        $c = self::creditedVariants('D', true);
        $variantIds = array_column(self::rows('SELECT variant_id FROM batch_kob WHERE ordre_id = $1', [$c['order']]), 'variant_id');
        $this->assertCount(2, $variantIds);
        $this->assertSame([], array_filter($variantIds, fn ($id) => (int)$id > 0), 'the batch receipts hold no variant');
        $varenr = $c['v']['item']['varenr'];
        $orderNo = self::orderNo($c['order']);

        $this->assertSame([], self::saveReturn($c['credit'], [5, 3]), 'each variant can return what was received of it');
        $this->assertSame(
            ["Du kan ikke returnere 6 når der er 5 tilbage fra ordre nr: $orderNo! (Varenr: $varenr)"],
            self::saveReturn($c['credit'], [6, 3])
        );
    }

    /** An item without variants, received with «Modtag» (warehouse 1): returning more than was bought is refused. */
    public function test_an_item_without_variants_cannot_return_more_than_was_bought(): void
    {
        $item = self::$fx->item(['beskrivelse' => 'Taske F', 'beholdning' => 0]);
        $order = self::approvedOrder([['item' => $item, 'variant' => 0, 'antal' => 8, 'text' => 'Taske F']]);
        self::receive($order);
        $this->assertSame(['1'], array_column(self::rows('SELECT lager FROM batch_kob WHERE ordre_id = $1', [$order]), 'lager'), 'the receipt is on warehouse 1');
        $credit = self::creditNoteFor($order);
        $orderNo = self::orderNo($order);

        $this->assertSame(["Du kan ikke returnere 9 når der er købt 8 på ordre nr: $orderNo! (Varenr: {$item['varenr']})"], self::saveReturn($credit, [9]));
        $this->assertSame([], self::saveReturn($credit, [8]), 'what was bought can be returned');
    }
}
