<?php
// tests/characterization/debitor/OrderPosFieldParseTest.test.php
//
// SD-665: on the kundeordre (debitor/ordre.php) the Pos. field of each line is read back on every submit as
// afrund(100 * <Pos. with comma as decimal point>, 0). On PHP 8 an empty, blank or text Pos. made that line throw
// "Unsupported operand types: string * int", so Gem and Opslag stopped. The line is lifted from the page and run here.
// The same PR moved the Pos. hint text to where it is shown, which left the discount alert (1844) without its text;
// that branch is lifted and run here too.
//
// History:
// 20261221 CL/MMR SD-665 Created (review of PR #1487).

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../includes/std_func.php';

final class OrderPosFieldParseTest extends TestCase
{
    private const ORDRE = __DIR__ . '/../../../debitor/ordre.php';

    /** @return array<string, array{string, int}> posted Pos. (after trim), stored position */
    public static function positions(): array
    {
        return [
            'empty'          => ['', 0],
            'blank'          => [' ', 0],
            'text'           => ['abc', 0],
            'whole number'   => ['2', 200],
            'decimal comma'  => ['2,5', 250],
            'zero as 0,01'   => ['0,01', 1],
        ];
    }

    #[DataProvider('positions')]
    public function testPosIsReadAsANumberAndTextCountsAsZero(string $posted, int $expected): void
    {
        $rule = self::line((string)file_get_contents(self::ORDRE), '$posnr_ny[$x] = afrund((100 *');

        $x = 0;
        $posnr_ny = [$posted];
        eval($rule);

        self::assertEquals($expected, $posnr_ny[0]);
    }

    public function testTheDiscountAlertHasItsTextWhenTheDiscountItemIsMissing(): void
    {
        $src = (string)file_get_contents(self::ORDRE);
        $start = strpos($src, 'if ($rvid && $rvnr) { #20150317');
        self::assertNotFalse($start, 'discount block not found in debitor/ordre.php');
        $end = strpos($src, 'if ($bruttosaetsum == $samlet_pris)', $start);
        self::assertNotFalse($end, 'end of discount block not found in debitor/ordre.php');
        $block = str_replace('findtekst(', '$findtekst(', substr($src, $start, $end - $start));

        $findtekst = static fn (string $text, $sprog_id): string => explode('|', $text, 2)[1];
        $sprog_id = 1;
        $id = 1;
        $rvid = 0;       // the discount item in the settings no longer exists
        $rvnr = '';

        set_error_handler(static function (int $no, string $msg): bool {
            throw new ErrorException($msg, 0, $no);
        });
        ob_start();
        try {
            eval($block);
        } finally {
            $out = (string)ob_get_clean();
            restore_error_handler();
        }

        self::assertStringContainsString("alert('Intet varenummer til kontering af øredifferencer ved rabat')", $out);
    }

    /** The single source line that contains $needle, its trailing # comment stripped. */
    private static function line(string $src, string $needle): string
    {
        $hits = array_values(array_filter(explode("\n", $src), static fn ($l) => strpos($l, $needle) !== false));
        self::assertCount(1, $hits, "expected one line with $needle in debitor/ordre.php");
        return (string)preg_replace('/\s#.*$/', '', $hits[0]);
    }
}
