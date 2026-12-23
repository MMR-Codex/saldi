<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * SST-1046: bulk invoicing (debitor/massefakt.php?valg=ordrer) delivers each order with levering() and posts it with
 * bogfor(). levering() runs outside any transaction, so when bogfor() refused the order the delivery stayed: the
 * stock and the batches' rest were taken for an invoice that was never posted. The page also put the order on the
 * print list before posting and never read bogfor()'s answer, so the refused order went to formularprint.php, which
 * then stopped the whole print at it («Fakturanr mangler»).
 *
 * The page now owns one transaction per order: begin before levering(), bogfor() with $callerOwnsTransaction, and
 * commit only when both answered OK and no write failed. A refused order is rolled back, left out of the print and
 * named with bogfor()'s message when the run ends. A posting that stops the page never reaches the commit, so the
 * database rolls that order's delivery back when the connection closes.
 *
 * The page runs in a child process (it calls exit), from a directory whose includes/ holds doubles: connect.php
 * answers the order queries from a list of open order ids and records every query and transaction statement;
 * ordrefunc.php records the calls and answers as $GLOBALS['__levering'] and $GLOBALS['__bogfor'] say.
 * std_func.php is the real one. RefusedPostingStockTest runs the same on a database.
 *
 * History:
 * 20261223 CL/MMR SST-1046 Created.
 */
final class BulkInvoiceRefusedPostingTest extends TestCase
{
    private const DATABASE = <<<'PHP'
<?php
function db_escape_string($s) { return addslashes((string) $s); }
function db_select($q, $spor) {
	$GLOBALS['__queries'][] = $q;
	$year = date('Y');
	if (strpos($q, "art='MFAKT'") !== false) return new ArrayIterator([['box2' => '', 'box3' => '0']]);
	if (strpos($q, "art='RA'") !== false) return new ArrayIterator([['box1' => '01', 'box2' => $year, 'box3' => '12', 'box4' => $year]]);
	if (preg_match("~from ordrer where \(status='1' or status='2'\) and art='DO' and id > '(\d+)'~", $q, $m)) {
		return new ArrayIterator(array_map(fn ($id) => ['id' => (string) $id], array_values(array_filter($GLOBALS['__orders'], fn ($id) => $id > (int) $m[1]))));
	}
	if (preg_match("~^select ordrenr from ordrer where id='(\d+)'~", $q, $m)) return new ArrayIterator([['ordrenr' => (string) (1000 + (int) $m[1])]]);
	if (strpos($q, 'select count(*) as antal from ordrer') !== false) return new ArrayIterator([['antal' => (string) count($GLOBALS['__orders'])]]);
	return new ArrayIterator([]);
}
function db_fetch_array($r) {
	if (!$r instanceof ArrayIterator || !$r->valid()) return false;
	$row = $r->current();
	$r->next();
	return $row;
}
function db_modify($q, $spor) { $GLOBALS['__queries'][] = $q; return true; }
function transaktion($action) {
	$GLOBALS['__calls'][] = $action;
	if ($action === 'begin') $GLOBALS['db_modify_fejl'] = false; # the real one resets the flag at the outermost begin
}
function findtekst($id, $sprog_id = 1) { $parts = explode('|', (string) $id, 2); return $parts[1] ?? ''; }
PHP;

    private const ONLINE = "<?php\n\$regnaar = 1;\n\$sprog_id = 1;\n\$top_bund = '';\n\$db_encode = 'UTF8';\n";

    private const ORDREFUNC = <<<'PHP'
<?php
function momsupdat($id) { $GLOBALS['__calls'][] = "momsupdat $id"; }
function levering($id, $hurtigfakt, $genfakt, $webservice = false) {
	$GLOBALS['__calls'][] = "levering $id";
	return $GLOBALS['__levering'][$id] ?? 'OK';
}
function bogfor($id, $webservice = false, $genfakt = false, $callerOwnsTransaction = false) {
	$GLOBALS['__calls'][] = "bogfor $id" . ($callerOwnsTransaction ? ' (caller owns the transaction)' : '');
	$answer = $GLOBALS['__bogfor'][$id] ?? 'OK';
	if ($answer === 'exit') { # as a failed statement or batchSalgStopInvoice() stops the page
		print "<BODY onLoad=\"javascript:alert('Uforudset hændelse')\">";
		exit;
	}
	if ($answer === 'write failed') { # a failed write in webservice mode: db_modify() sets the flag and returns
		$GLOBALS['db_modify_fejl'] = true;
		return 'OK';
	}
	return $answer;
}
PHP;

