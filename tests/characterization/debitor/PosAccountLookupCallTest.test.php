<?php
// The till's payment on account (or an amount ending in k) without a customer opens the customer
// lookup. It called pos_kontoopslag(), which was never defined, so the till stopped with a fatal
// error. The branch is read from the shipped files: the lookup it calls has to be the one the till
// loads, with as many arguments as that function takes.
//
// 20261124 CL/MJ MB-188: created.
// 20261219 CL/MMR SST-1204: debitor/pos_ordre_includes/itemId.php is deleted (included nowhere), so only pos_ordre.php is read.

namespace Saldi\Tests\PosCallSites;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PosAccountLookupCallTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function files(): array
    {
        return [
            'pos_ordre.php' => ['debitor/pos_ordre.php'],
        ];
    }

    /**
     * SST-1204: debitor/pos_ordre_includes/itemId.php was an old copy of this branch that nothing included; fixes made in it
     * never ran. It is deleted, and no PHP file names it.
     */
    public function testTheOldItemIdCopyIsGone(): void
    {
        self::assertFileDoesNotExist($this->root() . '/debitor/pos_ordre_includes/itemId.php');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root() . '/debitor', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() === 'php') {
                self::assertStringNotContainsString('itemId.php', (string) file_get_contents($file->getPathname()), $file->getPathname() . ' names itemId.php');
            }
        }
    }

    #[DataProvider('files')]
    public function testTheAccountBranchCallsTheLookupThatExists(string $file): void
    {
        $call = $this->lookupCall($file);

        self::assertSame('kontoopslag', $call['name'], 'the lookup the debitoropslag branch next to it uses');
        self::assertSame($this->parameterCount('kontoopslag'), $call['args'], 'kontoopslag() has no optional parameters');
        self::assertSame("'PO'", $call['first'], 'a POS lookup');
    }

    /**
     * The function called on the line after "if (!$modtaget || !$kontonr)" in the account branch.
     *
     * @return array{name: string, args: int, first: string}
     */
    private function lookupCall(string $file): array
    {
        $code = (string) file_get_contents($this->root() . '/' . $file);
        self::assertSame(1, preg_match('/==\s*\'k\'\s*\|\|\s*\$betaling\s*==\s*"konto"/', $code, $m, PREG_OFFSET_CAPTURE), "$file has the account branch");
        $start = $m[0][1];
        $at = strpos($code, '!$kontonr)', $start);
        self::assertNotFalse($at);
        $tokens = token_get_all('<?php ' . substr($code, $at + strlen('!$kontonr)'), 600));
        $name = null;
        $depth = 0;
        $args = 0;
        $first = '';
        foreach ($tokens as $token) {
            if ($name === null) {
                if (is_array($token) && $token[0] === T_STRING) {
                    $name = $token[1];
                }
                continue;
            }
            if ($token === '(') {
                $depth++;
                if ($depth === 1) {
                    $args = 1;
                    continue;
                }
            } elseif ($token === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } elseif ($token === ',' && $depth === 1) {
                $args++;
                continue;
            }
            if ($depth === 1 && $args === 1 && !(is_array($token) && $token[0] === T_WHITESPACE)) {
                $first .= is_array($token) ? $token[1] : $token;
            }
        }
        self::assertNotNull($name, "$file calls a function there");

        return ['name' => (string) $name, 'args' => $args, 'first' => $first];
    }

    /**
     * The parameter count of the function as the till loads it: includes/ordrefunc.php includes
     * orderFuncIncludes/accountLookup.php (the creditor and jobkort pages have their own kontoopslag()).
     */
    private function parameterCount(string $function): int
    {
        $code = (string) file_get_contents($this->root() . '/includes/orderFuncIncludes/accountLookup.php');
        $found = preg_match('/function\s+' . preg_quote($function, '/') . '\s*\(([^)]*)\)/', $code, $m);
        self::assertSame(1, $found, "$function() is defined in includes/orderFuncIncludes/accountLookup.php");
        self::assertStringNotContainsString('=', $m[1], 'no optional parameters');

        return substr_count($m[1], '$');
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
