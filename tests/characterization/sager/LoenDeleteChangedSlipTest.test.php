<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// 20261223 CL/MMR SST-981 Created. Slet on a wage slip (sager/loenIncludes/retLoen.php) deleted the slip without reading it,
//                 so a slip another user filled in (or transferred) after the form was opened was deleted from an old window.
//                 Slet now reads the slip as stored, locked until commit, and deletes it only when it is exactly as the form showed it.
//                 The helpers are lifted from the source and run against an in-memory loen/loen_enheder; the order of the steps
//                 in ret_loen() is checked in the source, because the page cannot be run without a database (as in SST-961's test).
// 20261223 CL/MMR SST-981 (Codex) The fingerprint is taken before the page reads the slip; the page's own sum/master_id writes and
//                 lines removed since then do not stop Slet, a Gem that lands while the page is drawn does.
// 20261223 CL/MMR SST-981 (Codex round 2) The page writes its sum only over the sum it read; Slet without a slip id is refused.
//                 ifset() comes from includes/std_func.php, not a stub.
// 20261223 CL/MMR SST-981 (Codex round 3) An unchanged typed amount on aconto/regulering is not written back (no 0 over NULL).
#[RunTestsInSeparateProcesses]
final class LoenDeleteChangedSlipTest extends TestCase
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
     * An in-memory loen and loen_enheder with made-up rows; db_select() answers the two selects of loenSletTilstand().
     */
    private static function boot(): void
    {
        $GLOBALS['__queries'] = [];
        $GLOBALS['__loen'] = [
            52 => ['id' => '52', 'art' => 'akktimer', 'nummer' => '1001', 'sum' => '0', 'timer' => '', 'afsluttet' => '', 'afsluttet_af' => '',
                   'godkendt' => '', 'afvist' => '', 'afregnet' => '', 'tekst' => 'Testopgave'],
        ];
        $GLOBALS['__enheder'] = [
            ['id' => '7', 'loen_id' => '52', 'vare_id' => '0', 'op' => '0', 'pris_op' => '0', 'tekst' => ''],
        ];
        if (function_exists('loenSletTilstand')) {
            return;
        }
        eval('
            function db_select($q, $where = "") {
                $GLOBALS["__queries"][] = $q;
                $rows = array();
                if (preg_match("/^select \\\\* from loen where id=\'(\\\\d+)\'/", $q, $m)) {
                    if (isset($GLOBALS["__loen"][(int)$m[1]])) $rows[] = $GLOBALS["__loen"][(int)$m[1]] + array_values($GLOBALS["__loen"][(int)$m[1]]);
                } elseif (preg_match("/^select \\\\* from loen_enheder where loen_id=\'(\\\\d+)\'/", $q, $m)) {
                    foreach ($GLOBALS["__enheder"] as $r) if ((int)$r["loen_id"] === (int)$m[1]) $rows[] = $r;
                    usort($rows, function ($a, $b) { return (int)$a["id"] <=> (int)$b["id"]; });
                }
                return new ArrayIterator($rows);
            }
            function db_fetch_array($q) {
                if (!$q instanceof ArrayIterator || !$q->valid()) return false;
                $r = $q->current();
                $q->next();
                return $r;
            }
        ');
        require_once(__DIR__ . '/../../../includes/std_func.php');
        foreach (['loenSletTilstand', 'loenSletFelter', 'loenSletTilstandTekst', 'loenMaaSlettes'] as $name) {
            self::lift($name);
        }
    }

    /** @param array<int|string, mixed> $row */
    private static function felter(array $row): array
    {
        self::boot();
        return loenSletFelter($row);
    }

    /** The fingerprint the page puts in the form where Slet is shown. */
    private static function form(): string
    {
        return loenSletTilstandTekst(loenSletTilstand(52));
    }

    public function testAnUnchangedEmptySlipIsDeleted(): void
    {
        self::boot();
        $form = self::form();
        self::assertNotSame('', $form);
        self::assertTrue(loenMaaSlettes(loenSletTilstand(52, true), $form));
    }

    public function testASlipAnotherUserFilledInHoursOnIsNotDeleted(): void
    {
        self::boot();
        $form = self::form();
        // tab B: 2 hours and Gem (sum 200), as in the ticket's steps
        $GLOBALS['__loen'][52]['timer'] = '2';
        $GLOBALS['__loen'][52]['sum'] = '200';
        self::assertFalse(loenMaaSlettes(loenSletTilstand(52, true), $form));
    }

    public function testASlipWithANewLineIsNotDeleted(): void
    {
        self::boot();
        $form = self::form();
        $GLOBALS['__enheder'][] = ['id' => '8', 'loen_id' => '52', 'vare_id' => '0', 'op' => '3', 'pris_op' => '50', 'tekst' => 'Andet'];
        self::assertFalse(loenMaaSlettes(loenSletTilstand(52, true), $form));
    }

    public function testASlipWithAChangedLineIsNotDeleted(): void
    {
        self::boot();
        $form = self::form();
        $GLOBALS['__enheder'][0]['op'] = '2';
        self::assertFalse(loenMaaSlettes(loenSletTilstand(52, true), $form));
    }

    public function testATransferredSlipIsNotDeleted(): void
    {
        self::boot();
        $form = self::form();
        $GLOBALS['__loen'][52]['afsluttet'] = '1766480000';
        $GLOBALS['__loen'][52]['afsluttet_af'] = 'bruger2';
        self::assertFalse(loenMaaSlettes(loenSletTilstand(52, true), $form));
    }

    public function testATransferredApprovedRejectedOrSettledSlipIsNeverDeleted(): void
    {
        foreach (['afsluttet', 'godkendt', 'afvist', 'afregnet'] as $felt) {
            self::boot();
            $GLOBALS['__loen'][52][$felt] = '1766480000';
            // even with a form drawn from that state
            self::assertFalse(loenMaaSlettes(loenSletTilstand(52, true), self::form()), $felt);
        }
    }

    public function testASlipDeletedInTheMeantimeGivesNoDelete(): void
    {
        self::boot();
        $form = self::form();
        unset($GLOBALS['__loen'][52]);
        $gemt = loenSletTilstand(52, true);
        self::assertSame('', $gemt['loen']);
        self::assertFalse($gemt['slip']);
        self::assertSame('', loenSletTilstandTekst($gemt));
        self::assertFalse(loenMaaSlettes($gemt, $form));
    }

    public function testAFormWithoutTheFingerprintGivesNoDelete(): void
    {
        self::boot();
        $gemt = loenSletTilstand(52, true);
        // a form opened before the update, a forged post, or an array in place of the string
        self::assertFalse(loenMaaSlettes($gemt, ''));
        self::assertFalse(loenMaaSlettes($gemt, null));
        $form = loenSletTilstandTekst($gemt);
        self::assertFalse(loenMaaSlettes($gemt, [$form]));
        self::assertFalse(loenMaaSlettes($gemt, 'x' . $form));
        self::assertFalse(loenMaaSlettes($gemt, $form . ',' . str_repeat('a', 64) . "\n"));
        self::assertTrue(loenMaaSlettes($gemt, $form));
    }

    public function testThePagesOwnSumAndMasterIdDoNotStopSlet(): void
    {
        self::boot();
        $form = self::form();
        // the page writes sum (and master_id when its master is gone) while it is drawn
        $GLOBALS['__loen'][52]['sum'] = '0.000';
        $GLOBALS['__loen'][52]['master_id'] = '0';
        self::assertTrue(loenMaaSlettes(loenSletTilstand(52, true), $form));
    }

    public function testAnAmountTypedOnAnAcontoSlipStopsSlet(): void
    {
        foreach (['aconto', 'regulering'] as $art) {
            self::boot();
            $GLOBALS['__loen'][52]['art'] = $art;
            $form = self::form();
            $GLOBALS['__loen'][52]['sum'] = '1500';
            self::assertFalse(loenMaaSlettes(loenSletTilstand(52, true), $form), $art);
        }
    }

    public function testALineRemovedSinceTheFormWasDrawnDoesNotStopSlet(): void
    {
        self::boot();
        $GLOBALS['__enheder'][] = ['id' => '9', 'loen_id' => '52', 'vare_id' => '-1', 'op' => '0', 'pris_op' => '0', 'tekst' => '3|Transport'];
        $form = self::form();
        // the page removes an empty transport line and duplicate lines itself
        array_pop($GLOBALS['__enheder']);
        self::assertTrue(loenMaaSlettes(loenSletTilstand(52, true), $form));
    }

    public function testASecondCopyOfALineIsNotAllowedIn(): void
    {
        self::boot();
        $form = self::form();
        $GLOBALS['__enheder'][] = $GLOBALS['__enheder'][0];
        self::assertFalse(loenMaaSlettes(loenSletTilstand(52, true), $form));
    }

    public function testTheFingerprintUsesTheNamedColumnsOnly(): void
    {
        self::assertSame(['a' => '1', 'b' => '2'], self::felter(['b' => 2, 0 => 'x', 'a' => '1', 1 => 'y']));
    }

    public function testSletLocksTheSlipThenItsLines(): void
    {
        self::boot();
        loenSletTilstand("52' or '1'='1", true);
        self::assertSame([
            "select * from loen where id='52' for update",
            "select * from loen_enheder where loen_id='52' order by id for update",
        ], $GLOBALS['__queries']);
    }

    public function testThePageOnlyReads(): void
    {
        self::boot();
        loenSletTilstand(52);
        foreach ($GLOBALS['__queries'] as $q) {
            self::assertStringNotContainsString('for update', $q);
        }
    }

    public function testSletChecksTheStoredSlipBeforeItDeletes(): void
    {
        $src = self::source();
        $branch = strpos($src, '} elseif ($slet=');
        self::assertNotFalse($branch, 'the Slet branch is gone from ret_loen()');
        $check = strpos($src, 'loenMaaSlettes(', $branch);
        $read = strpos($src, 'loenSletTilstand($id, true)', $branch);
        $delete = strpos($src, "delete from loen where id='\$id'", $branch);
        self::assertNotFalse($read);
        self::assertNotFalse($check);
        self::assertNotFalse($delete);
        self::assertLessThan($check, $read, 'Slet reads the stored slip, locked, before it checks it');
        self::assertLessThan($delete, $check, 'Slet checks the stored slip before it deletes');
        // the refusal ends the request before the delete
        $refusal = substr($src, $check, $delete - $check);
        self::assertStringContainsString("ifset(\$_POST, 'slet_tilstand', '')", $refusal);
        self::assertStringContainsString('exit;', $refusal);
    }

    public function testTheFormCarriesTheFingerprintTakenBeforeThePageReadsTheSlip(): void
    {
        $src = self::source();
        $read = strpos($src, "if (\$r=db_fetch_array(db_select(\"select * from loen where id = '\$id'\"");
        self::assertNotFalse($read, 'the page no longer reads the slip where expected');
        $taken = strrpos(substr($src, 0, $read), '$sletTilstand = $id ? loenSletTilstand($id) : null;');
        self::assertNotFalse($taken, 'the fingerprint is not taken before the page reads the slip');
        $marker = '$sletTilstand = $id ? loenSletTilstand($id) : null;';
        $gap = substr($src, $taken + strlen($marker), $read - $taken - strlen($marker));
        self::assertStringNotContainsString('db_select(', $gap, 'nothing is read between the fingerprint and the page');
        $button = strpos($src, 'print "<input name=\"slet\"');
        self::assertNotFalse($button, 'the Slet button is gone from ret_loen()');
        $condition = strrpos(substr($src, 0, $button), 'if (!$sum && !$a_sum && $id) {');
        self::assertNotFalse($condition);
        $between = substr($src, $condition, $button - $condition);
        self::assertStringContainsString('htmlspecialchars(loenSletTilstandTekst($sletTilstand))', $between);
        self::assertStringContainsString('name=\"slet_tilstand\"', $between);
        // $sletTilstand is set once, before the page reads the slip
        self::assertSame(1, substr_count($src, '$sletTilstand ='));
    }

    public function testThePageWritesItsSumOnlyOverTheSumItRead(): void
    {
        $src = self::source();
        $write = strpos($src, 'db_modify("update loen set sum=\'$sum\' where id=\'$id\' and $sumGemt"');
        self::assertNotFalse($write, 'the page writes its sum without checking the stored sum');
        self::assertSame(1, substr_count($src, "db_modify(\"update loen set sum='\$sum' where id='\$id'"), 'another unconditional sum write');
        $read = strpos($src, '$sumLaest     = $r[\'sum\'];');
        self::assertNotFalse($read);
        self::assertLessThan($write, $read);
        $cond = substr($src, $read, $write - $read);
        self::assertStringContainsString('"sum is null"', $cond);
        self::assertStringContainsString('db_escape_string((string)$sumLaest)', $cond);
    }

    public function testSletWithoutASlipIdIsRefused(): void
    {
        self::boot();
        $gemt = loenSletTilstand(0, true);
        self::assertFalse($gemt['slip']);
        self::assertFalse(loenMaaSlettes($gemt, str_repeat('a', 64) . ':'));
        $src = self::source();
        $branch = strpos($src, "} elseif (\$slet=ifset(\$_POST, 'slet')) {");
        self::assertNotFalse($branch, 'Slet does not read its key with ifset()');
        $check = strpos($src, 'loenMaaSlettes(', $branch);
        self::assertStringContainsString("\$id = (int)ifset(\$_POST, 'id', 0);", substr($src, $branch, $check - $branch));
        // no success message without the check
        self::assertStringNotContainsString('if ($id', substr($src, $branch, $check - $branch));
    }

    public function testAnUnchangedTypedAmountIsNotWrittenBack(): void
    {
        $src = self::source();
        $write = strpos($src, 'db_modify("update loen set sum=\'$sum\' where id=\'$id\' and $sumGemt"');
        self::assertNotFalse($write);
        $skip = strrpos(substr($src, 0, $write), "\$sumSomGemt = in_array(\$loen_art, array('aconto', 'regulering'), true) && (float)\$sumLaest == (float)\$sum;");
        self::assertNotFalse($skip, 'an unchanged aconto/regulering amount is written back (0 over NULL)');
        self::assertStringContainsString('&& !$sumSomGemt) {', substr($src, $skip, $write - $skip));
        // the typed amount stays in the fingerprint, so a Gem of 1500 after NULL still stops an old Slet
        self::boot();
        $GLOBALS['__loen'][52]['art'] = 'aconto';
        $GLOBALS['__loen'][52]['sum'] = null;
        $form = self::form();
        self::assertTrue(loenMaaSlettes(loenSletTilstand(52, true), $form), 'an untouched NULL aconto is deleted');
        $GLOBALS['__loen'][52]['sum'] = '1500.000';
        self::assertFalse(loenMaaSlettes(loenSletTilstand(52, true), $form));
    }
}
