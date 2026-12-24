<?php
// tests/characterization/debitor/OpretOrdrelinjeVariantArgumentTest.test.php
//
// SST-1176: opret_ordrelinje() got an optional 22nd parameter $variantId. When it is set, the barcode
// lookup only matches that variant (the one picked in the sales order's item lookup). PHP ignores extra
// arguments to a user function, so a caller that already passed a 22nd argument now limits its variant
// lookup without anyone noticing: remoteBooking/api.php passed 25 after __LINE__, and a booked product's
// variant would only be found when its id was 25.
// The callers are read from the shipped files: only the new order line's Gem in debitor/ordre.php may
// pass the variant, and every other call stops at $linje.
//
// History:
// 20261224 CL/MMR SST-1176 Created (Saul Zayn's review of the live PR).
// 20261224 CL/MMR SST-1176 CodeRabbit: the scanner also counts a fully qualified call (\opret_ordrelinje(), a T_NAME_FULLY_QUALIFIED token in PHP 8).

namespace Saldi\Tests\OpretOrdrelinjeCallSites;

use PHPUnit\Framework\TestCase;

final class OpretOrdrelinjeVariantArgumentTest extends TestCase
{
    /** Folders that are not shipped code or hold no Saldi calls */
    private const SKIP = ['.git', 'vendor', 'node_modules', 'tests'];

    public function test_variant_id_is_the_last_parameter_of_opret_ordrelinje(): void
    {
        $params = $this->parameters();

        self::assertSame('$linje', $params[20] ?? null, 'the 21st parameter is $linje');
        self::assertSame('$variantId', $params[21] ?? null, 'the 22nd parameter is $variantId');
        self::assertCount(22, $params, 'opret_ordrelinje() takes 22 parameters');
    }

    public function test_remote_booking_calls_opret_ordrelinje_without_a_variant(): void
    {
        $calls = $this->calls('remoteBooking/api.php');

        self::assertNotEmpty($calls, 'remoteBooking/api.php creates the booking order line with opret_ordrelinje()');
        foreach ($calls as $call) {
            self::assertSame(21, count($call['args']), 'remoteBooking/api.php:' . $call['line'] . ' passes no variant id (was __LINE__, 25)');
        }
    }

    public function test_only_the_order_page_passes_the_picked_variant(): void
    {
        $withVariant = [];
        foreach ($this->phpFiles() as $file) {
            foreach ($this->calls($file) as $call) {
                self::assertLessThanOrEqual(22, count($call['args']), "$file:{$call['line']} passes more arguments than opret_ordrelinje() takes");
                if (count($call['args']) === 22) {
                    $withVariant[] = $file . ' ' . $call['args'][21];
                }
            }
        }

        self::assertSame(['debitor/ordre.php $pickedVariantId'], $withVariant, 'only the new line\'s Gem passes the variant picked in the item lookup');
    }

    public function test_the_scanner_counts_plain_and_fully_qualified_calls(): void
    {
        $args = implode(', ', range(1, 22));
        $code = "<?php\nfunction opret_ordrelinje() {}\nopret_ordrelinje($args);\n\\opret_ordrelinje($args);\n\\OPRET_ORDRELINJE(1);\n";

        $calls = $this->callsIn($code);

        self::assertSame([3, 4, 5], array_column($calls, 'line'), 'the plain and the fully qualified calls, not the definition');
        self::assertSame([22, 22, 1], array_map(static fn (array $call): int => count($call['args']), $calls));
    }

    /** @return list<string> the parameter names of opret_ordrelinje() in includes/ordrefunc.php */
    private function parameters(): array
    {
        $code = (string) file_get_contents($this->root() . '/includes/ordrefunc.php');
        self::assertSame(1, preg_match('/function\s+opret_ordrelinje\s*\(([^)]*)\)/', $code, $m), 'includes/ordrefunc.php defines opret_ordrelinje()');
        $names = [];
        foreach (explode(',', $m[1]) as $param) {
            self::assertSame(1, preg_match('/\$\w+/', $param, $name));
            $names[] = $name[0];
        }

        return $names;
    }

    /**
     * Every call of opret_ordrelinje() in a file, with its arguments as source text.
     *
     * @return list<array{line: int, args: list<string>}>
     */
    private function calls(string $file): array
    {
        $code = (string) file_get_contents($this->root() . '/' . $file);
        if (stripos($code, 'opret_ordrelinje') === false) {
            return [];
        }

        return $this->callsIn($code);
    }

    /**
     * Every call of opret_ordrelinje() in PHP source, plain or fully qualified (\opret_ordrelinje), with its arguments.
     *
     * @return list<array{line: int, args: list<string>}>
     */
    private function callsIn(string $code): array
    {
        $tokens = token_get_all($code);
        $count = count($tokens);
        $calls = [];
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || ltrim(strtolower($tokens[$i][1]), '\\') !== 'opret_ordrelinje') {
                continue;
            }
            $before = $this->skipBlank($tokens, $i - 1, -1);
            if ($before >= 0 && is_array($tokens[$before]) && $tokens[$before][0] === T_FUNCTION) {
                continue;
            }
            $open = $this->skipBlank($tokens, $i + 1, 1);
            if ($open >= $count || $tokens[$open] !== '(') {
                continue;
            }
            $calls[] = ['line' => $tokens[$i][2], 'args' => $this->arguments($tokens, $open)];
        }

        return $calls;
    }

    /**
     * @param list<mixed> $tokens
     * @return list<string> the arguments of the call whose "(" is at $open, trimmed source text
     */
    private function arguments(array $tokens, int $open): array
    {
        $args = [];
        $current = '';
        $depth = 0;
        $count = count($tokens);
        for ($i = $open; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;
            if (in_array($text, ['(', '[', '{'], true) || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                if ($depth === 1) {
                    continue;
                }
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } elseif ($text === ',' && $depth === 1) {
                $args[] = trim($current);
                $current = '';
                continue;
            }
            if (!(is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true))) {
                $current .= $text;
            }
        }
        if (trim($current) !== '' || $args) {
            $args[] = trim($current);
        }

        return $args;
    }

    /** @param list<mixed> $tokens */
    private function skipBlank(array $tokens, int $at, int $step): int
    {
        while ($at >= 0 && $at < count($tokens) && is_array($tokens[$at]) && in_array($tokens[$at][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $at += $step;
        }

        return $at;
    }

    /** @return list<string> every .php file outside SKIP, relative to the repository root */
    private function phpFiles(): array
    {
        $root = $this->root();
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $entry): bool => !($entry->isDir() && in_array($entry->getFilename(), self::SKIP, true))
        ));
        foreach ($iterator as $entry) {
            if ($entry->isFile() && substr($entry->getFilename(), -4) === '.php') {
                $files[] = substr($entry->getPathname(), strlen($root) + 1);
            }
        }
        sort($files);
        self::assertContains('debitor/ordre.php', $files);

        return $files;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
