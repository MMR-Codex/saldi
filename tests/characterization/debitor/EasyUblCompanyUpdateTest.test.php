<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// tests/characterization/debitor/EasyUblCompanyUpdateTest.test.php
//
// SST-865: before an invoice is sent, debitor/api.php getInvoicesOrder() updates the company at
// EasyUBL once (until settings easyUBL/updatedCompany is set). When EasyUBL refused the update with
// hasEndpointPeppol false ("CVR is already registered in Semantics elsewhere"), the send stopped with
// die() and no log was written, so every later send stopped the same way.
//
// getInvoicesOrder() and updateCompany() live in a page script that talks to EasyUBL, so the two
// blocks are lifted out of the source and run here: the database calls and updateCompany() are
// swapped for a fake, and die() becomes an exception the test can see. No database, no network.
//
// History:
// 20261110 CL/MJ SST-865 Created.
// 20261111 CL/MJ SST-865 The refusal log leaves out the contact and bank details (CodeRabbit).
// 20261118 CL/MMR SST-1003 The other error logs (failed call, NemHandel creation) leave out the contact and bank details too.
// 20261118 CL/MMR SST-1007 An answer that is not 2xx counts as a failed update.
// 20261118 CL/MMR SST-1003 Nested contact and bank details and a bare text answer are kept out of the logs too (Codex).
// 20261118 CL/MMR SST-1003 No text from EasyUBL's answer is logged, only checkable values and the kind and size of the rest (Codex).
// 20261118 CL/MMR SST-1003 Unknown keys are only counted, and codes must be 0-99999 (Codex).
// 20261118 CL/MMR SST-1003 A private number is not kept as a code in another numeric form (Codex).
// 20261118 CL/MMR SST-1003 Digits in an e-mail address do not hide a provider code (Codex).
// 20261118 CL/MMR SST-1038 The success log keeps id and hasEndpointPeppol, not the contact and bank details.
// 20261203 CL/MMR SST-1003 A LATIN9 regnskab's texts are logged readable and masked without PHP warnings, and a failed pattern writes no text (CodeRabbit, PR #1163).
//                 The NemHandel refusal log keeps the HTTP status code (CodeRabbit, PR #1163).
// 20261203 CL/SZ SST-987 (master merge): the refusal log also has the webhook key replaced (easyubl_webhook_redact(), faked here).
// 20261207 CL/SZ SST-987 (master merge): the webhook-key fake is defined in setUp(), as SST-1003's tests run the same log lines, which now call easyubl_webhook_redact().
// 20261223 CL/MMR SST-1006 A 2xx refusal is stored once and logged again only for a new answer or after a failed write.
//                 The notice shows (readable on a LATIN9 regnskab) and goes when accepted, and a non-2xx answer with the flag is no refusal.
//                 updatedCompany is set by updateCompany() under the refusal lock, and a later refusal removes it; same-second error files keep their own names.
final class EasyUblCompanyUpdateTest extends TestCase
{
    private const API = __DIR__ . '/../../../debitor/api.php';

    /** The account's webhook key in the fake settings (SST-987); the page's log files must not contain it. */
    private const WEBHOOK_KEY = 'k3y0123456789abcdef';

    private string $dir = '';

    /**
     * The log helpers (easyUblLogSafe() and friends) are defined once from api.php, as the page does.
     * easyubl_webhook_redact() is faked: the real one (includes/stdFunc/easyUblWebhookKey.php) reads the key
     * from the settings table, and there is no database here.
     */
    protected function setUp(): void
    {
        if (!function_exists('easyubl_webhook_redact')) {
            eval('function easyubl_webhook_redact($text) { return str_replace(\'' . self::WEBHOOK_KEY . '\', \'REDACTED\', (string)$text); }');
        }
        if (!function_exists('easyUblLogSafe')) {
            eval($this->lift('function createCompany(', '    /**' . "\n" . '     * The contact and bank values', '    // Update company data at EasyUBL'));
        }
        if (!function_exists('sst1006FindtekstUtf8')) {
            // SST-1006: the real findtekst_utf8(), on the stand-in findtekst() below.
            $src = (string)file_get_contents(__DIR__ . '/../../../includes/stdFunc/findTxtUtf8.php');
            $start = strpos($src, "\tfunction findtekst_utf8(");
            self::assertNotFalse($start, 'findtekst_utf8() is gone from findTxtUtf8.php');
            eval(strtr(substr($src, $start, (int)strrpos($src, '}') - $start), array('findtekst_utf8(' => 'sst1006FindtekstUtf8(', 'findtekst(' => 'Sst1006Settings::text(')));
        }
        if (!function_exists('sst1006RefusalGet')) {
            // SST-1006: the refusal helpers, with their database and text calls going to the in-memory Sst1006Settings.
            eval(self::refusalNames($this->lift('function updateCompany()', self::REFUSAL_HELPERS, '    // Getting the company id from the database')));
        }
        Sst1006Settings::reset();
        $this->dbEncode = $GLOBALS['db_encode'] ?? null;
        $GLOBALS['db_encode'] = 'UTF8';
    }

    /** $db_encode before the test (SST-1006 tests set it). */
    private ?string $dbEncode = null;

    /** Where the SST-1006 helpers start, after updateCompany(). */
    private const REFUSAL_HELPERS = '    /**' . "\n" . '     * Takes the lock that serialises changes to the stored refusal';

    /** api.php code with the refusal helpers and their database and text calls renamed to the test's stand-ins. */
    private static function refusalNames(string $code): string
    {
        return strtr($code, array(
            'easyUblRefusal' => 'sst1006Refusal',
            'easyUblLogNewFile' => 'sst1006LogNewFile',
            'db_select(' => 'Sst1006Settings::select(',
            'db_fetch_array(' => 'Sst1006Settings::fetch(',
            'db_modify(' => 'Sst1006Settings::modify(',
            'db_escape_string(' => 'Sst1006Settings::escape(',
            'findtekst_utf8(' => 'sst1006FindtekstUtf8(',
        ));
    }