    private const GENBEREGN = "<?php\nfunction genberegn(\$regnaar) { \$GLOBALS['__calls'][] = 'genberegn'; }\n";

    private const NO_RATE = 'Der er ikke nogen valutakurs for USD den 23-12-2026 (fakturadatoen).';

    private string $fixture;

    protected function setUp(): void
    {
        $this->fixture = sys_get_temp_dir() . '/saldi-massefakt-sst1046-' . bin2hex(random_bytes(8));
        mkdir($this->fixture . '/debitor', 0700, true);
        mkdir($this->fixture . '/includes', 0700);
        file_put_contents($this->fixture . '/includes/connect.php', self::DATABASE);
        file_put_contents($this->fixture . '/includes/online.php', self::ONLINE);
        file_put_contents($this->fixture . '/includes/std_func.php', '<?php require_once ' . var_export(dirname(__DIR__, 3) . '/includes/std_func.php', true) . ';');
        file_put_contents($this->fixture . '/includes/ordrefunc.php', self::ORDREFUNC);
        file_put_contents($this->fixture . '/includes/genberegn.php', self::GENBEREGN);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->fixture . '/sess_*'), glob($this->fixture . '/includes/*.php'), [$this->fixture . '/result.json']) as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->fixture . '/includes');
        rmdir($this->fixture . '/debitor');
        rmdir($this->fixture);
    }

    /**
     * One request to massefakt.php with the given open orders, in the session sst1046 (so a run's batches share it).
     *
     * @param int[] $orders open order ids
     * @param array<string, string> $get
     * @param array<int, string> $bogfor order id => bogfor()'s answer: a message, 'exit' or 'write failed'
     * @param array<int, string> $levering order id => levering()'s answer
     * @return array{html: string, calls: string[]}
     */
    private function request(array $orders, array $get, array $bogfor = [], array $levering = []): array
    {
        $result = $this->fixture . '/result.json';
        $script = '$GLOBALS["__orders"] = ' . var_export($orders, true) . ';'
            . '$GLOBALS["__bogfor"] = ' . var_export($bogfor, true) . ';'
            . '$GLOBALS["__levering"] = ' . var_export($levering, true) . ';'
            . '$GLOBALS["__queries"] = []; $GLOBALS["__calls"] = [];'
            . 'register_shutdown_function(static function () { file_put_contents(' . var_export($result, true)
            . ', json_encode(["calls" => $GLOBALS["__calls"]])); });'
            . '$_GET = ' . var_export($get, true) . ';'
            . 'session_id("sst1046");'
            . 'require ' . var_export(dirname(__DIR__, 3) . '/debitor/massefakt.php', true) . ';';
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'session.save_path=' . $this->fixture, '-r', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->fixture . '/debitor' // the page includes ../includes/...
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $html = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        // The legacy page warns a lot (undefined $gl_id, $y, ...); a failure shows only what is worse than a warning.
        $severe = implode("\n", preg_grep('/^(Warning|Deprecated|Notice): /', explode("\n", trim($errors)), PREG_GREP_INVERT));
        self::assertSame(0, proc_close($process), $severe);
        self::assertStringNotContainsString('Fatal error', $errors, $severe);
        $recorded = json_decode((string) file_get_contents($result), true);
        unlink($result);
        return ['html' => $html, 'calls' => $recorded['calls']];
    }

    /** The calls for one order that delivers and posts it in one committed transaction. */
    private static function committed(int $id): array
    {
        return ["momsupdat $id", 'begin', "levering $id", "bogfor $id (caller owns the transaction)", 'commit'];
    }

    /** The query string of the final refresh to formularprint.php, or null when the page does not print. */
    private static function printQuery(string $html): ?array
    {
        if (!preg_match('~URL=\.\./debitor/formularprint\.php\?([^"]*)"~', $html, $m)) {
            return null;
        }
        parse_str(html_entity_decode($m[1]), $query);
        return $query;
    }

    /** The text of the alert the page shows when the run ends, or null. */
    private static function alertText(string $html): ?string
    {
        if (!preg_match("~window\.addEventListener\('load', function \(\) \{ alert\((\".*?\")\); \}\);~", $html, $m)) {
            return null;
        }
        return json_decode($m[1]);
    }

    public function test_an_order_bogfor_refuses_is_rolled_back_left_out_of_the_print_and_named(): void
    {
        $res = $this->request([11, 12, 13], ['valg' => 'ordrer'], [12 => self::NO_RATE]);

        self::assertSame(array_merge(
            self::committed(11),
            ['momsupdat 12', 'begin', 'levering 12', 'bogfor 12 (caller owns the transaction)', 'rollback'],
            self::committed(13),
            ['genberegn']
        ), $res['calls'], 'each order is delivered and posted in one transaction; the refused one is rolled back (it was delivered outside any transaction and never rolled back)');
        $print = self::printQuery($res['html']);
        self::assertNotNull($print, 'the orders before and after the refused one are printed');
        self::assertSame('11,13', $print['skriv'], 'the refused order is not printed (it was: skriv=11,12,13, and formularprint.php stopped at it)');
        self::assertSame('2', $print['ordre_antal'], 'two orders were invoiced');
        self::assertSame(
            "Disse ordrer er ikke faktureret, og deres levering er rullet tilbage:\nOrdre 1012: " . self::NO_RATE,
            self::alertText($res['html']),
            'the user is told which order was refused and why (the page said nothing)'
        );
    }

    public function test_a_posting_that_stops_the_page_leaves_that_order_uncommitted(): void
    {
        $res = $this->request([11, 12, 13], ['valg' => 'ordrer'], [12 => 'exit']);

        self::assertSame(array_merge(
            self::committed(11),
            ['momsupdat 12', 'begin', 'levering 12', 'bogfor 12 (caller owns the transaction)']
        ), $res['calls'], 'order 11 stays committed; order 12 is never committed, so the database rolls its delivery back when the page ends (it was committed before bogfor() ran)');
        self::assertNull(self::printQuery($res['html']), 'the page stops as before');
    }

    public function test_a_failed_write_rolls_the_order_back(): void
    {
        $res = $this->request([11, 12], ['valg' => 'ordrer'], [12 => 'write failed']);

        self::assertSame(array_merge(
            self::committed(11),
            ['momsupdat 12', 'begin', 'levering 12', 'bogfor 12 (caller owns the transaction)', 'rollback', 'genberegn']
        ), $res['calls'], 'an OK with a failed write is not committed');
        self::assertSame('11', self::printQuery($res['html'])['skriv']);
        self::assertStringContainsString('Ordre 1012: Database write failed while posting order 12', (string) self::alertText($res['html']));
    }

    public function test_an_order_levering_refuses_is_not_posted(): void
    {
        $res = $this->request([11, 12], ['valg' => 'ordrer'], [], [12 => 'Manglende leveringsdato']);

        self::assertSame(array_merge(
            self::committed(11),
            ['momsupdat 12', 'begin', 'levering 12', 'rollback', 'genberegn']
        ), $res['calls'], 'bogfor() is not called for an order levering() refused');
        self::assertSame('11', self::printQuery($res['html'])['skriv']);
        self::assertStringContainsString('Ordre 1012: Manglende leveringsdato', (string) self::alertText($res['html']));
    }

    public function test_a_run_without_refusals_shows_no_alert(): void
    {
        $res = $this->request([11, 12], ['valg' => 'ordrer']);

        self::assertSame(array_merge(self::committed(11), self::committed(12), ['genberegn']), $res['calls']);
        self::assertSame('11,12', self::printQuery($res['html'])['skriv']);
        self::assertNull(self::alertText($res['html']));
    }

    public function test_a_refusal_in_the_first_batch_of_ten_is_named_when_the_run_ends(): void
    {
        $orders = range(11, 22);
        $first = $this->request($orders, ['valg' => 'ordrer'], [12 => self::NO_RATE]);

        self::assertNull(self::alertText($first['html']), 'the first batch hands over to the next without an alert');
        self::assertSame(1, preg_match('~content="0;URL=massefakt\.php\?([^"]*)"~', $first['html'], $m), 'ten orders, then the next batch');
        parse_str(html_entity_decode($m[1]), $next);
        self::assertSame('11,13,14,15,16,17,18,19,20', $next['skriv'], 'the refused order is not carried to the print');

        $last = $this->request($orders, $next);

        self::assertSame('11,13,14,15,16,17,18,19,20,21,22', self::printQuery($last['html'])['skriv']);
        self::assertSame('11', self::printQuery($last['html'])['ordre_antal']);
        self::assertSame(
            "Disse ordrer er ikke faktureret, og deres levering er rullet tilbage:\nOrdre 1012: " . self::NO_RATE,
            self::alertText($last['html'])
        );

        $again = $this->request([30], ['valg' => 'ordrer']);
        self::assertNull(self::alertText($again['html']), 'a new run starts without the last run\'s refusals');
    }
}
