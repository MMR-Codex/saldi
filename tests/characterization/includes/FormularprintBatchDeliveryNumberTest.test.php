<?php
// tests/characterization/includes/FormularprintBatchDeliveryNumberTest.test.php
//
// Delivery notes in a batch print (formularprint() with id -1 and ?skriv=<ids>, as Massefakturering opens
// it with formular=4,3) each carry their own order's latest delivery number and delivered quantity
// (SST-1194). Before, the number found for the first delivery note was kept for the rest of the batch,
// so an order with fewer deliveries got a number it does not have and an empty quantity. A delivery
// number chosen for a single delivery note is still used. The print runs in a child process
// (run_formularprint_delivery.php), as the browser print does, and the test reads the PostScript it wrote.
//
// Requires the characterization DB env - skips cleanly otherwise.
//
// History:
// 20261220 CL/MMR SST-1194: created.

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../support/CharacterizationEnv.php';

final class FormularprintBatchDeliveryNumberTest extends TestCase
{
    /** @var resource|\PgSql\Connection */
    private static $tenant;
    private static int $debtorId;
    private static int $next = 11940;

    public static function setUpBeforeClass(): void
    {
        $reason = CharacterizationEnv::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        CharacterizationEnv::bootstrapTenant(static::class);
        self::$tenant = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        $dg = CharacterizationEnv::one(self::$tenant, "SELECT kodenr FROM grupper WHERE art = 'DG' ORDER BY kodenr LIMIT 1");
        $debtor = CharacterizationEnv::one(
            self::$tenant,
            "INSERT INTO adresser (kontonr, firmanavn, addr1, postnr, bynavn, email, art, gruppe, betalingsbet, betalingsdage)
             VALUES (91194, 'Levering Kunde', 'Leveringsvej 1', '8000', 'Aarhus', 'levering@example.invalid', 'D', $1, 'Netto', 8)
             RETURNING id",
            [$dg ? (int)$dg['kodenr'] : 1]
        );
        self::$debtorId = (int)$debtor['id'];
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$tenant) && self::$tenant) {
            pg_close(self::$tenant);
            self::$tenant = null;
            CharacterizationEnv::teardownTenant();
        }
    }

    /**
     * A posted invoice with a delivery address and one item line, delivered 1 piece per delivery.
     *
     * @return array{int, int} the order id and its order number
     */
    private function order(string $item, int $deliveries): array
    {
        $nr = ++self::$next;
        $order = CharacterizationEnv::one(
            self::$tenant,
            "INSERT INTO ordrer (firmanavn, addr1, postnr, bynavn, email, betalingsbet, betalingsdage, kontonr, art, valuta,
                                 ordredate, levdate, fakturadate, ordrenr, fakturanr, sum, moms, momssats, status, konto_id,
                                 udskriv_til, sprog, lev_navn, lev_addr1, lev_postnr, lev_bynavn)
             VALUES ('Levering Kunde', 'Leveringsvej 1', '8000', 'Aarhus', 'levering@example.invalid', 'Netto', 8, 91194, 'DO', 'DKK',
                     '2026-10-01', '2026-10-01', '2026-10-01', $1, $2, $3, $4, 25, 3, $5,
                     'PDF', 'Dansk', 'Levering Lager', 'Lagervej 2', '8200', 'Aarhus N')
             RETURNING id",
            [$nr, (string)$nr, 100 * $deliveries, 25 * $deliveries, self::$debtorId]
        );
        $orderId = (int)$order['id'];
        $line = CharacterizationEnv::one(
            self::$tenant,
            "INSERT INTO ordrelinjer (ordre_id, vare_id, varenr, beskrivelse, enhed, posnr, antal, leveret, pris, rabat, momssats, procent)
             VALUES ($1, 0, $2, $3, 'stk', 1, $4, $4, 100.00, 0, 25, 100)
             RETURNING id",
            [$orderId, "V$nr", $item, $deliveries]
        );
        for ($levNr = 1; $levNr <= $deliveries; $levNr++) {
            CharacterizationEnv::rows(
                self::$tenant,
                "INSERT INTO batch_salg (linje_id, ordre_id, vare_id, antal, pris, lev_nr, salgsdate, fakturadate)
                 VALUES ($1, $2, 0, 1, 100.00, $3, '2026-10-01', '2026-10-01')",
                [(int)$line['id'], $orderId, $levNr]
            );
        }
        return [$orderId, $nr];
    }

    /**
     * Runs the print in a child process.
     *
     * @param list<int> $orderIds
     * @return string the whole PostScript the print wrote
     */
    private function printed(array $orderIds, string $formular, int $levNr = 0): string
    {
        $res = CharacterizationEnv::runChild(
            __DIR__ . '/../support/run_formularprint_delivery.php',
            [implode(',', $orderIds), $formular, CharacterizationEnv::testDb(), $levNr]
        );
        $lines = array_values(array_filter(explode("\n", trim($res['stdout']))));
        $json = $lines !== [] ? json_decode(end($lines), true) : null;
        $this->assertIsArray($json, "the print must finish (stdout: {$res['stdout']} stderr: {$res['stderr']})");
        $this->assertSame('OK', $json['returned']);
        $ps = implode('', array_filter($json['print_files'], fn(string $name): bool => str_ends_with($name, '.ps'), ARRAY_FILTER_USE_KEY));
        $this->assertStringStartsWith('%!', $ps);
        return $ps;
    }

    /** The page of $ps that shows $item on a delivery note («Følgeseddel» in the standard layout). */
    private function deliveryPage(string $ps, string $item): string
    {
        foreach (preg_split('/showpage/', $ps) as $page) {
            if (str_contains($page, "($item)") && str_contains($page, 'lgeseddel)')) {
                return $page;
            }
        }
        $this->fail("no delivery note shows $item");
    }

    /**
     * The delivered quantity on the delivery note line: the standard layout prints it right-aligned
     * (lev_antal, then lev_rest) at the height of the item description.
     */
    private function deliveredQuantity(string $page, string $item): string
    {
        $this->assertSame(1, preg_match('/[\d.]+ ([\d.]+) moveto \(' . preg_quote($item, '/') . '\) /', $page, $m), "no line for $item");
        $count = preg_match_all('/([\d.]+) ' . preg_quote($m[1], '/') . ' moveto \(([^)]*)\) 0 0 0 setrgbcolor dup stringwidth/', $page, $right, PREG_SET_ORDER);
        $this->assertGreaterThan(0, $count, "no quantity on the line for $item");
        usort($right, fn(array $a, array $b): int => (float)$a[1] <=> (float)$b[1]);
        return $right[0][2];
    }

    public function testEachDeliveryNoteInAnInvoiceBatchHasItsOwnOrdersLatestDelivery(): void
    {
        [$twice, $twiceNr] = $this->order('Leveret to gange', 2);
        [$once, $onceNr] = $this->order('Leveret en gang', 1);

        foreach ([[$twice, $once], [$once, $twice]] as $batch) {
            $ps = $this->printed($batch, '4,3');

            $page = $this->deliveryPage($ps, 'Leveret to gange');
            $this->assertStringContainsString("($twiceNr-2)", $page);
            $this->assertSame('1', $this->deliveredQuantity($page, 'Leveret to gange'));

            $page = $this->deliveryPage($ps, 'Leveret en gang');
            $this->assertStringContainsString("($onceNr-1)", $page);
            $this->assertStringNotContainsString("($onceNr-2)", $page);
            $this->assertSame('1', $this->deliveredQuantity($page, 'Leveret en gang'));
        }
    }

    public function testADeliveryNumberChosenForOneDeliveryNoteIsStillUsed(): void
    {
        [$order, $nr] = $this->order('Valgt levering', 2);

        $page = $this->deliveryPage($this->printed([$order], '3', 1), 'Valgt levering');

        $this->assertStringContainsString("($nr-1)", $page);
        $this->assertStringNotContainsString("($nr-2)", $page);
    }
}