    protected function tearDown(): void
    {
        if ($this->dbEncode === null) {
            unset($GLOBALS['db_encode']);
        } else {
            $GLOBALS['db_encode'] = $this->dbEncode;
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (glob($this->dir . '/temp/sst865/*') ?: array() as $file) {
                unlink($file);
            }
            @rmdir($this->dir . '/temp/sst865');
            @rmdir($this->dir . '/temp');
            @rmdir($this->dir . '/work');
            @rmdir($this->dir);
        }
    }

    /** The source between two code anchors, the first searched from $after on. */
    private function lift(string $after, string $from, string $to): string
    {
        $src = file_get_contents(self::API);
        self::assertNotFalse($src, 'could not read debitor/api.php');
        $start = strpos($src, $after);
        self::assertNotFalse($start, "anchor is gone from api.php: $after");
        $a = strpos($src, $from, $start);
        self::assertNotFalse($a, "anchor is gone from api.php: $from");
        $b = strpos($src, $to, $a);
        self::assertNotFalse($b, "end anchor is gone from api.php: $to");
        return substr($src, $a, $b - $a);
    }

    /**
     * Runs getInvoicesOrder()'s company update for a tenant with a companyID and without
     * updatedCompany, with updateCompany() answering $update.
     *
     * @return array{sent: bool, stopped: string|null, inserts: list<string>, updates: int}
     */
    private function sendWithUpdate(array $update): array
    {
        $block = $this->lift(
            'function getInvoicesOrder(',
            '$query = db_select("SELECT var_value FROM settings WHERE var_name = \'updatedCompany\'',
            '$companyID = getCompanyID();'
        );
        $code = strtr($block, array(
            'db_select(' => '$fake->select(',
            'db_num_rows(' => '$fake->numRows(',
            'db_modify(' => '$fake->modify(',
            'updateCompany()' => '$fake->updateCompany()',
            'die(' => 'throw new RuntimeException(',
        ));
        $fake = new class ($update) {
            public array $inserts = array();
            public int $updates = 0;

            public function __construct(private array $update)
            {
            }

            public function select(string $sql, string $where): string
            {
                return $sql;
            }

            /** No updatedCompany yet, a companyID already. */
            public function numRows(string $sql): int
            {
                return str_contains($sql, "'companyID'") ? 1 : 0;
            }

            public function modify(string $sql, string $where): bool
            {
                $this->inserts[] = $sql;
                return true;
            }

            public function updateCompany(): array
            {
                $this->updates++;
                return $this->update;
            }
        };
        $stopped = null;
        try {
            eval($code);
        } catch (RuntimeException $e) {
            $stopped = $e->getMessage();
        }
        return array('sent' => $stopped === null, 'stopped' => $stopped, 'inserts' => $fake->inserts, 'updates' => $fake->updates);
    }

    public function testARefusedCompanyUpdateNoLongerStopsTheInvoice(): void
    {
        $out = $this->sendWithUpdate(array(
            'success' => false,
            'message' => 'CVR is already registered in Semantics elsewhere, you have to cancel that first.',
            'response' => array('hasEndpointPeppol' => false),
        ));

        self::assertTrue($out['sent'], 'the send stopped with: ' . (string)$out['stopped']);
        self::assertSame(1, $out['updates']);
        self::assertSame(array(), $out['inserts'], 'updatedCompany stays unset, so the update is tried again next time');
    }

    public function testAFailedUpdateCallDoesNotStopTheInvoiceEither(): void
    {
        $out = $this->sendWithUpdate(array('success' => false, 'message' => 'Error updating company: Operation timed out'));

        self::assertTrue($out['sent'], 'the send stopped with: ' . (string)$out['stopped']);
        self::assertSame(array(), $out['inserts']);
    }

    public function testASuccessfulUpdateIsRecordedByUpdateCompany(): void
    {
        $out = $this->sendWithUpdate(array('success' => true, 'companyId' => 'c-1', 'response' => array('hasEndpointPeppol' => true)));

        self::assertTrue($out['sent']);
        self::assertSame(1, $out['updates']);
        self::assertSame(array(), $out['inserts'], 'SST-1006: updateCompany() sets updatedCompany itself, under the refusal lock (see testAnAcceptanceSetsOneMarkerAndALaterRefusalRemovesIt)');
    }

    /** The hasEndpointPeppol false branch of updateCompany() keeps EasyUBL's answer in temp/<db>/. */
    public function testARefusedUpdateLeavesEasyUblsAnswerInTemp(): void
    {
        $branch = $this->lift(
            'function updateCompany()',
            '$timestamp = date("Y-m-d-H-i-s");',
            '// Save successful response in temp folder for debugging'
        );
        $this->dir = sys_get_temp_dir() . '/sst865_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/temp/sst865', 0777, true);
        mkdir($this->dir . '/work');
        $cwd = getcwd();
        chdir($this->dir . '/work'); # the page writes to ../temp/$db
        try {
            $db = 'sst865';
            $ch = curl_init();
            $httpCode = 200;
            $data = array('name' => 'Testfirma ApS', 'cvr' => 'DK12345674', 'registerAsRecipient' => true,
                'webhookUrl' => 'https://example.test/sz/debitor/easyUBL.php?key=' . self::WEBHOOK_KEY,
                'defaultContact' => array('email' => 'bogholder@testfirma.example', 'sms' => '+4512345678'),
                'payment' => array('bankAccount' => '1234-0012345678'));
            $response = array('hasEndpointPeppol' => false, 'id' => 'c-1', 'defaultContact' => array('email' => 'bogholder@testfirma.example'));
            $result = (function () use ($branch, $db, $ch, $httpCode, $data, $response) {
                return eval(self::refusalNames($branch));
            })();
        } finally {
            chdir((string)$cwd);
        }

