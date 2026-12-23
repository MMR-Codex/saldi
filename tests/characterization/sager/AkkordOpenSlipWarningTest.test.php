<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// 20261223 CL/MMR SST-974 Created. Gem of an akkordafregning (sager/loenIncludes/retLoen.php) must say that another
//                 akkordseddel on the same case and task is still open. The check read its result into the wrong variable
//                 ($r = (db_fetch_array(...) && $r['id'])), so the message was never shown and the second slip took the task.
//                 akkAabenSeddelTjek() is lifted from the source and run with a stubbed db_select(); how ret_loen() uses its
//                 answer is checked in the source, because the page cannot be run without a database.
// 20261223 CL/MMR SST-974 A slip without a task on a case with tasks is a draft and is not checked; a case without tasks is (Codex round 2).
#[RunTestsInSeparateProcesses]
final class AkkordOpenSlipWarningTest extends TestCase
{
    private const RET_LOEN = __DIR__ . '/../../../sager/loenIncludes/retLoen.php';

    private static function source(): string
    {
        // a Windows checkout may have CRLF line endings
        return str_replace("\r\n", "\n", (string)file_get_contents(self::RET_LOEN));
    }

    /** Lifts one top-level function from retLoen.php. */
    private static function lift(string $name): void
    {
        $src = self::source();
        $a = strpos($src, "function $name(");
        self::assertNotFalse($a, "$name() is missing from sager/loenIncludes/retLoen.php");
        $b = strpos($src, "\n}\n", $a);
        self::assertNotFalse($b, "$name() has no closing brace in sager/loenIncludes/retLoen.php");
        eval(substr($src, $a, $b - $a + 2));
    }

