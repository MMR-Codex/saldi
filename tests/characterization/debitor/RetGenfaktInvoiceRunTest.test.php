<?php
// tests/characterization/debitor/RetGenfaktInvoiceRunTest.test.php
//
// «Ret abonnementsordrer» (debitor/ret_genfakt.php): Fakturer invoices the listed orders one at a time and then hands
// the orders to mail or print to debitor/formularprint.php. An OIOUBL invoice is sent to ebConnect by FTP and checked
// by downloading it again (SST-1052).
//
// An order that failed stopped the run in the middle (SST-1079): when the send of an OIOUBL invoice could not be
// confirmed, or when posting refused an order, the page showed an alert and exited. The orders after it were not
// invoiced, and the orders already invoiced in the run never reached formularprint.php, so their mails and prints were
// lost without a word. Now the run carries on, the invoiced orders are handed over, and one message lists what failed.
//
// The FTP server is a fake ncftp in a temp folder (as in tests/includes/ncftpFunc.test.php): an upload lands in its
// «remote» folder, and the download that checks it fails for the files named in its «lose» file. Nothing leaves the
// machine. The fake is found through $exec_path, which run_debitor_order_page.php takes from CHARTEST_EXEC_PATH.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261217 CL/MMR SST-1079 Created.
//                 A refused cost transfer, a delivery warning and a stop inside levering() in the middle of the run (Codex round 1).
//                 The hand-off's order count must match its ids, and formularprint.php is followed (Codex round 2).
// 20261223 CL/MMR SST-1079 With a summary, the hand-off is exactly the page's script that waits for OK (run in a browser by e2e/ret-genfakt-handoff.spec.mjs).
//                 A kept XML is asserted and removed without @, and tearDown removes it when a test stops first (Codex round 3).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class RetGenfaktInvoiceRunTest extends CharacterizationTestCase
{
    /** the fake ncftp's folder: bin/ncftp, remote/ (what was uploaded), puts (one line per upload), lose */
    private string $ftp = '';
    /** @var list<array{0:string, 1:array}> the statements that put back the settings a test changed */
    private array $restore = [];
    /** @var list<string> the XML files of the orders a test made, removed in tearDown when the test stopped before it removed them */
    private array $xmlFiles = [];

    protected function setUp(): void
    {
        $this->ftp = sys_get_temp_dir() . '/sst1079_ftp_' . bin2hex(random_bytes(4));
        mkdir($this->ftp . '/bin', 0777, true);
        mkdir($this->ftp . '/remote');
        touch($this->ftp . '/lose');
        // Reads the commands on stdin: "put X" copies X from the working folder to remote/, "get X" copies it back,
        // unless X is named in the lose file.
        $stub = "#!/bin/sh\n"
            . "dir=\$(cd \"\$(dirname \"\$0\")/..\" && pwd)\n"
            . "while read -r cmd arg; do\n"
            . "  case \"\$cmd\" in\n"
            . "    put) cp \"\$arg\" \"\$dir/remote/\$arg\" && echo \"\$arg\" >> \"\$dir/puts\" ;;\n"
            . "    get) grep -qx \"\$arg\" \"\$dir/lose\" || cp \"\$dir/remote/\$arg\" \"\$arg\" ;;\n"
            . "  esac\n"
            . "done\n"
            . "exit 0\n";
        file_put_contents($this->ftp . '/bin/ncftp', $stub);
        chmod($this->ftp . '/bin/ncftp', 0755);
        putenv('CHARTEST_EXEC_PATH=' . $this->ftp . '/bin');

        // Made-up ebConnect login (grupper DIV 2 box8: server, user, password), never contacted: the fake ncftp answers.
        $row = self::one("SELECT id, box8 FROM grupper WHERE art = 'DIV' AND kodenr = '2'");
        $this->assertNotNull($row, 'the tenant has the DIV 2 settings row');
        $this->restore[] = ['UPDATE grupper SET box8 = $1 WHERE id = $2', [$row['box8'], $row['id']]];
        self::rows('UPDATE grupper SET box8 = $1 WHERE id = $2', ["ftp.test.invalid\ttestbruger\ttestkode", $row['id']]);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->restore) as [$sql, $params]) {
            self::rows($sql, $params);
        }
        $this->restore = [];
        putenv('CHARTEST_EXEC_PATH');
        foreach ($this->xmlFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->xmlFiles = [];
        if ($this->ftp !== '' && is_dir($this->ftp)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->ftp, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->ftp);
        }
    }

    /**
     * The lines of Fakturer's run in debitor/ret_genfakt.php, without the order loop's legacy off-by-one check
     * (`$x<=$ordreantal` reads one key past the list), whose notices this test does not judge.
     *
     * @return array{0:int, 1:int, 2:int} first line, last line, the loop's `if ($ordreliste[$x])` line
     */
    private static function runLines(): array
    {
        $lines = file(dirname(__DIR__, 3) . '/debitor/ret_genfakt.php');
        $first = $last = $loop = 0;
        foreach ($lines as $n => $line) {
            if ($first === 0 && str_contains($line, "if (\$submit=='Fakturer' && !\$fejltekst)")) {
                $first = $n + 1;
            } elseif ($first && $loop === 0 && str_contains($line, 'if ($ordreliste[$x])')) {
                $loop = $n + 1;
            } elseif ($first && str_contains($line, '// Nothing to print or mail')) {
                $last = $n + 2;
                break;
            }
        }
        return [$first, $last ?: count($lines), $loop];
    }

    /** @return array{0:string, 1:string} the page's HTML and the PHP warnings Fakturer's run raised */
    private function page(string $query, array $post = []): array
    {
        $res = $this->runChildJson(
            'run_debitor_order_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), 'debitor/ret_genfakt.php']
        );
        $this->assertStringNotContainsString('Fatal error', $res['html']);
        [$first, $last, $loop] = self::runLines();
        $own = array_values(array_filter($res['warnings'], static function (string $w) use ($first, $last, $loop): bool {
            if (!preg_match('~^debitor/ret_genfakt\.php:(\d+):~', $w, $m)) {
                return false;
            }
            return (int)$m[1] >= $first && (int)$m[1] <= $last && (int)$m[1] !== $loop;
        }));
        return [$res['html'], implode("\n", $own)];
    }

    /** A subscription order not yet invoiced: one line, invoice date today, next invoice in a month. */
    private function subscription(string $name, ?array $item = null, float $antal = 1): array
    {
        $item ??= self::$fx->item(['stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item, 'antal' => $antal]], ['firmanavn' => $name]);
        self::rows("UPDATE ordrer SET fakturadate = CURRENT_DATE, nextfakt = CURRENT_DATE + interval '1 month' WHERE id = $1", [$order['id']]);
        return $order;
    }

    /**
     * An item in a copy of an item group, with the given changes to the group's boxes (put back in tearDown with the
     * rest of the tenant's state: the copy is only used by this item).
     *
     * @param array<string,string> $boxes
     */
    private function itemInGroup(bool $stocked, array $boxes): array
    {
        $item = self::$fx->item(['stocked' => $stocked, 'beholdning' => 0.0, 'kostpris' => 50.0]);
        $from = self::one("SELECT * FROM grupper WHERE art = 'VG' AND kodenr::text = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$fx->regnaar()]);
        unset($from['id']);
        $free = self::one("SELECT COALESCE(max(kodenr::int), 0) + 1 AS n FROM grupper WHERE art = 'VG' AND fiscal_year = $1", [self::$fx->regnaar()]);
        $from['kodenr'] = (string)max(10790, (int)$free['n']);
        $from['beskrivelse'] = 'SST-1079 testgruppe';
        foreach ($boxes as $box => $value) {
            $from[$box] = $value;
        }
        $cols = array_keys($from);
        $marks = implode(', ', array_map(static fn (int $i): string => '$' . ($i + 1), array_keys($cols)));
        self::rows('INSERT INTO grupper (' . implode(', ', $cols) . ") VALUES ($marks)", array_values($from));
        self::rows('UPDATE varer SET gruppe = $1 WHERE id = $2', [(int)$from['kodenr'], $item['id']]);
        $item['gruppe'] = (int)$from['kodenr'];
        return $item;
    }

    /** Ten received on a purchase with a batch number, as batch control asks for. */
    private function receive(array $item): void
    {
        $purchase = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => $item, 'antal' => 10, 'pris' => 50.0]]);
        self::rows("UPDATE ordrelinjer SET leveres = 10, batch_batch_no = 'BATCH-' || id WHERE ordre_id = $1 AND vare_id > 0", [$purchase['id']]);
        self::runChild('run_modtag_page.php', [$purchase['id'], CharacterizationEnv::sessionId()]);
    }

    /** Ledger rows of an order. */
    private static function posted(array $order): int
    {
        return (int)self::one('SELECT count(*) AS n FROM transaktioner WHERE ordre_id = $1', [$order['id']])['n'];
    }

    /**
     * Opens the page with the orders, sets «Udskriv til» (and a percentage surcharge) per row, and clicks Fakturer.
     *
     * @param list<array{0:array, 1:string, 2?:string}> $rows order, Udskriv til, procenttillæg
     * @return array{form:array<string,string>, html:string, warnings:string}
     */
    private function fakturer(array $rows): array
    {
        [$html] = $this->page('ordreliste=' . implode(',', array_map(static fn (array $r): int => $r[0]['id'], $rows)));
        $form = PageForm::fields($html, 'ret_genfakt');
        foreach ($rows as $x => $row) {
            $this->assertSame((string)$row[0]['id'], $form["ordreliste[$x]"] ?? null, "row $x is the order");
            $form["udskriv_til_$x"] = $row[1];
            $form["procenttillag_$x"] = $row[2] ?? '0';
        }
        $form['submit'] = 'Fakturer';
        [$html, $warnings] = $this->page('returside=ordreliste.php', $form);
        return ['form' => $form, 'html' => $html, 'warnings' => $warnings];
    }

    private function orderStatus(array $order): int
    {
        return (int)self::one('SELECT status FROM ordrer WHERE id = $1', [$order['id']])['status'];
    }

    /** The query the page hands to formularprint.php, or null when it does not go there. */
    private static function printQuery(string $html): ?string
    {
        if (!preg_match('~formularprint\.php\?(id=-1&(?:amp;)?returside=ordreliste\.php&(?:amp;)?ordre_antal=-?\d+&(?:amp;)?skriv=[\d,]+&(?:amp;)?formular=4)~', $html, $m)) {
            return null;
        }
        return str_replace('&amp;', '&', $m[1]);
    }

    /**
     * The order ids handed to formularprint.php (its skriv parameter), or null when the page does not go there.
     * Its ordre_antal must be the number of ids: formularprint() runs that many times and stops the whole print with
     * «Fakturering afbrudt» on a missing one.
     */
    private function handedToPrint(string $html): ?array
    {
        $query = self::printQuery($html);
        if ($query === null) {
            return null;
        }
        parse_str($query, $q);
        $ids = array_map('intval', explode(',', $q['skriv']));
        $this->assertSame(count($ids), (int)$q['ordre_antal'], "ordre_antal matches the ids in $query");
        $alert = self::alert($html);
        if ($alert !== null) {
            // The summary first; the hand-off only when it is closed, and nothing else navigates.
            $script = strtr(self::handOffScript(), [
                '__MSG__' => json_encode($alert, JSON_INVALID_UTF8_SUBSTITUTE),
                '__URL__' => json_encode("formularprint.php?$query"),
            ]);
            $this->assertStringContainsString('<BODY onLoad="javascript:' . htmlspecialchars($script, ENT_QUOTES) . '">', $html, 'the hand-off waits for OK');
            $this->assertSame(1, substr_count(strtolower($html), 'onload='), 'one onLoad');
            $this->assertStringNotContainsString('http-equiv="refresh"', $html, 'no redirect competes with the hand-off');
        }
        return $ids;
    }

    /** The hand-off script in debitor/ret_genfakt.php, with its placeholders __MSG__ and __URL__. */
    private static function handOffScript(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/debitor/ret_genfakt.php');
        if (!preg_match("~\\\$overlevering='([^']*)';~", $source, $m)) {
            self::fail('debitor/ret_genfakt.php has the hand-off script $overlevering');
        }
        return $m[1];
    }

    /** Opens the hand-off as the browser does, and checks that the print starts for every order instead of stopping. */
    private function assertPrintStarts(string $html): void
    {
        $query = self::printQuery($html);
        $this->assertNotNull($query, 'the page hands over to formularprint.php');
        $res = $this->runChildJson('run_debitor_order_page.php', [$query, CharacterizationEnv::sessionId(), '', 'debitor/formularprint.php']);
        $this->assertStringNotContainsString('Fakturering afbrudt', html_entity_decode($res['html']), 'formularprint.php does not stop the print');
        $this->assertStringContainsString('udskriv.php', $res['html'], 'it goes on to the print');
        $pastTheList = array_filter($res['warnings'], static fn (string $w): bool => (bool)preg_match('~^includes/formfunk\.php:\d+: Undefined array key \d+$~', $w));
        $this->assertSame([], array_values($pastTheList), 'no order past the list');
    }

    /** The text of the page's alert(), or null. */
    private static function alert(string $html): ?string
    {
        if (!preg_match('~onLoad="javascript:([^"]*)"~', $html, $m)) {
            return null;
        }
        $js = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        // alert("...") on its own, or var m="..." waited for before the hand-off
        if (!preg_match('~^(?:alert\(|var m=)("(?:[^"\\\\]|\\\\.)*")~', $js, $a)) {
            return '(not a JSON string) ' . $js;
        }
        return json_decode($a[1]);
    }

    private function xmlFile(array $order): string
    {
        $db = self::one('SELECT current_database() AS db')['db'];
        $file = dirname(__DIR__, 3) . "/temp/$db/doktype-faktura_dokid-{$order['id']}.xml";
        $this->xmlFiles[] = $file;
        return $file;
    }

    public function test_an_unconfirmed_ebconnect_send_does_not_stop_the_run(): void
    {
        $mailFirst = $this->subscription('Mail Foer');
        $lost = $this->subscription('Oioubl Tabt');
        $sent = $this->subscription('Oioubl Sendt');
        $mailLast = $this->subscription('Mail Efter');
        file_put_contents($this->ftp . '/lose', "doktype-faktura_dokid-{$lost['id']}.xml\n");

        $run = $this->fakturer([[$mailFirst, 'email'], [$lost, 'oioubl'], [$sent, 'oioubl'], [$mailLast, 'email']]);

        foreach ([$mailFirst, $lost, $sent, $mailLast] as $order) {
            $this->assertGreaterThanOrEqual(3, $this->orderStatus($order), "order {$order['ordrenr']} is invoiced");
        }
        $this->assertSame([$mailFirst['id'], $mailLast['id']], $this->handedToPrint($run['html']), 'the mails go to formularprint.php');
        $alert = self::alert($run['html']);
        $this->assertIsString($alert, 'one message lists what failed');
        $this->assertStringContainsString("Ordre {$lost['ordrenr']}", $alert);
        $this->assertStringContainsString('ebConnect', $alert);
        $this->assertStringNotContainsString("Ordre {$sent['ordrenr']}", $alert);
        $this->assertFileExists($this->xmlFile($lost), 'the unconfirmed XML is kept');
        $this->assertFileDoesNotExist($this->xmlFile($sent), 'the confirmed XML is removed');
        $this->assertSame(
            ["doktype-faktura_dokid-{$lost['id']}.xml", "doktype-faktura_dokid-{$sent['id']}.xml"],
            file($this->ftp . '/puts', FILE_IGNORE_NEW_LINES),
            'each OIOUBL invoice is uploaded once'
        );
        $this->assertSame('', $run['warnings']);

        // The same form sent again (the browser's back button) invoices and sends nothing.
        [$again] = $this->page('returside=ordreliste.php', $run['form']);
        $this->assertStringContainsString('allerede faktureret', html_entity_decode((string)self::alert($again)));
        $this->assertCount(2, file($this->ftp . '/puts', FILE_IGNORE_NEW_LINES), 'nothing is uploaded again');
        $this->assertTrue(unlink($this->xmlFile($lost)), 'the kept XML is removed after the test');
    }

    public function test_an_order_posting_refuses_is_listed_and_the_rest_are_invoiced_and_mailed(): void
    {
        $mailFirst = $this->subscription('Mail Foer');
        $refused = $this->subscription('Afvist');
        $mailLast = $this->subscription('Mail Efter');

        // A percentage surcharge with no surcharge item set up: posting refuses the order.
        $run = $this->fakturer([[$mailFirst, 'email'], [$refused, 'email', '5'], [$mailLast, 'email']]);

        $this->assertGreaterThanOrEqual(3, $this->orderStatus($mailFirst));
        $this->assertLessThan(3, $this->orderStatus($refused), 'the refused order is not invoiced');
        $this->assertNull(self::one('SELECT fakturanr FROM ordrer WHERE id = $1', [$refused['id']])['fakturanr'] ?: null);
        $this->assertGreaterThanOrEqual(3, $this->orderStatus($mailLast), 'the order after it is invoiced');
        $this->assertSame([$mailFirst['id'], $mailLast['id']], $this->handedToPrint($run['html']));
        $alert = self::alert($run['html']);
        $this->assertIsString($alert);
        $this->assertStringContainsString("Ordre {$refused['ordrenr']}: Manglende vare til procenttill", $alert);
        $this->assertSame('', $run['warnings']);
    }

    public function test_a_refused_order_with_nothing_to_mail_stays_on_the_page(): void
    {
        $sent = $this->subscription('Oioubl Sendt');
        $refused = $this->subscription('Afvist');

        $run = $this->fakturer([[$sent, 'oioubl'], [$refused, 'oioubl', '5']]);

        $this->assertGreaterThanOrEqual(3, $this->orderStatus($sent));
        $this->assertLessThan(3, $this->orderStatus($refused));
        $this->assertNull($this->handedToPrint($run['html']));
        $this->assertStringContainsString("Ordre {$refused['ordrenr']}", (string)self::alert($run['html']));
        $this->assertStringContainsString("name=\"ordreliste[0]\" value=\"{$refused['id']}\"", $run['html'], 'the page lists the order again');
        $this->assertSame(["doktype-faktura_dokid-{$sent['id']}.xml"], file($this->ftp . '/puts', FILE_IGNORE_NEW_LINES));
        $this->assertSame('', $run['warnings']);
    }

    /** A refused cost transfer (an invalid purchase account, batchSalgStopInvoice()) stopped the page inside bogfor(). */
    public function test_a_refused_cost_transfer_is_listed_and_the_rest_are_invoiced_and_handed_over(): void
    {
        // A fiscal year without automatic stock posting, so invoicing a stocked item moves its cost (as in
        // BatchCostTransferWithoutAutoStockTest).
        $ra = self::one("SELECT id, box2 FROM grupper WHERE art = 'RA' AND kodenr::text = $1", [(string)self::$fx->regnaar()]);
        $this->restore[] = ['UPDATE grupper SET box2 = $1 WHERE id = $2', [$ra['box2'], $ra['id']]];
        self::rows("UPDATE grupper SET box2 = '2014' WHERE id = $1", [$ra['id']]);
        [$stock, $purchase] = self::$fx->plainAccounts(2);
        $item = $this->itemInGroup(true, ['box1' => (string)$stock, 'box2' => (string)$stock, 'box3' => (string)$purchase, 'box8' => 'on', 'box9' => '']);
        $this->receive($item);
        // Received with a valid purchase account; the account is then made invalid for the sale.
        self::rows("UPDATE grupper SET box3 = 'abc' WHERE art = 'VG' AND kodenr::text = $1 AND fiscal_year = $2", [(string)$item['gruppe'], self::$fx->regnaar()]);
        $mailFirst = $this->subscription('Mail Foer');
        $refused = $this->subscription('Lager Afvist', $item, 4);
        $sent = $this->subscription('Oioubl Sendt');
        $print = $this->subscription('Udskrift');

        $run = $this->fakturer([[$mailFirst, 'email'], [$refused, 'email'], [$sent, 'oioubl'], [$print, 'PDF']]);

        $this->assertLessThan(3, $this->orderStatus($refused), 'the refused order is not invoiced');
        $this->assertSame(0, self::posted($refused), 'and nothing of it is posted');
        $this->assertEqualsWithDelta(0.0, (float)self::one('SELECT COALESCE(sum(leveret), 0) AS n FROM ordrelinjer WHERE ordre_id = $1', [$refused['id']])['n'], 0.0001, 'nor delivered');
        foreach ([$mailFirst, $sent, $print] as $order) {
            $this->assertGreaterThanOrEqual(3, $this->orderStatus($order), "order {$order['ordrenr']} is invoiced");
        }
        $this->assertSame([$mailFirst['id'], $print['id']], $this->handedToPrint($run['html']), 'the mail and the print go to formularprint.php');
        $this->assertStringContainsString("Ordre {$refused['ordrenr']}: Varegruppe {$item['gruppe']} har et ugyldigt kontonummer for varek", (string)self::alert($run['html']));
        $this->assertStringNotContainsString('URL=ordre.php', $run['html']);
        $this->assertSame(["doktype-faktura_dokid-{$sent['id']}.xml"], file($this->ftp . '/puts', FILE_IGNORE_NEW_LINES));
        $this->assertSame('', $run['warnings']);
    }

    /** levering() warns about an item group without a purchase account with an alert and a redirect to the order page. */
    public function test_a_delivery_warning_is_listed_and_does_not_take_the_browser_to_the_order_page(): void
    {
        $item = $this->itemInGroup(false, ['box3' => '']);
        $mailFirst = $this->subscription('Mail Foer');
        $warned = $this->subscription('Advarsel', $item);
        $print = $this->subscription('Udskrift');

        $run = $this->fakturer([[$mailFirst, 'email'], [$warned, 'email'], [$print, 'PDF']]);

        foreach ([$mailFirst, $warned, $print] as $order) {
            $this->assertGreaterThanOrEqual(3, $this->orderStatus($order), "order {$order['ordrenr']} is invoiced");
        }
        $this->assertSame([$mailFirst['id'], $warned['id'], $print['id']], $this->handedToPrint($run['html']));
        $this->assertStringNotContainsString('http-equiv="refresh"', $run['html'], 'no redirect competes with the hand-off');
        $this->assertSame(1, substr_count(strtolower($run['html']), 'onload='), 'one onLoad: the summary and then the hand-off');
        $alert = (string)self::alert($run['html']);
        $this->assertStringContainsString("Ordre {$warned['ordrenr']}: Varegruppe {$item['gruppe']} mangler kontonummer for varek", $alert);
        $this->assertStringContainsString('faktureret, men gav en besked', $alert);
        $this->assertSame('', $run['warnings']);
    }

    /** levering() still stops the page itself on some checks: an item in no item group. */
    public function test_a_stop_inside_delivery_still_hands_over_the_orders_already_invoiced(): void
    {
        $item = self::$fx->item(['stocked' => false]);
        $mailFirst = $this->subscription('Mail Foer');
        $stopped = $this->subscription('Ingen Gruppe', $item);
        $after = $this->subscription('Efter');
        self::rows('UPDATE varer SET gruppe = 0 WHERE id = $1', [$item['id']]);

        $run = $this->fakturer([[$mailFirst, 'email'], [$stopped, 'email'], [$after, 'email']]);

        $this->assertGreaterThanOrEqual(3, $this->orderStatus($mailFirst));
        $this->assertLessThan(3, $this->orderStatus($stopped), 'the order levering() stopped on is rolled back');
        $this->assertSame(0, self::posted($stopped));
        $this->assertLessThan(3, $this->orderStatus($after), 'the run ended there');
        $this->assertSame([$mailFirst['id']], $this->handedToPrint($run['html']), 'the invoiced order still goes to formularprint.php');
        $this->assertStringNotContainsString('URL=ordre.php', $run['html']);
        $alert = (string)self::alert($run['html']);
        $this->assertStringContainsString("Ordre {$stopped['ordrenr']}: Vare tilhører ikke nogen varegruppe", $alert);
        $this->assertStringContainsString('heller ikke faktureret', $alert);
    }

    /** The order count of the hand-off counted the order levering() stopped on, so formularprint.php stopped the print. */
    public function test_a_stop_inside_delivery_hands_over_an_earlier_print_that_formularprint_can_print(): void
    {
        $item = self::$fx->item(['stocked' => false]);
        $print = $this->subscription('Udskrift');
        $stopped = $this->subscription('Ingen Gruppe', $item);
        $after = $this->subscription('Efter');
        self::rows('UPDATE varer SET gruppe = 0 WHERE id = $1', [$item['id']]);

        $run = $this->fakturer([[$print, 'PDF'], [$stopped, 'PDF'], [$after, 'PDF']]);

        $this->assertGreaterThanOrEqual(3, $this->orderStatus($print));
        $this->assertLessThan(3, $this->orderStatus($stopped));
        $this->assertSame([$print['id']], $this->handedToPrint($run['html']));
        $this->assertPrintStarts($run['html']);
    }

    /** Without an ebConnect login an OIOUBL invoice is saved for upload by hand and is not printed: it is not counted. */
    public function test_an_oioubl_invoice_without_an_ebconnect_login_is_not_counted_for_print(): void
    {
        self::rows("UPDATE grupper SET box8 = '' WHERE art = 'DIV' AND kodenr = '2'");
        $print = $this->subscription('Udskrift');
        $oioubl = $this->subscription('Oioubl Uden Login');
        $refused = $this->subscription('Afvist');

        $run = $this->fakturer([[$print, 'PDF'], [$oioubl, 'oioubl'], [$refused, 'PDF', '5']]);

        $this->assertGreaterThanOrEqual(3, $this->orderStatus($oioubl));
        $this->assertLessThan(3, $this->orderStatus($refused));
        $this->assertSame([$print['id']], $this->handedToPrint($run['html']));
        $this->assertStringContainsString("Ordre {$refused['ordrenr']}", (string)self::alert($run['html']));
        $this->assertPrintStarts($run['html']);
        $this->assertFileExists($this->xmlFile($oioubl), 'the XML is saved for upload by hand');
        $this->assertTrue(unlink($this->xmlFile($oioubl)), 'and removed after the test');
    }

    public function test_a_run_where_everything_succeeds_is_unchanged(): void
    {
        $mail = $this->subscription('Mail');
        $sent = $this->subscription('Oioubl Sendt');

        $run = $this->fakturer([[$mail, 'email'], [$sent, 'oioubl']]);

        $this->assertStringContainsString(
            "<meta http-equiv=\"refresh\" content=\"0;URL=formularprint.php?id=-1&returside=ordreliste.php&ordre_antal=1&skriv={$mail['id']}&formular=4\">",
            $run['html']
        );
        $this->assertNull(self::alert($run['html']));
        $this->assertGreaterThanOrEqual(3, $this->orderStatus($sent));
        $this->assertFileDoesNotExist($this->xmlFile($sent));
        $this->assertSame('', $run['warnings']);
    }
}
