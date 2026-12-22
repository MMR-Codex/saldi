<?php
// 20261207 CL/MMR SST-1074 Pins that the item card's delete does not depend on the button's label.
//                 The delete button shows findtekst('1099|Slet'), which is Delete in English and Slett in Norwegian, and the browser posts that label as the value of deleteItem.
//                 The branch that deletes compared the value with 'Slet', so for an English or Norwegian user the page reloaded and the item stayed, without a message.
//                 lager/varekort.php opens a session and prints on include, so the source is read rather than included.
// 20261208 CL/MMR SST-1074 (Codex r1) Also pins that the delete checks again that nothing uses the item before it deletes.
// 20261208 CL/MMR SST-1074 (Codex r2) Pins that the card shows Delete by the same rule and that every stykliste row counts.
// 20261222 CL/SZ SST-1074 Review of PR #1612: itemMayBeDeleted() refuses when a query fails (run in a child process with a failing db_select()).

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ItemCardDeleteLanguageTest extends TestCase
{
    private const PAGE = __DIR__ . '/../../../lager/varekort.php';
    private const TEKSTER = __DIR__ . '/../../../importfiler/tekster.csv';

    private static function source(): string
    {
        $src = file_get_contents(self::PAGE);
        self::assertNotFalse($src, 'could not read lager/varekort.php');
        return $src;
    }

    /** The condition of the if that guards the item delete. */
    private static function deleteCondition(): string
    {
        $src = self::source();
        $delete = strpos($src, 'db_modify("delete from varer where id = $id"');
        self::assertNotFalse($delete, 'the item delete was not found in lager/varekort.php');
        $if = strrpos(substr($src, 0, $delete), "\nif (");
        self::assertNotFalse($if, 'no if guards the item delete');
        $line = strtok(substr($src, $if + 1), "\n");
        return (string)$line;
    }

    public function testTheDeleteButtonPostsItsTranslatedLabel(): void
    {
        $src = self::source();
        self::assertStringContainsString("findtekst('1099|Slet', \$sprog_id)", $src);
        self::assertMatchesRegularExpression('/value=\\\\"\$txt1099\\\\" name=\\\\"deleteItem\\\\"/', $src);
    }

    public function testTheLabelDiffersPerLanguage(): void
    {
        $rows = file(self::TEKSTER, FILE_IGNORE_NEW_LINES);
        self::assertNotFalse($rows, 'could not read importfiler/tekster.csv');
        $row = null;
        foreach ($rows as $candidate) {
            if (strpos($candidate, "1099\t") === 0) {
                $row = explode("\t", $candidate);
                break;
            }
        }
        self::assertNotNull($row, 'text 1099 is missing from importfiler/tekster.csv');
        self::assertSame(array('1099', 'Slet', 'Delete', 'Slett'), array_slice($row, 0, 4));
    }

    public function testTheDeleteBranchReactsToTheButtonNotToItsLabel(): void
    {
        $condition = self::deleteCondition();
        self::assertStringContainsString('$deleteItem', $condition);
        self::assertDoesNotMatchRegularExpression(
            '/\$deleteItem\s*={2,3}\s*[\'"]/',
            $condition,
            'the delete compares the posted label with a fixed text, so it only works in that language: ' . $condition
        );
    }

    public function testTheDeleteChecksAgainThatNothingUsesTheItem(): void
    {
        $src = self::source();
        $branch = strpos($src, self::deleteCondition());
        $delete = strpos($src, 'db_modify("delete from varer where id = $id"');
        $check = strpos($src, 'if (!itemMayBeDeleted($id)) {', (int)$branch);
        self::assertNotFalse($check, 'the delete branch does not check itemMayBeDeleted()');
        self::assertLessThan($delete, $check, 'itemMayBeDeleted() is checked after the delete');

        $start = strpos($src, 'function itemMayBeDeleted($id)');
        self::assertNotFalse($start, 'itemMayBeDeleted() is missing');
        $body = substr($src, $start, (int)strpos($src, "\n}\n", $start) - $start);
        foreach (array('from ordrelinjer where vare_id = $id', 'from vare_lev where vare_id = $id', 'from styklister where vare_id = $id or indgaar_i = $id') as $rule) {
            self::assertStringContainsString($rule, $body, 'itemMayBeDeleted() does not check ' . $rule);
        }
        self::assertStringNotContainsString('delvare', $body, 'a stykliste row counts whatever the delvare flag says');
    }

    /**
     * Review of PR #1612: in a page a failed db_select() shows the error box, goes on and returns false. The gate must
     * then refuse. The function runs in a child PHP process with stub queries, so nothing here is defined twice.
     */
    public function testTheCheckRefusesWhenAQueryFails(): void
    {
        $src = self::source();
        $start = strpos($src, 'function itemMayBeDeleted($id)');
        self::assertNotFalse($start, 'itemMayBeDeleted() is missing');
        $function = substr($src, $start, (int)strpos($src, "\n}\n", $start) + 2 - $start);
        foreach (array('the item lookup' => 1, 'the order line check' => 2, 'the stykliste check' => 3) as $what => $failAt) {
            $script = '<?php $n = 0; $GLOBALS["failAt"] = ' . $failAt . ';'
                . ' function db_select($q, $w = "") { return ++$GLOBALS["n"] === $GLOBALS["failAt"] ? false : "ok"; }'
                . ' function db_fetch_array($r) { return $r === false ? false : ($GLOBALS["n"] === 1 ? array("samlevare" => "") : false); }'
                . ' $GLOBALS["n"] = 0; ' . $function
                . ' echo itemMayBeDeleted(7) ? "may delete" : "refused";';
            $file = tempnam(sys_get_temp_dir(), 'sst1074');
            file_put_contents($file, $script);
            $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');
            unlink($file);
            self::assertSame('refused', trim($out), "a failed query in $what must refuse the delete");
        }
    }

    public function testTheCardShowsDeleteByTheSameRule(): void
    {
        $src = self::source();
        $button = strpos($src, 'name=\\"deleteItem\\"');
        self::assertNotFalse($button, 'the delete button was not found');
        $guard = strrpos(substr($src, 0, (int)$button), 'if (');
        self::assertNotFalse($guard);
        self::assertStringStartsWith('if (itemMayBeDeleted($id)) {', substr($src, (int)$guard));
    }
}
