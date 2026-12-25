<?php
// tests/characterization/finans/KontrolsporRegisterFilterTest.test.php
//
// Finans > Kontrolspor, filter field «Kasse»: the entries of the typed register only.
// The field type was NR, whose single value is matched as text from the start (kasse_nr::text like '1%'), so «1» also
// showed the entries of register 10-19 and 100. Kassespor's «Kasse» had the same fault (SST-1305, field type HELTAL); Kontrolspor's
// numeric column uses HELTAL_NUM, which keeps a range counted as numbers without a limit.
//
// The filter is built by the real udvaelg() with the field type kontrolspor.php passes, and run on a temporary table of
// register numbers in the test tenant (support/run_kontrolspor_register_filter.php).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1324 Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KontrolsporRegisterFilterTest extends CharacterizationTestCase
{
    /** @return list<int> the register numbers the «Kasse» filter keeps */
    private function kept(string $filter): array
    {
        $child = self::runChild('run_kontrolspor_register_filter.php', [CharacterizationEnv::testDb(), $filter]);
        // stderr also carries the local runtime-permission notes of the shared temp folder; PHP diagnostics are what count
        preg_match_all('/^(?:PHP )?(?:Warning|Notice|Deprecated|Fatal error|Parse error):.*$/m', $child['stderr'], $diagnostics);
        $this->assertSame([], $diagnostics[0], 'no PHP diagnostics while the filter is built and run');
        $res = $this->runChildJson('run_kontrolspor_register_filter.php', [CharacterizationEnv::testDb(), $filter]);
        $this->assertIsArray($res['kept'] ?? null, json_encode($res));
        return $res['kept'];
    }

    public function testOneRegisterShowsThatRegisterOnly(): void
    {
        $this->assertSame([1], $this->kept('1'), 'register 1, not 10, 11, 12 or 100');
    }

    public function testARangeShowsTheRegistersInIt(): void
    {
        $this->assertSame([1, 2, 3], $this->kept('1:3'));
        $this->assertSame([1, 2, 3], $this->kept('1;3'), 'the semicolon is a range too');
        $this->assertSame([2, 3, 10, 11, 12], $this->kept('2:12'), 'counted as numbers');
        $this->assertSame([1, 2, 3, 10, 11, 12, 21, 100, 1001], $this->kept('1:1001'), 'the whole range, also beyond 1000 numbers');
        $this->assertSame([1, 2, 3], $this->kept('3:1'), 'a reversed range is turned around');
    }

    public function testALargeRegisterNumberIsFound(): void
    {
        $this->assertSame([1000000000], $this->kept('1000000000'));
        $this->assertSame([1001, 1000000000], $this->kept('1001:1000000000'));
    }

    public function testInputThatIsNotARegisterNumberMatchesNothing(): void
    {
        $this->assertSame([], $this->kept('abc'));
        $this->assertSame([], $this->kept('1.5'));
    }
}
