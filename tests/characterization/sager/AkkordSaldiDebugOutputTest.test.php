<?php
// 20261222 CL/SZ SST-971 Created. An akkordafregning (sager/loenIncludes/retLoen.php, ret_loen()) printed the SQL that finds its Dyrtid slips, each slip's id and its dates at the top of the page when the login name was «saldi».
//                The page cannot be run without a database, so the source is checked: ret_loen() writes nothing that only the user «saldi» gets.
// 20261222 CL/SZ SST-971 CodeRabbit: the test fails when retLoen.php cannot be read.
//                The check reads the PHP tokens: an if/elseif whose condition compares $brugernavn with 'saldi', and output (echo, print, print_r, printf, var_dump, var_export) in its body only.
//                So the brace on its own line is found, and output after the body is left alone; each form has its own case.

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AkkordSaldiDebugOutputTest extends TestCase
{
    private const RET_LOEN = __DIR__ . '/../../../sager/loenIncludes/retLoen.php';

    private const OUTPUT_FUNCTIONS = ['print_r', 'printf', 'var_dump', 'var_export'];

    public function testTheAkkordafregningPrintsNoDebugLinesForTheUserSaldi(): void
    {
        self::assertFileIsReadable(self::RET_LOEN);
        $src = file_get_contents(self::RET_LOEN);
        self::assertIsString($src);

        self::assertSame([], self::saldiOnlyOutputLines($src), 'retLoen.php has output that only the user «saldi» sees');
    }

    public static function saldiOutputForms(): array
    {
        return [
            'the removed form'        => ["if (\$brugernavn == 'saldi') echo \"\$qtxt<br>\";"],
            'strict equality'         => ["if (\$brugernavn === 'saldi') echo \$qtxt;"],
            'saldi on the left'       => ["if ('saldi' == \$brugernavn) print \$qtxt;"],
            'output on the next line' => ["if (\$brugernavn == \"saldi\")\n\techo \$qtxt;"],
            'block on the same line'  => ["if (\$brugernavn == 'saldi') {\n\t\$x = 1;\n\tprint_r(\$r);\n}"],
            'brace on its own line'   => ["if (\$brugernavn == 'saldi')\n{\n\techo \$qtxt;\n}"],
            'elseif'                  => ["if (\$a) \$x = 1;\nelseif (\$brugernavn == 'saldi') var_dump(\$r);"],
        ];
    }

    #[DataProvider('saldiOutputForms')]
    public function testTheCheckFindsEachForm(string $code): void
    {
        self::assertNotSame([], self::saldiOnlyOutputLines("<?php\n" . $code));
    }

    public static function outputOutsideTheBody(): array
    {
        return [
            'statement, then output' => ["if (\$brugernavn == 'saldi') \$x = 1;\necho \$y;"],
            'block, then output'     => ["if (\$brugernavn == 'saldi') {\n\t\$x = 1;\n}\necho \$y;"],
            'another user'           => ["if (\$brugernavn == 'admin') echo \$qtxt;"],
        ];
    }

    #[DataProvider('outputOutsideTheBody')]
    public function testTheCheckLeavesOutputOutsideTheBodyAlone(string $code): void
    {
        self::assertSame([], self::saldiOnlyOutputLines("<?php\n" . $code));
    }

    /**
     * The lines of output that sit in the body of an if/elseif whose condition compares $brugernavn with 'saldi'.
     *
     * @return list<int>
     */
    private static function saldiOnlyOutputLines(string $src): array
    {
        $tokens = array_values(array_filter(
            token_get_all($src),
            static fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $n = count($tokens);
        $lines = [];
        for ($i = 0; $i < $n; $i++) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_IF, T_ELSEIF], true) || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }
            // The condition: from the '(' after if to its matching ')'.
            $depth = 0;
            $hasUser = $hasSaldi = false;
            for ($j = $i + 1; $j < $n; $j++) {
                $t = $tokens[$j];
                if ($t === '(') {
                    $depth++;
                } elseif ($t === ')' && --$depth === 0) {
                    break;
                } elseif (is_array($t) && $t[0] === T_VARIABLE && $t[1] === '$brugernavn') {
                    $hasUser = true;
                } elseif (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING && in_array($t[1], ["'saldi'", '"saldi"'], true)) {
                    $hasSaldi = true;
                }
            }
            if (!$hasUser || !$hasSaldi) {
                continue;
            }
            // The body: a { } block, or one statement up to its ';'.
            $k = $j + 1;
            $block = ($tokens[$k] ?? null) === '{';
            $depth = 0;
            for (; $k < $n; $k++) {
                $t = $tokens[$k];
                if ($t === '{') {
                    $depth++;
                } elseif ($t === '}' && --$depth === 0 && $block) {
                    break;
                } elseif ($t === ';' && !$block) {
                    break;
                } elseif (is_array($t) && (in_array($t[0], [T_ECHO, T_PRINT], true)
                    || ($t[0] === T_STRING && in_array(strtolower($t[1]), self::OUTPUT_FUNCTIONS, true)))) {
                    $lines[] = $t[2];
                }
            }
        }
        return $lines;
    }
}