    /**
     * Stubs the database: each db_select() is recorded, and db_fetch_array() answers with the next row in $rows.
     *
     * @param list<array<string, mixed>|false> $rows The rows the queries return, in order.
     */
    private static function boot(array $rows): void
    {
        $GLOBALS['__queries'] = [];
        $GLOBALS['__rows'] = $rows;
        eval('
            function db_select($q, $where = "") { $GLOBALS["__queries"][] = $q; return count($GLOBALS["__queries"]); }
            function db_fetch_array($q) { return array_key_exists($q - 1, $GLOBALS["__rows"]) ? $GLOBALS["__rows"][$q - 1] : false; }
        ');
        self::lift('akkAabenSeddelTjek');
    }

    public function testNoOpenSlipLeavesTheCaseAndTaskAlone(): void
    {
        self::boot([false]);
        $svar = akkAabenSeddelTjek(0, 2001, 3, 77);
        self::assertNull($svar['nummer']);
        self::assertFalse($svar['flyttet']);
        self::assertSame([2001, 3, 77], [$svar['sag_nr'], $svar['opg_nr'], $svar['opg_id']]);
        self::assertCount(1, $GLOBALS['__queries']);
        $q = $GLOBALS['__queries'][0];
        self::assertStringContainsString("(art='akk_afr' or art='akkord')", $q);
        self::assertStringContainsString("sag_nr = '2001' and opg_nr = '3' and afsluttet = '' and afvist = '' and id != '0'", $q);
    }

    public function testANewSlipOnACaseAndTaskWithAnOpenSlipGetsTheMessageAndNoCase(): void
    {
        self::boot([['id' => 41, 'nummer' => '905']]);
        $svar = akkAabenSeddelTjek(0, 2001, 3, 77);
        self::assertSame('905', $svar['nummer']);
        self::assertTrue($svar['flyttet']);
        self::assertSame([0, 0, 0], [$svar['sag_nr'], $svar['opg_nr'], $svar['opg_id']]);
        // a new slip has nothing stored to look up
        self::assertCount(1, $GLOBALS['__queries']);
    }

    public function testAStoredSlipMovedToACaseAndTaskWithAnOpenSlipKeepsWhatItHadStored(): void
    {
        self::boot([['id' => 41, 'nummer' => '905'], ['sag_nr' => '2000', 'opg_nr' => '1', 'opg_id' => '70']]);
        $svar = akkAabenSeddelTjek(52, 2001, 3, 77);
        self::assertSame('905', $svar['nummer']);
        self::assertTrue($svar['flyttet']);
        self::assertSame([2000, 1, 70], [$svar['sag_nr'], $svar['opg_nr'], $svar['opg_id']]);
        self::assertSame("select sag_nr,opg_nr,opg_id from loen where id='52'", $GLOBALS['__queries'][1] ?? '');
    }

    public function testADraftSavedWithOnlyItsCaseKeepsTheCaseButNotTheTakenTask(): void
    {
        // the page shows the task list only once the slip has a case, so a new slip is saved with its case first;
        // picking a task that is taken keeps the case, so the user only has to pick a free task
        self::boot([['id' => 41, 'nummer' => '905'], ['sag_nr' => '2001', 'opg_nr' => '0', 'opg_id' => '0']]);
        $svar = akkAabenSeddelTjek(52, 2001, 3, 77);
        self::assertSame('905', $svar['nummer']);
        self::assertTrue($svar['flyttet']);
        self::assertSame([2001, 0, 0], [$svar['sag_nr'], $svar['opg_nr'], $svar['opg_id']]);
    }

    public function testADraftWithoutATaskOnACaseWithTasksIsNotChecked(): void
    {
        // Codex round 2: a case-only draft (task 0) must not block the case's free tasks for the next slip
        self::boot([['id' => 61]]);
        $svar = akkAabenSeddelTjek(0, "2001' or '1'='1", 0, 0);
        self::assertNull($svar['nummer']);
        self::assertFalse($svar['flyttet']);
        self::assertSame([2001, 0, 0], [$svar['sag_nr'], $svar['opg_nr'], $svar['opg_id']]);
        self::assertCount(1, $GLOBALS['__queries']);
        $q = $GLOBALS['__queries'][0];
        // the same tasks as the page's task list
        self::assertStringStartsWith('select id from opgaver where ', $q);
        self::assertStringContainsString("status != 'Ordrebekræftelse' and status != 'Tilbud' and status != 'Afsluttet'", $q);
        self::assertStringContainsString("assign_to = 'sager' and assign_id in (select id from sager where sagsnr = '2001')", $q);
        self::assertStringNotContainsString("'1'='1", $q);
    }

    public function testACaseWithoutTasksIsCheckedOnTheCaseAlone(): void
    {
        // a slip may be transferred without a task on a case that has none, so two open slips there are still refused
        self::boot([false, ['id' => 41, 'nummer' => '905']]);
        $svar = akkAabenSeddelTjek(0, 2001, 0, 0);
        self::assertSame('905', $svar['nummer']);
        self::assertTrue($svar['flyttet']);
        self::assertSame([0, 0, 0], [$svar['sag_nr'], $svar['opg_nr'], $svar['opg_id']]);
        self::assertStringContainsString("sag_nr = '2001' and opg_nr = '0' and afsluttet = ''", $GLOBALS['__queries'][1] ?? '');
    }

    public function testAStoredSlipAlreadyOnThatCaseAndTaskKeepsItAndOnlyGetsTheMessage(): void
    {
        // two open slips that already share a task (as before this fix) must not lose their case on the next Gem
        self::boot([['id' => 41, 'nummer' => '905'], ['sag_nr' => '2001', 'opg_nr' => '3', 'opg_id' => '77']]);
        $svar = akkAabenSeddelTjek(52, 2001, '3', 77);
        self::assertSame('905', $svar['nummer']);
        self::assertFalse($svar['flyttet']);
        self::assertSame([2001, 3, 77], [$svar['sag_nr'], $svar['opg_nr'], $svar['opg_id']]);
    }

    public function testTheQueryCastsItsValues(): void
    {
        self::boot([false]);
        akkAabenSeddelTjek("5' or '1'='1", '2001', "3' --", 0);
        $q = $GLOBALS['__queries'][0] ?? '';
        self::assertStringContainsString("sag_nr = '2001' and opg_nr = '3' and afsluttet = '' and afvist = '' and id != '5'", $q);
        self::assertStringNotContainsString("'1'='1", $q);
        self::assertStringNotContainsString('--', $q);
    }

    public function testRetLoenUsesTheAnswerBeforeTheSlipIsWritten(): void
    {
        $src = self::source();
        $call = strpos($src, '$aaben = akkAabenSeddelTjek($id, $sag_nr, $opg_nr, $opg_id);');
        self::assertNotFalse($call, 'ret_loen() no longer checks for an open akkordseddel');
        // the old check assigned the && result to $r, so the message was never shown
        self::assertStringNotContainsString("__LINE__)) && \$r['id']) {", $src);

        $body = substr($src, $call, 1600);
        self::assertStringContainsString("if (\$aaben['nummer'] !== null) {", $body);
        self::assertStringContainsString("\$fejltxt = findtekst('3038|Der eksisterer allerede en uafsluttet akkordseddel'", $body);
        foreach (['$sag_nr = $aaben[\'sag_nr\'];', '$opg_nr = $aaben[\'opg_nr\'];', '$opg_id = $aaben[\'opg_id\'];'] as $line) {
            self::assertStringContainsString($line, $body);
        }
        self::assertLessThan(strpos($body, '$sag_nr = $aaben'), strpos($body, "if (\$aaben['flyttet']) {"));

        // an Overfør in progress is stopped before the transfer flag is read, and the slip is written after the check
        $stop = strpos($src, '$afslut = NULL;', $call);
        $transfer = strpos($src, "if (\$afslut=isset(\$_POST['afslut']) && \$afslut) {");
        $caseLookup = strpos($src, "\$qtxt = \"select id,ref from SAGER where sagsnr='\$sag_nr'\";");
        $update = strpos($src, "\$qtxt = \"update loen set art='\$loen_art'");
        $insert = strpos($src, '$qtxt = "insert into loen (art,kategori,nummer,hvem,sag_nr');
        self::assertNotFalse($stop);
        self::assertNotFalse($transfer);
        self::assertNotFalse($caseLookup);
        self::assertNotFalse($update);
        self::assertNotFalse($insert);
        self::assertLessThan($transfer, $stop, 'the Overfør must be stopped before the transfer flag is read');
        self::assertLessThan($caseLookup, $call, 'the case id must be looked up from the case number the slip keeps');
        self::assertLessThan($update, $call);
        self::assertLessThan($insert, $call);
    }
}
