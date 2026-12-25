<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../support/CharacterizationEnv.php';

// 20261225 CL/MMR SST-1306 The POS X/Z-report's VAT section («MVA / Salg») shows each rate's sales without VAT, so the section adds up to the turnover without VAT.
//                 An item group's «Totalt» is its sales with VAT to the øre.
//                 Before the fix the VAT section took the rate as a share of the price with VAT (125 kr. with 25 % showed 93,75 instead of 100,00).
//                 Each item's sales with VAT were also rounded to the nearest 5 kr. before they were added to «Totalt» (an item sold for 125 + 124 showed 250).
//                 The legacy report functions run in a child process (support/run_zreport_vat_groups.php) against an isolated schema, as ZReportPosOrdersOnlyTest does.
// 20261225 CL/MMR SST-1306 The child's exit code and stderr are checked: only the known legacy count/sellPrice note may appear, and vatPayments() raises none (review round 1).
final class ZReportVatAndGroupTotalsTest extends TestCase
{
    private const RUNNER = __DIR__ . '/../support/run_zreport_vat_groups.php';

    /** @var array{vat: array<string, float>, groups: array<string, float>, turnoverWithoutVat: float, turnoverWithVat: float}|null */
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

    public function testTheRunnerRaisesNoDiagnosticsBeyondTheKnownLegacyNote(): void
    {
        self::report();
        $other = preg_replace('/^NOTE: setCountAndTotal\(\) raised the known legacy count\/sellPrice warnings \d+ time\(s\)$/m', '', self::$stderr);
        $other = preg_replace('/^NOTE: vatPayments\(\) raised the legacy .* warning 0 time\(s\)$/m', '', (string)$other);
        self::assertSame('', trim((string)$other), 'stderr: ' . self::$stderr);
    }

    public function testTheVatSectionShowsEachRatesSalesWithoutVat(): void
    {
        $report = self::report();
        self::assertEqualsWithDelta(199.20, $report['vat']['25'] ?? null, 0.001, '25 %: 100 + 99,20 without VAT ' . json_encode($report));
        self::assertEqualsWithDelta(50.00, $report['vat']['0'] ?? null, 0.001, '0 %: the VAT-free sale ' . json_encode($report));
    }

    public function testTheVatSectionAddsUpToTheTurnoverWithoutVat(): void
    {
        $report = self::report();
        self::assertEqualsWithDelta(249.20, $report['turnoverWithoutVat'], 0.001, 'turnover without VAT, as before');
        self::assertEqualsWithDelta($report['turnoverWithoutVat'], $report['vat']['sum'] ?? null, 0.001, 'SUM of the VAT section ' . json_encode($report));
    }

    public function testAnItemGroupsTotalIsItsSalesWithVatToTheOere(): void
    {
        $report = self::report();
        self::assertEqualsWithDelta(249.00, $report['groups']['Tilbehør'] ?? null, 0.001, '125 + 124 with VAT, not rounded to 5 kr. ' . json_encode($report));
        self::assertEqualsWithDelta(50.00, $report['groups']['Gebyr'] ?? null, 0.001, 'the VAT-free group, as before ' . json_encode($report));
    }
}
