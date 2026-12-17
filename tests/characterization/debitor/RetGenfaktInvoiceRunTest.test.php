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

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class RetGenfaktInvoiceRunTest extends CharacterizationTestCase
{
    /** the fake ncftp's folder: bin/ncftp, remote/ (what was uploaded), puts (one line per upload), lose */
    private string $ftp = '';
    /** @var list<array{0:string, 1:array}> the statements that put back the settings a test changed */
    private array $restore = [];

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
    private function subscription(string $name): array
    {
        $item = self::$fx->item(['stocked' => false]);
        $order = self::$fx->order(self::$fx->debtor(), [['item' => $item]], ['firmanavn' => $name]);
        self::rows("UPDATE ordrer SET fakturadate = CURRENT_DATE, nextfakt = CURRENT_DATE + interval '1 month' WHERE id = $1", [$order['id']]);
        return $order;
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

    /** The order ids handed to formularprint.php (its skriv parameter), or null when the page does not go there. */
    private static function handedToPrint(string $html): ?array
    {
        if (!preg_match('~formularprint\.php\?id=-1&(?:amp;)?returside=ordreliste\.php&(?:amp;)?ordre_antal=-?\d+&(?:amp;)?skriv=([\d,]+)~', $html, $m)) {
            return null;
        }
        return array_map('intval', explode(',', $m[1]));
    }

    /** The text of the page's alert(), or null. */
    private static function alert(string $html): ?string
    {
        if (!preg_match('~onLoad="javascript:([^"]*)"~', $html, $m)) {
            return null;
        }
        $js = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        if (!preg_match('~^alert\(("(?:[^"\\\\]|\\\\.)*")\)~', $js, $a)) {
            return '(not a JSON string) ' . $js;
        }
        return json_decode($a[1]);
    }

    private function xmlFile(array $order): string
    {
        $db = self::one('SELECT current_database() AS db')['db'];
        return dirname(__DIR__, 3) . "/temp/$db/doktype-faktura_dokid-{$order['id']}.xml";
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
        $this->assertSame([$mailFirst['id'], $mailLast['id']], self::handedToPrint($run['html']), 'the mails go to formularprint.php');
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
        @unlink($this->xmlFile($lost));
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
        $this->assertSame([$mailFirst['id'], $mailLast['id']], self::handedToPrint($run['html']));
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
        $this->assertNull(self::handedToPrint($run['html']));
        $this->assertStringContainsString("Ordre {$refused['ordrenr']}", (string)self::alert($run['html']));
        $this->assertStringContainsString("name=\"ordreliste[0]\" value=\"{$refused['id']}\"", $run['html'], 'the page lists the order again');
        $this->assertSame(["doktype-faktura_dokid-{$sent['id']}.xml"], file($this->ftp . '/puts', FILE_IGNORE_NEW_LINES));
        $this->assertSame('', $run['warnings']);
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