        self::assertFalse($result['success']);
        $logs = glob($this->dir . '/temp/sst865/Update-company-error-*.json') ?: array();
        self::assertCount(1, $logs, 'no Update-company-error file was written');
        $log = (string)file_get_contents($logs[0]);
        self::assertStringContainsString('"hasEndpointPeppol":false', $log, "EasyUBL's answer is in the file");
        self::assertStringContainsString('"registerAsRecipient":true', $log, 'and what was sent');
        self::assertStringNotContainsString('bogholder@testfirma.example', $log, 'no contact e-mail: temp/ is under the web root');
        self::assertStringNotContainsString('+4512345678', $log, 'no phone number');
        self::assertStringNotContainsString('1234-0012345678', $log, 'no bank account');
        self::assertStringNotContainsString(self::WEBHOOK_KEY, $log, 'no webhook key (SST-987)');
    }

    /** Sent data and an answer that both carry the contact and bank details. */
    private const DATA = array('name' => 'Testfirma ApS', 'cvr' => 'DK12345674', 'registerAsRecipient' => true,
        'defaultContact' => array('email' => 'bogholder@testfirma.example', 'sms' => '+4512345678'),
        'payment' => array('bankAccount' => '1234-0012345678', 'bankRegNo' => '12'));

    private function assertNoPrivateDetails(string $log): void
    {
        self::assertStringNotContainsString('bogholder@testfirma.example', $log, 'no contact e-mail: temp/ is under the web root');
        self::assertStringNotContainsString('+4512345678', $log, 'no phone number');
        self::assertStringNotContainsString('1234-0012345678', $log, 'no bank account');
        self::assertStringNotContainsString('12340012345678', $log, 'no bank account as a number');
        self::assertStringContainsString('"registerAsRecipient":true', $log, 'what was sent is still there');
    }

    /** A temp dir with temp/sst865 and a work dir the page code runs in (it writes to ../temp/$db). */
    private function tempDir(): string
    {
        $this->dir = sys_get_temp_dir() . '/sst865_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/temp/sst865', 0777, true);
        mkdir($this->dir . '/work');
        return $this->dir;
    }

    /**
     * Runs updateCompany() from the EasyUBL answer on: its error branches, or null when it gets past them
     * (the success path). Returns the result and the Update-company-error files written.
     *
     * @return array{result: mixed, logs: list<string>}
     */
    private function runUpdateBranches(int $httpCode, mixed $response, array $data = self::DATA): array
    {
        $branch = $this->lift(
            'function updateCompany()',
            '$timestamp = date("Y-m-d-H-i-s");',
            '// Save successful response in temp folder for debugging'
        );
        $this->tempDir();
        $cwd = getcwd();
        chdir($this->dir . '/work');
        try {
            $db = 'sst865';
            $ch = curl_init();
            $result = (function () use ($branch, $db, $ch, $httpCode, $data, $response) {
                return eval(self::refusalNames($branch));
            })();
        } finally {
            chdir((string)$cwd);
        }
        $logs = array_map(fn (string $f): string => (string)file_get_contents($f), glob($this->dir . '/temp/sst865/Update-company-error-*.json') ?: array());
        return array('result' => $result, 'logs' => $logs);
    }

    public function testAFailedUpdateCallLogsWithoutContactOrBankDetails(): void
    {
        $out = $this->runUpdateBranches(500, array('errorNumber' => 7, 'error' => 'boom', 'defaultContact' => array('email' => 'bogholder@testfirma.example')));

        self::assertFalse($out['result']['success']);
        self::assertCount(1, $out['logs']);
        self::assertStringContainsString('"errorNumber":7', $out['logs'][0], "EasyUBL's answer is in the file");
        $this->assertNoPrivateDetails($out['logs'][0]);
    }

    public function testAnHttpErrorWithoutErrorFieldsCountsAsAFailedUpdate(): void
    {
        foreach (array(401, 500, 503) as $code) {
            $out = $this->runUpdateBranches($code, array('title' => 'Unauthorized', 'payment' => array('bankAccount' => '1234-0012345678')));

            self::assertIsArray($out['result'], "HTTP $code is not treated as success");
            self::assertFalse($out['result']['success'], "HTTP $code");
            self::assertStringContainsString((string)$code, $out['result']['message']);
            self::assertCount(1, $out['logs'], "HTTP $code is logged like the other failures");
            self::assertStringContainsString('"status code":' . $code, $out['logs'][0]);
            self::assertStringContainsString('"title":"[text, 12 characters]"', $out['logs'][0], 'the field is there, its text is not');
            $this->assertNoPrivateDetails($out['logs'][0]);
            $this->tearDown();
        }
    }

    public function testA2xxAnswerWithoutErrorFieldsStillSucceeds(): void
    {
        $out = $this->runUpdateBranches(200, array('id' => 'c-1', 'hasEndpointPeppol' => true));

        self::assertNull($out['result'], 'no error branch is taken: updateCompany() goes on to the success path');
        self::assertSame(array(), $out['logs']);
    }

    /**
     * Runs the two error branches of the NemHandel creation (getCompanyID() without a companyID). Their
     * exit becomes a return, the alert is caught.
     *
     * @return list<string> the Create-in-nemhandel-error files written
     */
    private function runNemHandelBranches(int $httpCode, mixed $response): array
    {
        $branch = $this->lift(
            '"https://easyubl.net/api/Company/Update/$guid"',
            '$timestamp = date("Y-m-d-H-i-s");',
            '}else{'
        );
        $code = str_replace('exit;', 'return "exit";', $branch) . '}';
        $this->tempDir();
        $cwd = getcwd();
        chdir($this->dir . '/work');
        ob_start();
        try {
            $db = 'sst865';
            $ch = curl_init();
            $data = self::DATA;
            (function () use ($code, $db, $ch, $httpCode, $data, $response) {
                return eval($code);
            })();
        } finally {
            ob_end_clean();
            chdir((string)$cwd);
        }
        return array_map(fn (string $f): string => (string)file_get_contents($f), glob($this->dir . '/temp/sst865/Create-in-nemhandel-error-*.json') ?: array());
    }

    public function testAFailedNemHandelCreationLogsWithoutContactOrBankDetails(): void
    {
        $logs = $this->runNemHandelBranches(0, null);

        self::assertCount(1, $logs);
        $this->assertNoPrivateDetails($logs[0]);
    }

    public function testARefusedNemHandelCreationLogsEasyUblsAnswerWithoutContactOrBankDetails(): void
    {
        $logs = $this->runNemHandelBranches(400, array('companyID' => '00000000-0000-0000-0000-000000000000', 'title' => 'Bad Request',
            'defaultContact' => array('email' => 'bogholder@testfirma.example'), 'payment' => array('bankAccount' => '1234-0012345678')));

        self::assertCount(1, $logs);
        self::assertStringContainsString('"title":"[text, 11 characters]"', $logs[0], "EasyUBL's answer is described in the file");
        self::assertStringContainsString('"status code":400', $logs[0], 'the locally observed HTTP status is kept');
        $this->assertNoPrivateDetails($logs[0]);
    }

    public function testANemHandelCreationFailureKeepsTheHttpStatus(): void
    {
        $logs = $this->runNemHandelBranches(503, array('companyID' => '00000000-0000-0000-0000-000000000000', 'title' => 'Service Unavailable'));
        $log = json_decode((string)strtok($logs[0], "\n"), true);

        self::assertCount(1, $logs);
        self::assertSame(503, $log['status code'], 'a 503 can be told from a 400 refusal');
        self::assertSame('00000000-0000-0000-0000-000000000000', $log['response']['companyID']);
        self::assertSame('[text, 19 characters]', $log['response']['title']);
        $this->assertNoPrivateDetails($logs[0]);
    }

    /** A company object nested in the answer, as EasyUBL returns it, with the same contact and bank details. */
    private const NESTED = array('company' => array('id' => 'c-1', 'name' => 'Testfirma ApS',
        'defaultContact' => array('email' => 'bogholder@testfirma.example', 'sms' => '+4512345678'),
        'payment' => array('bankAccount' => '1234-0012345678')));

    public function testNestedDetailsInA401AnswerAreKeptOutOfTheLog(): void
    {
        $out = $this->runUpdateBranches(401, self::NESTED);

        self::assertFalse($out['result']['success']);
        self::assertCount(1, $out['logs']);
        self::assertStringContainsString('"status code":401', $out['logs'][0]);
        self::assertStringContainsString('"otherFields":1', $out['logs'][0], 'the company object is left out, only counted');
        $this->assertNoPrivateDetails($out['logs'][0]);
    }

    public function testNestedDetailsInAnErrorAnswerAreKeptOutOfTheLog(): void
    {
        $out = $this->runUpdateBranches(500, array('error' => 'Internal error', 'echo' => self::NESTED));

        self::assertFalse($out['result']['success']);
        self::assertStringContainsString('"error":"[text, 14 characters]"', $out['logs'][0]);
        $this->assertNoPrivateDetails($out['logs'][0]);
    }

    public function testATextAnswerThatEchoesTheDetailsIsMaskedInTheLog(): void
    {
        $out = $this->runUpdateBranches(401, 'Unauthorized for bogholder@testfirma.example (+4512345678), account 1234-0012345678, other@example.org');

        self::assertFalse($out['result']['success']);
        self::assertStringContainsString('"response":"[text, 102 characters]"', $out['logs'][0], 'a text answer is logged by its length');
        self::assertStringNotContainsString('other@example.org', $out['logs'][0], 'no e-mail address at all');
        $this->assertNoPrivateDetails($out['logs'][0]);
    }

    public function testNestedDetailsInARefusedNemHandelCreationAreKeptOutOfTheLog(): void
    {
        $logs = $this->runNemHandelBranches(400, array('companyID' => '00000000-0000-0000-0000-000000000000') + self::NESTED);

        self::assertCount(1, $logs);
        self::assertStringContainsString('"companyID":"00000000-0000-0000-0000-000000000000"', $logs[0], 'the error field is kept');
        $this->assertNoPrivateDetails($logs[0]);
    }

    public function testANumericEchoOfTheBankAccountIsKeptOutOfTheLog(): void
    {
        $data = self::DATA;
        $data['payment']['bankAccount'] = '12340012345678';
        $logs = array();
        foreach (array(array('accountNumber' => 12340012345678, 'title' => 'Bad'), array('code' => 12340012345678, 'title' => 'Bad')) as $answer) {
            $out = $this->runUpdateBranches(400, $answer, $data);
            $logs[] = $out['logs'][0];
            $this->tearDown();
        }

        foreach ($logs as $log) {
            self::assertStringContainsString('"title":"[text, 3 characters]"', $log);
            self::assertStringNotContainsString('12340012345678', $log, 'neither in an unknown field nor in a kept one');
        }
    }

    public function testAnEMailUsedAsAKeyIsKeptOutOfTheLog(): void
    {
        $out = $this->runUpdateBranches(422, array('title' => 'Validation', 'errors' => array('bogholder@testfirma.example' => array('already used'))));

        self::assertStringContainsString('"errors":"[1 entries]"', $out['logs'][0], 'a map in an error field is logged by its size');
        $this->assertNoPrivateDetails($out['logs'][0]);
    }

    public function testNoTextFromTheAnswerReachesTheLog(): void
    {
        // Codex round 3: a prefixed account, a short bank value inside a message and a phone number without +45.
        $out = $this->runUpdateBranches(400, array('code' => '12', 'errorNumber' => 7, 'hasEndpointPeppol' => false,
            'message' => 'Reg. 12 konto DK1234-0012345678 refused, ring 12345678',
            'detail' => 'acct:12340012345678', 'id' => 'c1d2e3f4-0000-4000-8000-000000000001'));
        $log = $out['logs'][0];

        self::assertStringContainsString('"errorNumber":7', $log, 'a short numeric code is kept');
        self::assertStringContainsString('"hasEndpointPeppol":false', $log, 'the refusal flag is kept');
        self::assertStringContainsString('"id":"c1d2e3f4-0000-4000-8000-000000000001"', $log, 'a GUID id is kept');
        self::assertStringContainsString('"code":"[text, 2 characters]"', $log, 'the private bank value 12 is not kept as a code');
        self::assertStringContainsString('"message":"[text, ', $log);
        foreach (array('DK1234-0012345678', '0012345678', '12345678', 'Reg. 12', 'acct') as $text) {
            self::assertStringNotContainsString($text, $log, "no text from the answer: $text");
        }
    }

    public function testUnknownKeysAreCountedNotWrittenAndCannotOverwriteTheCount(): void
    {
        foreach (array(
            array('otherFields' => 'bogholder@testfirma.example', 'title' => 'Bad', 'bogholder@testfirma.example' => 1),
            array('bogholder@testfirma.example' => 1, 'title' => 'Bad', 'otherFields' => 'bogholder@testfirma.example'),
        ) as $answer) {
            $out = $this->runUpdateBranches(400, $answer);

            self::assertFalse($out['result']['success']);
            self::assertCount(1, $out['logs']);
            self::assertStringContainsString('"otherFields":2', $out['logs'][0], 'both unknown keys counted, whatever the order');
            self::assertStringContainsString('"title":"[text, 3 characters]"', $out['logs'][0]);
            $this->assertNoPrivateDetails($out['logs'][0]);
            $this->tearDown();
        }
    }

    public function testACodeOutsideTheCodeRangeIsNotWritten(): void
    {
        $out = $this->runUpdateBranches(400, array('errorNumber' => 12340012345678, 'status' => -5, 'code' => 404));

        self::assertStringContainsString('"errorNumber":"[number]"', $out['logs'][0], 'an out-of-range integer is summarized');
        self::assertStringContainsString('"status":"[number]"', $out['logs'][0]);
        self::assertStringContainsString('"code":404', $out['logs'][0], 'a code in range is kept');
        self::assertStringContainsString('"status code":400', $out['logs'][0], 'the locally observed HTTP status is kept');
        self::assertStringNotContainsString('12340012345678', $out['logs'][0]);
    }

    public function testAPrivateNumberIsNotKeptInAnotherNumericForm(): void
    {
        $data = self::DATA;
        $data['payment']['bankRegNo'] = '0042';
        foreach (array('0042', '042', 42, '42') as $echo) {
            $out = $this->runUpdateBranches(400, array('code' => $echo, 'errorNumber' => 404), $data);
            $log = json_decode(strtok($out['logs'][0], "\n"), true);

            self::assertFalse($out['result']['success']);
            self::assertNotSame(42, $log['response']['code'], 'code ' . var_export($echo, true) . ' is the private 0042');
            self::assertIsString($log['response']['code'], 'it is summarized');
            self::assertSame(404, $log['response']['errorNumber'], 'an ordinary code is still kept');
            self::assertSame(400, $log['status code']);
            $this->tearDown();
        }
    }

    public function testDigitsInAnEMailAddressDoNotHideAProviderCode(): void
    {
        $data = self::DATA;
        $data['defaultContact']['email'] = 'regnskab404@testfirma.example';
        $data['payment']['bankRegNo'] = '0042';
        $out = $this->runUpdateBranches(400, array('code' => 404, 'errorNumber' => 42), $data);
        $log = json_decode(strtok($out['logs'][0], "\n"), true);

        self::assertSame(404, $log['response']['code'], 'the e-mail address is not a number, so code 404 is kept');
        self::assertIsString($log['response']['errorNumber'], 'the bank reg. no. 0042 is still not kept as 42');
        self::assertSame(400, $log['status code']);
        self::assertStringNotContainsString('regnskab404@testfirma.example', $out['logs'][0]);
    }

    public function testTheSuccessLogHasNoContactOrBankDetails(): void
    {
        $branch = $this->lift(
            'function updateCompany()',
            '$timestamp = date("Y-m-d-H-i-s");',
            self::REFUSAL_HELPERS
        );
        $branch = substr($branch, 0, (int)strrpos($branch, '}')); # up to the end of updateCompany()
        $this->tempDir();
        $cwd = getcwd();
        chdir($this->dir . '/work');
        try {
            $db = 'sst865';
            $ch = curl_init();
            $httpCode = 200;
            $data = self::DATA;
            $companyId = 'c1d2e3f4-0000-4000-8000-000000000001';
            $response = array('id' => $companyId, 'hasEndpointPeppol' => true, 'name' => 'Testfirma ApS',
                'defaultContact' => array('email' => 'bogholder@testfirma.example', 'sms' => '+4512345678'),
                'payment' => array('bankAccount' => '1234-0012345678'), 'note' => 'ring +4512345678');
            $result = (function () use ($branch, $db, $ch, $httpCode, $data, $response, $companyId) {
                return eval(self::refusalNames($branch));
            })();
        } finally {
            chdir((string)$cwd);
        }

        self::assertTrue($result['success']);
        self::assertSame($response, $result['response'], 'the caller still gets the whole answer');
        $logs = glob($this->dir . '/temp/sst865/Update-company-success-*.json') ?: array();
        self::assertCount(1, $logs);
        $log = (string)file_get_contents($logs[0]);
        self::assertStringContainsString('"id":"' . $companyId . '"', $log);
        self::assertStringContainsString('"hasEndpointPeppol":true', $log);
        self::assertStringNotContainsString('bogholder@testfirma.example', $log);
        self::assertStringNotContainsString('4512345678', $log);
        self::assertStringNotContainsString('1234-0012345678', $log);
        self::assertSame(array(), glob($this->dir . '/temp/sst865/Update-company-error-*.json') ?: array());
    }

    /** What a LATIN9 regnskab sends: its database texts are ISO-8859-15 bytes (ø = \xf8), not UTF-8. */
    private const LATIN9 = array('name' => 'Testfirma ApS', 'cvr' => 'DK12345674', 'registerAsRecipient' => true,
        'defaultAddress' => array('cityName' => "S\xf8nderborg", 'streetName' => "Ved \xc5en"),
        'note' => "Konto i Testbanken S\xf8nderjylland, ring +4512345678",
        'defaultContact' => array('email' => 'bogholder@testfirma.example', 'sms' => '+4512345678'),
        'payment' => array('bankName' => "Testbanken S\xf8nderjylland", 'bankAccount' => '1234-0012345678', 'bankRegNo' => '12'));

    public function testALatin9RegnskabIsLoggedReadableAndMasked(): void
    {
        $notices = array();
        set_error_handler(function (int $no, string $text) use (&$notices): bool {
            $notices[] = $text;
            return true;
        });
        try {
            $out = $this->runUpdateBranches(401, array('title' => 'Unauthorized'), self::LATIN9);
        } finally {
            restore_error_handler();
        }

        self::assertSame(array(), $notices, 'no preg_replace() warnings or null deprecations');
        self::assertFalse($out['result']['success']);
        self::assertCount(1, $out['logs']);
        $sent = json_decode((string)substr($out['logs'][0], strpos($out['logs'][0], "\n") + 1), true);
        self::assertIsArray($sent, 'the sent data is written as JSON, not lost');
        self::assertSame('Testfirma ApS', $sent['name'], 'texts are not logged empty');
        self::assertSame('Sønderborg', $sent['defaultAddress']['cityName'], 'converted to UTF-8, nothing lost');
        self::assertSame('Ved Åen', $sent['defaultAddress']['streetName']);
        self::assertSame('Konto i [removed], ring [removed]', $sent['note'], 'the LATIN9 bank name is masked inside a text too');
        self::assertStringNotContainsString('Testbanken', $out['logs'][0], 'no bank name, in either encoding');
        $this->assertNoPrivateDetails($out['logs'][0]);
    }

    public function testAFailedMaskingPatternWritesNoText(): void
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1'); # preg_replace() gives up and returns null
        try {
            $masked = @easyUblMaskValue('Konto 1234-0012345678 hos bogholder@testfirma.example', array('1234-0012345678'));
        } finally {
            ini_set('pcre.jit', (string)$jit);
            ini_set('pcre.backtrack_limit', (string)$limit);
        }

        self::assertSame('[text, 53 characters]', $masked, 'only the size, never the unmasked text or null');
    }

    /** EasyUBL's refusal of the company update, as SST-865 saw it. */
    private const REFUSAL = array('hasEndpointPeppol' => false, 'id' => 'c1d2e3f4-0000-4000-8000-000000000001');

    /**
     * Runs updateCompany() from the EasyUBL answer to its end (every outcome) in the temp dir, with the SST-1006
     * helpers on the in-memory settings. Several calls share one temp dir.
     *
     * @return array<string, mixed> updateCompany()'s result.
     */
    private function runWholeUpdate(int $httpCode, mixed $response, array $data = self::DATA): array
    {
        $branch = $this->lift('function updateCompany()', '$timestamp = date("Y-m-d-H-i-s");', self::REFUSAL_HELPERS);
        $branch = substr($branch, 0, (int)strrpos($branch, '}')); # up to the end of updateCompany()
        if ($this->dir === '') {
            $this->tempDir();
        }
        $cwd = getcwd();
        chdir($this->dir . '/work');
        try {
            $db = 'sst865';
            $ch = curl_init();
            $companyId = 'c1d2e3f4-0000-4000-8000-000000000001';
            return (function () use ($branch, $db, $ch, $httpCode, $data, $response, $companyId) {
                return eval(self::refusalNames($branch));
            })();
        } finally {
            chdir((string)$cwd);
        }
    }

    /** @return list<string> The Update-company-error files written so far. */
    private function errorFiles(): array
    {
        return glob($this->dir . '/temp/sst865/Update-company-error-*.json') ?: array();
    }

    public function testARepeatedRefusalIsStoredOnceAndWritesNoNewFile(): void
    {
        $this->runWholeUpdate(200, self::REFUSAL);
        $first = sst1006RefusalGet();
        $this->runWholeUpdate(200, self::REFUSAL);
        $this->runWholeUpdate(200, self::REFUSAL, array('name' => 'Testfirma Nyt Navn ApS') + self::DATA);

        self::assertNotNull($first, 'the refusal is stored on the regnskab');
        self::assertTrue($first['logged']);
        self::assertCount(1, $this->errorFiles(), 'the same answer three times, also after a change in what was sent, writes one file');
        self::assertSame($first['since'], sst1006RefusalGet()['since'], 'since stays at the first refusal');
        self::assertCount(1, Sst1006Settings::$rows, 'one settings row');
        self::assertSame(array('fingerprint', 'since', 'last', 'logged'), array_keys((array)json_decode(Sst1006Settings::$rows[0], true)), 'only a hash and times are stored, no text from the answer');
    }

    public function testADifferentReasonOfTheSameLengthIsANewAnswer(): void
    {
        $this->runWholeUpdate(200, self::REFUSAL + array('title' => 'Endpoint registered at provider A'));
        $this->runWholeUpdate(200, self::REFUSAL + array('title' => 'Endpoint registered at provider B'));

        self::assertCount(2, $this->errorFiles(), 'each answer keeps its own file, also within the same second');
        self::assertStringNotContainsString('provider', Sst1006Settings::$rows[0], 'the reason text is not stored');
    }

    public function testARefusalWhoseFileCouldNotBeWrittenIsLoggedOnTheNextSend(): void
    {
        $this->tempDir();
        rmdir($this->dir . '/temp/sst865');
        $warnings = array();
        set_error_handler(function (int $no, string $text) use (&$warnings): bool {
            $warnings[] = $text;
            return true;
        });
        try {
            $this->runWholeUpdate(200, self::REFUSAL);
        } finally {
            restore_error_handler();
        }
        self::assertNotSame(array(), $warnings, 'the missing folder gives the PHP warning, as file_put_contents() did');
        self::assertFalse(sst1006RefusalGet()['logged'], 'the refusal is stored as not logged');

        mkdir($this->dir . '/temp/sst865');
        $this->runWholeUpdate(200, self::REFUSAL);
        self::assertCount(1, $this->errorFiles(), 'the same answer is logged once the folder is back');
        self::assertTrue(sst1006RefusalGet()['logged']);

        $this->runWholeUpdate(200, self::REFUSAL);
        self::assertCount(1, $this->errorFiles(), 'and not again after that');
    }

    public function testTheNoticeShowsWhileRefusedAndGoesWhenAccepted(): void
    {
        self::assertSame('', sst1006RefusalNotice(1), 'no notice without a refusal');

        $refused = $this->runWholeUpdate(200, self::REFUSAL);
        $notice = sst1006RefusalNotice(1);

        self::assertFalse($refused['success']);
        self::assertStringContainsString('alert-warning', $notice);
        $shown = date('d-m-Y H:i', (int)strtotime(sst1006RefusalGet()['last']));
        self::assertStringContainsString('oplysninger hos EasyUBL (senest ' . $shown . '), bekræftede EasyUBL ikke', $notice, 'the text with the time filled in');
        self::assertStringNotContainsString('%s', $notice);
        self::assertSame(array('einvoice.company_update_refused'), Sst1006Settings::$textKeys, 'looked up by its key');

        $accepted = $this->runWholeUpdate(200, array('hasEndpointPeppol' => true, 'id' => 'c1d2e3f4-0000-4000-8000-000000000001'));

        self::assertTrue($accepted['success'], 'updateCompany() succeeds, so getInvoicesOrder() sets updatedCompany as before');
        self::assertNull(sst1006RefusalGet(), 'the stored refusal is removed');
        self::assertSame('', sst1006RefusalNotice(1), 'and the notice is gone');
    }

    public function testTheNoticeIsReadableOnALatin9Regnskab(): void
    {
        $GLOBALS['db_encode'] = 'LATIN9';
        $this->runWholeUpdate(200, self::REFUSAL);
        $notice = sst1006RefusalNotice(1);

        self::assertTrue(mb_check_encoding($notice, 'UTF-8'));
        self::assertStringContainsString('Bemærk: Da Saldi opdaterede', $notice, 'not an empty alert');
        self::assertStringContainsString('bekræftede EasyUBL ikke', $notice);
        self::assertStringContainsString('En mulig årsag', $notice);
    }

    public function testANon2xxAnswerIsNoRefusal(): void
    {
        $flagged = $this->runWholeUpdate(500, array('hasEndpointPeppol' => false));
        $plain = $this->runWholeUpdate(503, array('title' => 'Server error'));

        self::assertSame('Error updating company: EasyUBL answered HTTP 500', $flagged['message'], 'a 500 with the flag is an HTTP failure');
        self::assertSame('Error updating company: EasyUBL answered HTTP 503', $plain['message']);
        self::assertNull(sst1006RefusalGet(), 'only a 2xx answer with hasEndpointPeppol false is stored as a refusal');
        self::assertSame('', sst1006RefusalNotice(1));
        self::assertGreaterThanOrEqual(1, count($this->errorFiles()), 'the failures are logged as before');
    }

    public function testTwoStoredRowsAreReadNewestFirstAndReplacedByOne(): void
    {
        Sst1006Settings::$rows = array(
            '{"fingerprint":"a","since":"2026-12-01 10:00","last":"2026-12-01 10:00","logged":true}',
            '{"fingerprint":"b","since":"2026-12-02 10:00","last":"2026-12-02 10:00","logged":true}',
        );
        self::assertSame('b', sst1006RefusalGet()['fingerprint'], 'the newest row is read');

        $this->runWholeUpdate(200, self::REFUSAL);

        self::assertCount(1, Sst1006Settings::$rows, 'a save leaves one row');
    }

    public function testTheStoredRefusalOnlyChangesUnderTheLock(): void
    {
        $this->runWholeUpdate(200, self::REFUSAL);
        $this->runWholeUpdate(200, self::REFUSAL);
        $this->runWholeUpdate(200, array('hasEndpointPeppol' => true, 'id' => 'c1d2e3f4-0000-4000-8000-000000000001'));

        self::assertSame(3, Sst1006Settings::$locks, 'each refusal and the acceptance take the lock');
        self::assertSame(0, Sst1006Settings::$held, 'and release it');
        self::assertSame(array(), Sst1006Settings::$unlockedWrites, 'no settings write without the lock');
    }

    public function testWithoutTheLockTheRefusalIsLoggedAsBefore(): void
    {
        Sst1006Settings::$markers = 1;
        Sst1006Settings::$lockFails = true;
        $first = $this->runWholeUpdate(200, self::REFUSAL);
        $this->runWholeUpdate(200, self::REFUSAL);

        self::assertFalse($first['success']);
        self::assertCount(2, $this->errorFiles(), 'every refusal is logged, as before SST-1006');
        self::assertSame(array(), Sst1006Settings::$rows, 'the stored refusal is left alone');
        self::assertSame(1, Sst1006Settings::$markers, 'and updatedCompany too');
        self::assertSame(array(), Sst1006Settings::$unlockedWrites, 'no settings write without the lock');
    }

    public function testWithoutTheLockAnAcceptanceChangesNothingAndIsTriedAgain(): void
    {
        Sst1006Settings::$rows = array('{"fingerprint":"a","since":"2026-12-01 10:00","last":"2026-12-01 10:00","logged":true}');
        Sst1006Settings::$lockFails = true;

        $out = $this->runWholeUpdate(200, array('hasEndpointPeppol' => true, 'id' => 'c1d2e3f4-0000-4000-8000-000000000001'));

        self::assertFalse($out['success'], 'not counted as done, so updatedCompany stays unset and the next send tries again');
        self::assertStringContainsString('could not be recorded', $out['message']);
        self::assertCount(1, Sst1006Settings::$rows, 'the stored refusal is not deleted without the lock');
        self::assertSame(0, Sst1006Settings::$markers);
        self::assertSame(array(), Sst1006Settings::$unlockedWrites);
    }

    public function testAnAcceptanceSetsOneMarkerAndALaterRefusalRemovesIt(): void
    {
        $accept = array('hasEndpointPeppol' => true, 'id' => 'c1d2e3f4-0000-4000-8000-000000000001');
        $this->runWholeUpdate(200, $accept);
        $this->runWholeUpdate(200, $accept);
        self::assertSame(1, Sst1006Settings::$markers, 'two acceptances leave one updatedCompany row');

        $this->runWholeUpdate(200, self::REFUSAL); # e.g. a slow reply to a send that started before the acceptance
        self::assertSame(0, Sst1006Settings::$markers, 'the later refusal removes updatedCompany, so the next send updates again');
        self::assertNotNull(sst1006RefusalGet());

        $this->runWholeUpdate(200, $accept);
        self::assertSame(1, Sst1006Settings::$markers);
        self::assertNull(sst1006RefusalGet(), 'and its acceptance removes the refusal and the notice');
        self::assertSame('', sst1006RefusalNotice(1));
    }

    public function testErrorFilesInTheSameSecondKeepTheirOwnNames(): void
    {
        $this->runWholeUpdate(200, self::REFUSAL);
        $this->runWholeUpdate(500, array('title' => 'Server error'));
        $this->runWholeUpdate(200, array('errorNumber' => 7, 'error' => 'boom'));
        $this->runWholeUpdate(200, self::REFUSAL);

        $logs = array_map(fn (string $f): string => (string)file_get_contents($f), $this->errorFiles());
        self::assertCount(3, $logs, 'refusal, HTTP failure and transport error each keep a file; the repeated refusal adds none');
        $statuses = array_map(fn (string $log): mixed => json_decode(strtok($log, "\n"), true)['status code'] ?? null, $logs);
        sort($statuses);
        self::assertSame(array(200, 200, 500), $statuses, 'the refusal file was not overwritten by the later error');
    }

    public function testPeppolPhpLooksTheNoticeUpBeforeTheHtml(): void
    {
        $page = (string)file_get_contents(__DIR__ . '/../../../debitor/peppol.php');
        $lookup = strpos($page, '$refusalNotice = easyUblRefusalNotice($sprog_id ?? 1);');
        $html = strpos($page, '<!DOCTYPE html>');

        self::assertNotFalse($lookup);
        self::assertNotFalse($html);
        self::assertLessThan($html, $lookup, 'looked up before the HTML');
        self::assertGreaterThan((int)strrpos(substr($page, 0, (int)$html), 'exit;'), $lookup, 'after the send-and-redirect branches');
        self::assertMatchesRegularExpression('/<div class="container">\s*<\?php echo \$refusalNotice;/', $page);
    }

    public function testTheTextIsSeededByKeyInAllThreeLanguages(): void
    {
        $rows = array_filter(
            file(__DIR__ . '/../../../importfiler/tekster_keyed.tsv', FILE_IGNORE_NEW_LINES) ?: array(),
            fn (string $line): bool => str_starts_with($line, "einvoice.company_update_refused\t")
        );

        self::assertCount(1, $rows);
        $texts = explode("\t", (string)reset($rows));
        self::assertCount(4, $texts);
        foreach (array_slice($texts, 1) as $text) {
            self::assertSame(1, substr_count($text, '%s'), 'each language has the time once');
        }
    }
}

