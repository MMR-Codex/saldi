<?php
// tests/characterization/soapserver/SoapTempLogFileTest.test.php
//
// SST-1251: three SOAP functions wrote their requests and answers into files with a fixed name in temp/, the
// folder the web server serves: singleselect() and singleinsert() appended the statement, its parts and the
// answer to temp/soap.log, and invoice() rewrote temp/invoice.log with its statements on every call. The
// files were shared by every ledger on the installation, and soap.log grew without limit. Nothing reads them.
// The functions now write no such file and answer as before.
//
// Each function is called as the SOAP server calls it, through support/run_soap_server_function.php, with the
// class's own session (CharacterizationEnv's online row for the test ledger). Made-up data only.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1251 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class SoapTempLogFileTest extends CharacterizationTestCase
{
    /** varer.varenr of the item singleinsert() adds */
    private const ITEM_NO = 'SST-1251SOAP';

    protected function setUp(): void
    {
        self::rows('DELETE FROM varer WHERE varenr = $1', [self::ITEM_NO]);
    }

    protected function tearDown(): void
    {
        self::rows('DELETE FROM varer WHERE varenr = $1', [self::ITEM_NO]);
    }

    /**
     * Call one SOAP function in a child process with the client's string.
     *
     * @return array{returned: ?string, output: string, warnings: list<string>}
     */
    private function call(string $function, string $argument): array
    {
        return $this->runChildJson('run_soap_server_function.php', [$function, json_encode($argument)]);
    }

    /** The size of temp/<name>, -1 when there is no such file. */
    private static function fileSize(string $name): int
    {
        $file = CharacterizationEnv::repoRoot() . '/temp/' . $name;
        clearstatcache(true, $file);
        return is_file($file) ? (int)filesize($file) : -1;
    }

    public function test_singleselect_answers_as_before_and_writes_no_file_in_temp(): void
    {
        $before = self::fileSize('soap.log');
        $count = self::one('SELECT count(*) AS n FROM varer')['n'];

        $result = $this->call('singleselect', CharacterizationEnv::sessionId() . "\tcount(*) from varer");

        $this->assertSame("0\t" . $count, $result['returned'], 'the answer is the count from the ledger');
        $this->assertSame($before, self::fileSize('soap.log'), 'temp/soap.log is not written (-1 = no file)');
    }

    public function test_singleinsert_adds_the_row_as_before_and_writes_no_file_in_temp(): void
    {
        $before = self::fileSize('soap.log');

        $result = $this->call('singleinsert', CharacterizationEnv::sessionId() . "\tvarer (varenr,beskrivelse) values ('" . self::ITEM_NO . "','SST-1251 vare')");

        $row = self::one('SELECT id, beskrivelse FROM varer WHERE varenr = $1', [self::ITEM_NO]);
        $this->assertNotNull($row, 'the item is added');
        $this->assertSame('SST-1251 vare', $row['beskrivelse']);
        $this->assertSame("0\t" . $row['id'], $result['returned'], 'the answer is the new row\'s id');
        $this->assertSame($before, self::fileSize('soap.log'), 'temp/soap.log is not written (-1 = no file)');
    }

    public function test_invoice_writes_no_file_in_temp(): void
    {
        $before = self::fileSize('invoice.log');

        $missing = $this->call('invoice', "\t1");
        $afterMissing = self::fileSize('invoice.log');
        // An order id with no order: the statements run on no rows, and the function stops at the delivery.
        $result = $this->call('invoice', CharacterizationEnv::sessionId() . "\t0");
        $afterSession = self::fileSize('invoice.log');

        $this->assertSame("1\tMissing session ID", $missing['returned']);
        $this->assertNotNull($result['returned'], 'the function returns');
        $this->assertSame(
            ['without a session id' => $before, 'with a session' => $before],
            ['without a session id' => $afterMissing, 'with a session' => $afterSession],
            'temp/invoice.log is not written (-1 = no file)'
        );
    }
}
