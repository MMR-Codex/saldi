<?php
// tests/characterization/debitor/KassesporRegisterFilterTest.test.php
//
// Debitor > Kassespor, filter field «Kasse»: a register number keeps that register's receipts only, and a range
// («1:3») the registers 1 to 3 counted as numbers. udvaelg() matched register numbers as text from the start
// (field type NR, «like '1%'»), so «Kasse» 1 also showed registers 10-19 and 100, and «1:3» compared text, so it
// also showed 10-12, 21 and 100.
//
// The filter is built by the real udvaelg() with the field type kassespor.php passes, and run on a temporary table of
// register numbers in the test tenant (support/run_register_filter.php).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1305 Created.
// 20261225 CL/MMR SST-1305 Text, fractions, malformed ranges and number limits match nothing or stay bounded; diagnostics checked (review round 1).

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KassesporRegisterFilterTest extends CharacterizationTestCase
{
    /** @return list<int> the register numbers the «Kasse» filter keeps */
    private function kept(string $filter): array
    {
        $run = self::runChild('run_register_filter.php', [CharacterizationEnv::testDb(), $filter]);
        $this->assertSame(0, $run['exit'], "runner exit, stderr: {$run['stderr']}");
        $this->assertDoesNotMatchRegularExpression('/Fatal error|TypeError|Uncaught|udvaelg\.php|run_register_filter\.php/', $run['stderr'],
            'no PHP diagnostic from the filter');
        $lines = array_values(array_filter(explode("\n", trim($run['stdout']))));
        $res = $lines !== [] ? json_decode(end($lines), true) : null;
        $this->assertIsArray($res['kept'] ?? null, "stdout: {$run['stdout']} stderr: {$run['stderr']}");
        return $res['kept'];
    }

    public function testOneRegisterNumberKeepsThatRegisterOnly(): void
    {
        $this->assertSame([1], $this->kept('1'), 'register 1, not 10-19 or 100');
    }

    public function testATwoDigitRegisterNumberKeepsThatRegisterOnly(): void
    {
        $this->assertSame([10], $this->kept('10'), 'register 10, not 100');
    }

    public function testARangeCountsRegisterNumbersAsNumbers(): void
    {
        $this->assertSame([1, 2, 3], $this->kept('1:3'), 'registers 1 to 3, not 10-12, 21 or 100');
    }

    public function testARangeOfTwoDigitRegistersKeepsThoseRegisters(): void
    {
        $this->assertSame([10, 11, 12], $this->kept('10:20'));
    }

    /**
     * Input that is not a whole register number, or a range of them, keeps nothing (before, «1abc» and «1.9» could not
     * find register 1 either).
     *
     * @return array<string, array{0: string}>
     */
    public static function notANumber(): array
    {
        return ['text after the number' => ['1abc'], 'a fraction' => ['1.9'], 'text as the start of a range' => ['abc:3'],
            'text as the end of a range' => ['1:x'], 'an empty end' => ['1:'], 'three ends' => ['1:2:3'], 'a negative number' => ['-1'],
            'ten digits' => ['1000000001']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notANumber')]
    public function testInputThatIsNotAWholeNumberKeepsNothing(string $filter): void
    {
        $this->assertSame([], $this->kept($filter));
    }

    public function testCommaAndSemicolonAreRangesAndAReversedRangeIsTurned(): void
    {
        $this->assertSame([1, 2, 3], $this->kept('1,3'));
        $this->assertSame([1, 2, 3], $this->kept('1;3'));
        $this->assertSame([1, 2, 3], $this->kept('3:1'));
        $this->assertSame([1], $this->kept(' 1 '));
    }

    public function testAWideRangeListsAtMost1000Numbers(): void
    {
        $this->assertSame([1, 2, 3, 10, 11, 12, 21, 100], $this->kept('1:999999999'), '1-1000 are listed');
        $this->assertSame([], $this->kept('101:999999999'), 'from 101 the first 1000 numbers hold none of the test registers');
        $this->assertSame([], $this->kept('999999999'));
    }
}