/**
 * In-memory settings rows easyUBL/updateCompanyRefused and updatedCompany, the advisory lock and findtekst() for the SST-1006 helpers.
 * Like the real findtekst(), text() returns the text in the database encoding ($db_encode).
 */
final class Sst1006Settings
{
    /** @var list<string> var_value of the stored rows, oldest first. */
    public static array $rows = array();
    public static int $held = 0;
    public static int $locks = 0;
    public static bool $lockFails = false;
    /** @var list<string> */
    public static array $unlockedWrites = array();
    /** @var list<string> */
    public static array $textKeys = array();
    /** Number of updatedCompany rows. */
    public static int $markers = 0;

    public static function reset(): void
    {
        self::$markers = 0;
        self::$rows = array();
        self::$held = 0;
        self::$locks = 0;
        self::$lockFails = false;
        self::$unlockedWrites = array();
        self::$textKeys = array();
    }

    /** @return string|false The query, or false when the lock is refused. */
    public static function select(string $sql, string $where)
    {
        if (str_contains($sql, 'pg_advisory_lock(')) {
            if (self::$lockFails) {
                return false;
            }
            self::$held++;
            self::$locks++;
        } elseif (str_contains($sql, 'pg_advisory_unlock(')) {
            self::$held--;
        }
        return $sql;
    }

