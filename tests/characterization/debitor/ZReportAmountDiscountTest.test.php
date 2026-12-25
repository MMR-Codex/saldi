<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../support/CharacterizationEnv.php';

// 20261225 CL/MMR SST-1322 The POS X/Z-report counts a discount in kroner (rabatart 'amount') as kroner per item, the way the sale is settled (settlePOS.php).
//                 Before the fix the turnover and the VAT section took the discount as a percentage: 2 x 40 kr. with 5 kr. off showed 76 instead of 70 without VAT.
//                 The legacy report functions run in a child process (support/run_zreport_amount_discount.php) against an isolated schema, as ZReportVatAndGroupTotalsTest does.
// 20261225 CL/MMR SST-1322 A line with a discount in kroner is rounded to the øre, as the sale is settled: two VAT-free lines of 0,5 x (99,97 - 20) count 79,98, not 79,97 (Codex round 1).
final class ZReportAmountDiscountTest extends TestCase
{
    private const RUNNER = __DIR__ . '/../support/run_zreport_amount_discount.php';

    /** @var array{vat: array<string, float>, turnoverWithoutVat: float, turnoverWithVat: float}|null */
    private static ?array $report = null;
    private static string $output = '';
    private static int $exit = -1;
    private static string $stderr = '';

    public static function setUpBeforeClass(): void
    {
        $reason = CharacterizationEnv::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        $dsn = sprintf(
            "host='%s' dbname='%s' user='%s' password='%s' connect_timeout=3",
            addcslashes(CharacterizationEnv::pgHost(), "'\\"),
            addcslashes(CharacterizationEnv::masterDb(), "'\\"),
            addcslashes(CharacterizationEnv::pgUser(), "'\\"),
            addcslashes(CharacterizationEnv::pgPass(), "'\\")
        );
        // Through the environment, not argv, so the password is not visible in the process list.
        putenv('SALDI_ZREPORT_DSN=' . $dsn);
        try {
            $run = CharacterizationEnv::runChild(self::RUNNER);
        } finally {
            putenv('SALDI_ZREPORT_DSN');
        }
        self::$output = $run['stdout'] . $run['stderr'];
        self::$exit = $run['exit'];
        self::$stderr = $run['stderr'];
        $lines = array_values(array_filter(explode("\n", trim($run['stdout']))));
        $json = $lines ? json_decode((string)end($lines), true) : null;
        self::$report = is_array($json) ? $json : null;
    }

    private static function report(): array
    {
        self::assertSame(0, self::$exit, 'runner exit: ' . self::$output);
        self::assertIsArray(self::$report, 'runner output: ' . self::$output);
        return self::$report;
    }

    public function testTheRunnerRaisesNoDiagnostics(): void
    {
        self::report();
        self::assertSame('', trim(self::$stderr), 'stderr: ' . self::$stderr);
    }

    public function testTheTurnoverCountsADiscountInKronerPerItem(): void
    {
        $report = self::report();
        self::assertEqualsWithDelta(239.98, $report['turnoverWithoutVat'], 0.001, '2 x (40 - 5) + 100 - 10 % + 2 x 39,99 without VAT ' . json_encode($report));
        self::assertEqualsWithDelta(279.98, $report['turnoverWithVat'], 0.001, 'the same with 25 % VAT on the first two sales ' . json_encode($report));
    }

    public function testTheVatSectionCountsADiscountInKronerPerItem(): void
    {
        $report = self::report();
        self::assertArrayHasKey('25', $report['vat'], json_encode($report));
        self::assertArrayHasKey('0', $report['vat'], json_encode($report));
        self::assertArrayHasKey('sum', $report['vat'], json_encode($report));
        self::assertEqualsWithDelta(160.00, $report['vat']['25'], 0.001, '25 %: 70 + 90 without VAT ' . json_encode($report));
        self::assertEqualsWithDelta(79.98, $report['vat']['0'], 0.001, '0 %: each line rounded to the øre, as settled ' . json_encode($report));
        self::assertEqualsWithDelta($report['turnoverWithoutVat'], $report['vat']['sum'], 0.001, 'SUM of the VAT section ' . json_encode($report));
    }
}
