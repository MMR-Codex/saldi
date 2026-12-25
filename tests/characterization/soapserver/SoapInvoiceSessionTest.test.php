<?php
// tests/characterization/soapserver/SoapInvoiceSessionTest.test.php
//
// SST-1260: the SOAP invoice function (soapserver/invoice.php) delivers and posts an order for an
// integration that sends "<session id>\t<order id>". It includes includes/connect.php and
// includes/online.php inside the function, so the session's fiscal year ($regnaar), the account
// database, the base currency, the user and the PDF converters were set in the function's own
// scope. levering(), bogfor() and formularprint() read them as globals and found them empty: the
// item group lookup asked for fiscal_year = '' (an SQL error), the request printed «Uforudset
// hændelse» boxes and ended without an answer, and the order was neither delivered nor invoiced.
//
// Pins, against a real test database (SoapInvoiceTest pins the same function with stubs): an open
// order is invoiced through the SOAP function, which answers "0\t<order id>"; the order gets an
// invoice number, the posting balances and lies in the session's fiscal year, the connection keeps
// the installation's encoding, the invoice's PostScript goes to the configured PDF converter, and
// invoice.php raises no warning. A repeated call for the invoiced order is refused and posts
// nothing more, also when two calls for the same order run at once (the second waits for the
// first's row lock and is refused, without a deadlock); an order id that is not one is refused
// and changes nothing.
//
// Runs through support/run_soap_invoice.php and skips cleanly when the database stack is not
// reachable. The master's ps2pdf setting points at a stand-in converter for the class and is put
// back afterwards.
//
// History:
// 20261225 CL/MMR SST-1260 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class SoapInvoiceSessionTest extends CharacterizationTestCase
{
    /** @var array<int, array{id:string, var_value:?string}> the master's ps2pdf rows before this class */
    private static array $ps2pdf = [];

    /** Folder of the stand-in converter and its log. */
    private static string $converterDir = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // invoice() writes temp/invoice.log in the checkout, as every installation has a temp folder
        $temp = CharacterizationEnv::repoRoot() . '/temp';
        if (!is_dir($temp)) {
            mkdir($temp, 0775, true);
        }
        // A converter that records what it was given and copies it, so the test sees formularprint() reach it
        self::$converterDir = sys_get_temp_dir() . '/soap_invoice_ps2pdf_' . bin2hex(random_bytes(4));
        mkdir(self::$converterDir, 0700);
        $converter = self::$converterDir . '/ps2pdf';
        file_put_contents($converter, "#!/bin/sh\nprintf '%s %s\\n' \"\$1\" \"\$(wc -c < \"\$1\")\" >> " . escapeshellarg(self::$converterDir . '/calls.log') . "\ncp \"\$1\" \"\$2\"\n");
        chmod($converter, 0700);
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            self::$ps2pdf = CharacterizationEnv::rows($master, "SELECT id, var_value FROM settings WHERE var_name = 'ps2pdf'");
            if (self::$ps2pdf === []) {
                CharacterizationEnv::rows($master, "INSERT INTO settings (var_name, var_grp, var_value) VALUES ('ps2pdf', 'globals', $1)", [$converter]);
            } else {
                CharacterizationEnv::rows($master, "UPDATE settings SET var_value = $1 WHERE var_name = 'ps2pdf'", [$converter]);
            }
        } finally {
            pg_close($master);
        }
    }

    public static function tearDownAfterClass(): void
    {
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        try {
            if (self::$ps2pdf === []) {
                CharacterizationEnv::rows($master, "DELETE FROM settings WHERE var_name = 'ps2pdf'");
            } else {
                foreach (self::$ps2pdf as $row) {
                    CharacterizationEnv::rows($master, 'UPDATE settings SET var_value = $1 WHERE id = $2', [$row['var_value'], $row['id']]);
                }
            }
        } finally {
            pg_close($master);
        }
        foreach (['calls.log', 'ps2pdf'] as $file) {
            if (is_file(self::$converterDir . '/' . $file)) {
                unlink(self::$converterDir . '/' . $file);
            }
        }
        if (self::$converterDir !== '' && is_dir(self::$converterDir)) {
            rmdir(self::$converterDir);
        }
        parent::tearDownAfterClass();
    }

    public function test_an_open_order_is_invoiced_through_the_soap_function_and_not_twice(): void
    {
        $order = self::$fx->order(self::$fx->debtor(), [['item' => self::$fx->item(['salgspris' => 125]), 'antal' => 2]]);

        $res = $this->invoice((string) $order['id']);

        $this->assertSame('0' . chr(9) . $order['id'], $res['returned'], "the SOAP function answers success with the order id; it printed:\n" . $res['output']);
        $this->assertStringNotContainsString('Uforudset', $res['output'], 'no error box is printed on the way');
        $this->assertSame('UTF8', $res['encoding'], "the account database is read in the installation's encoding (connect.php's \$db_encode), not LATIN9");

        $header = self::one('SELECT status, fakturanr, fakturadate FROM ordrer WHERE id = $1', [$order['id']]);
        $this->assertGreaterThanOrEqual(3, (int) $header['status'], 'the order is invoiced');
        $this->assertNotSame('', trim((string) $header['fakturanr']), 'the order has an invoice number');
        $posted = $this->postings($header);
        $this->assertNotSame([], $posted, 'the invoice is posted');
        $this->assertEqualsWithDelta(self::sumOf($posted, 'debet'), self::sumOf($posted, 'kredit'), 0.001, 'the posting balances');
        $this->assertEqualsWithDelta(312.50, self::sumOf($posted, 'debet'), 0.001, 'the posting is the order total with VAT (2 x 125 + 25 %)');

        $year = self::one("SELECT box1, box2, box3, box4 FROM grupper WHERE art = 'RA' AND kodenr = $1", [(string) self::$regnaar]);
        $first = sprintf('%04d-%02d-01', (int) $year['box2'], (int) $year['box1']);
        $last = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', (int) $year['box4'], (int) $year['box3'])));
        $this->assertGreaterThanOrEqual($first, $header['fakturadate'], "the invoice date lies in the session's fiscal year");
        $this->assertLessThanOrEqual($last, $header['fakturadate'], "the invoice date lies in the session's fiscal year");

        $calls = is_file(self::$converterDir . '/calls.log') ? (string) file_get_contents(self::$converterDir . '/calls.log') : '';
        $this->assertMatchesRegularExpression('/\.ps [1-9][0-9]*$/m', $calls, "the invoice's PostScript (not empty) reaches the configured PDF converter (\$ps2pdf)");

        $again = $this->invoice((string) $order['id']);

        $this->assertSame('1' . chr(9) . 'Order already invoiced', $again['returned'], 'a repeated call for the invoiced order is refused');
        $this->assertSame($header, self::one('SELECT status, fakturanr, fakturadate FROM ordrer WHERE id = $1', [$order['id']]), 'the invoiced order is left as it was');
        $this->assertCount(count($posted), $this->postings($header), 'nothing more is posted');
    }

    public function test_two_calls_for_the_same_order_at_once_invoice_it_once(): void
    {
        $order = self::$fx->order(self::$fx->debtor(), [['item' => self::$fx->item(['salgspris' => 80])]]);

        // Hold the order's row, start both calls, and let go once both wait for it, so they meet at the lock
        $lock = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        $children = [];
        try {
            pg_query($lock, 'BEGIN');
            pg_query_params($lock, 'SELECT id FROM ordrer WHERE id = $1 FOR UPDATE', [$order['id']]);
            $holder = (int) pg_fetch_result(pg_query($lock, 'SELECT pg_backend_pid()'), 0, 0);
            for ($n = 0; $n < 2; $n++) {
                $proc = proc_open(
                    [PHP_BINARY, dirname(__DIR__) . '/support/run_soap_invoice.php', CharacterizationEnv::sessionId(), (string) $order['id']],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
                    $pipes
                );
                $this->assertIsResource($proc, 'a SOAP call could not be started');
                fclose($pipes[0]);
                $children[] = [$proc, $pipes[1]];
            }
            $waiting = 0;
            for ($try = 0; $try < 200 && $waiting < 2; $try++) {
                usleep(100000);
                $row = pg_fetch_row(pg_query_params($lock, 'SELECT count(*) FROM pg_locks WHERE NOT granted AND pid <> $1 AND pid IN (SELECT pid FROM pg_locks WHERE granted AND locktype = $2 AND transactionid IN (SELECT transactionid FROM pg_locks WHERE pid = $1 AND locktype = $2) UNION SELECT pid FROM pg_stat_activity WHERE wait_event_type = $3 AND datname = current_database())', [$holder, 'transactionid', 'Lock']));
                $waiting = (int) $row[0];
            }
            $this->assertGreaterThanOrEqual(2, $waiting, 'both calls wait for the locked order');
        } finally {
            pg_query($lock, 'COMMIT');
            pg_close($lock);
        }
        $answers = [];
        foreach ($children as [$proc, $out]) {
            $stdout = (string) stream_get_contents($out);
            fclose($out);
            proc_close($proc);
            $lines = array_values(array_filter(explode("\n", trim($stdout)), 'strlen'));
            $json = $lines !== [] ? json_decode(end($lines), true) : null;
            $this->assertIsArray($json, "a SOAP call reported nothing:\n$stdout");
            $this->assertStringNotContainsString('Uforudset', $json['output'], 'no error box (a deadlock) on the way');
            foreach ($json['warnings'] as $warning) {
                $this->assertStringNotContainsString('deadlock', $warning, 'no deadlock');
            }
            $answers[] = $json['returned'];
        }
        sort($answers);
        $this->assertSame(['0' . chr(9) . $order['id'], '1' . chr(9) . 'Order already invoiced'], $answers, 'one call invoices the order, the other is refused');
        $header = self::one('SELECT status, fakturanr, fakturadate FROM ordrer WHERE id = $1', [$order['id']]);
        $this->assertEqualsWithDelta(100.0, self::sumOf($this->postings($header), 'debet'), 0.001, 'the order is posted once (80 + 25 %)');
    }

    public function test_an_order_id_that_is_not_one_changes_nothing(): void
    {
        $order = self::$fx->order(self::$fx->debtor(), [['item' => self::$fx->item(['salgspris' => 125])]]);
        $before = self::one('SELECT status, fakturanr, fakturadate, levdate FROM ordrer WHERE id = $1', [$order['id']]);

        $res = $this->invoice($order['id'] . ' or 1=1');

        $this->assertSame('1' . chr(9) . 'Invalid order ID', $res['returned']);
        $this->assertSame($before, self::one('SELECT status, fakturanr, fakturadate, levdate FROM ordrer WHERE id = $1', [$order['id']]), 'the order is left as it was');
    }

    /**
     * Calls the SOAP function for the id as a client sends it, and fails on a thrown error, a failed query or a
     * warning raised in invoice.php itself.
     *
     * @return array{returned:mixed, output:string, warnings:list<string>, thrown:?string, encoding:?string}
     */
    private function invoice(string $id): array
    {
        $res = $this->runChildJson('run_soap_invoice.php', [CharacterizationEnv::sessionId(), $id]);
        $this->assertNull($res['thrown'], 'the SOAP function ended with an error');
        foreach ($res['warnings'] as $warning) {
            $this->assertStringNotContainsString('Query failed', $warning, 'no SQL statement failed on the way');
            $this->assertStringNotContainsString("eval()'d code", $warning, 'invoice.php raises no warning');
        }
        return $res;
    }

    /**
     * @param array{fakturanr:string, fakturadate:string} $header
     * @return list<array{debet:string, kredit:string}>
     */
    private function postings(array $header): array
    {
        return self::rows(
            'SELECT debet, kredit FROM transaktioner WHERE faktura = $1 AND transdate = $2',
            [trim((string) $header['fakturanr']), $header['fakturadate']]
        );
    }
}