    /** @return array<string, string>|false */
    public static function fetch(string $sql)
    {
        if (str_contains($sql, 'pg_advisory_lock(')) {
            return array('locked' => '');
        }
        if (str_starts_with($sql, "SELECT var_value FROM settings WHERE var_name = 'updateCompanyRefused' AND var_grp = 'easyUBL' ORDER BY id DESC")) {
            return self::$rows === array() ? false : array('var_value' => self::$rows[count(self::$rows) - 1]);
        }
        throw new RuntimeException("unexpected SQL: $sql");
    }

    public static function modify(string $sql, string $where): bool
    {
        if (self::$held < 1) {
            self::$unlockedWrites[] = $sql;
        }
        if ($sql === "DELETE FROM settings WHERE var_name = 'updateCompanyRefused' AND var_grp = 'easyUBL'") {
            self::$rows = array();
        } elseif ($sql === "DELETE FROM settings WHERE var_name = 'updatedCompany' AND var_grp = 'easyUBL'") {
            self::$markers = 0;
        } elseif ($sql === "INSERT INTO settings (var_name, var_grp, var_value) VALUES ('updatedCompany', 'easyUBL', 'true')") {
            self::$markers++;
        } elseif (preg_match("/^INSERT INTO settings \(var_name, var_grp, var_value\) VALUES \('updateCompanyRefused', 'easyUBL', '(.*)'\)$/s", $sql, $m)) {
            self::$rows[] = str_replace("''", "'", $m[1]);
        } else {
            throw new RuntimeException("unexpected SQL: $sql");
        }
        return true;
    }

    public static function escape(string $text): string
    {
        return str_replace("'", "''", $text);
    }

    /** findtekst() for a 'key|fallback' call: the fallback, in the database encoding. */
    public static function text(string $idAndDefault, $sprogId): string
    {
        $bar = (int)strpos($idAndDefault, '|');
        self::$textKeys[] = substr($idAndDefault, 0, $bar);
        $text = substr($idAndDefault, $bar + 1);
        return ($GLOBALS['db_encode'] ?? null) != 'UTF8' ? mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8') : $text;
    }
}
