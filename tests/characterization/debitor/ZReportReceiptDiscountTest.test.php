<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../support/CharacterizationEnv.php';

// 20261225 CL/MMR SST-1335 The POS X/Z-report's receipt section counts a discount in kroner (rabatart 'amount') as kroner per item, with VAT, the way the sale is settled (settlePOS.php).
//                 Before the fix ordersWithDiscount() took the discount as a percentage of the price with VAT: 2 x 50 kr. with 5 kr. off per item showed 5 kr. instead of 12,50 kr.
//                 The legacy report functions run in a child process (support/run_zreport_receipt_discount.php) against an isolated schema, as ZReportAmountDiscountTest does.
final class ZReportReceiptDiscountTest extends TestCase
{
    private const RUNNER = __DIR__ . '/../support/run_zreport_receipt_discount.php';

    /** @var array{count: int, totalPrice: float}|null */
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

    public function testTheDiscountLineCountsADiscountInKronerPerItemWithVat(): void
    {
        $report = self::report();
        self::assertSame(3, $report['count'], 'three discounted lines ' . json_encode($report));
        self::assertEqualsWithDelta(31.00, $report['totalPrice'], 0.001, '2 x 5 kr. + 25 % VAT, 10 % of 125 kr., 3 x 2 kr. without VAT ' . json_encode($report));
    }
}
