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

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KassesporRegisterFilterTest extends CharacterizationTestCase
{
    /** @return list<int> the register numbers the «Kasse» filter keeps */
    private function kept(string $filter): array
    {
        $res = $this->runChildJson('run_register_filter.php', [CharacterizationEnv::testDb(), $filter]);
        $this->assertIsArray($res['kept'] ?? null, json_encode($res));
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
}
