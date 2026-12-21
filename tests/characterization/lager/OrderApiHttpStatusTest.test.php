<?php
// tests/characterization/lager/OrderApiHttpStatusTest.test.php
//
// Regression test for SST-1217: Bestil (lager/orderapi.php) and the HTTP status its callers judge it by.
//
// Lager > Indkøb (lager/lister/indkøb.php) and the product card (lager/varekort.php) post vare_id and antal to
// lager/orderapi.php with fetch() and read only the HTTP status: 200 shows «Bestillinger oprettet» or «Ordren blev
// gennemført». An item whose only supplier line was not on position 1 got an order header without a line and 200. A
// refused order must answer with an error status, and with output_buffering off that status can only be sent while
// nothing has been printed: online.php's page head, <body> tag or button styles before it left the refusal at 200.
//
// Runs the real endpoint against the class's own test database, without output buffering
// (support/run_orderapi_request.php). Each test has its own supplier and item, so today's open order of one test is
// never reused by another.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261221 CL/MMR SST-1217 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class OrderApiHttpStatusTest extends CharacterizationTestCase
{
    private const ENDPOINT = 'lager/orderapi.php';

    /** @var array{id:int, kontonr:string} */
    private array $supplier;
    /** @var array{id:int, varenr:string, salgspris:float, kostpris:float, gruppe:int} */
    private array $item;

    protected function setUp(): void
    {
        $this->supplier = self::$fx->creditor();
        $this->item = self::$fx->item(['beholdning' => 0]);
    }

    protected function tearDown(): void
    {
        self::rows('DELETE FROM ordrelinjer WHERE ordre_id IN (SELECT id FROM ordrer WHERE konto_id = $1)', [$this->supplier['id']]);
        self::rows("DELETE FROM ordrer WHERE konto_id = $1 AND art = 'KO'", [$this->supplier['id']]);
        self::rows('DELETE FROM serienr WHERE vare_id = $1', [$this->item['id']]);
        self::rows('DELETE FROM vare_lev WHERE vare_id = $1', [$this->item['id']]);
        self::rows('DELETE FROM varer WHERE id = $1', [$this->item['id']]);
        self::rows('DELETE FROM adresser WHERE id = $1', [$this->supplier['id']]);
    }

    /** The item's only supplier line, on the given position (null: none). */
    private function supplierLine(?int $posnr, string $levVarenr = 'LEV-1'): void
    {
        self::rows(
            'INSERT INTO vare_lev (posnr, lev_id, vare_id, lev_varenr, kostpris) VALUES ($1, $2, $3, $4, 55.5)',
            [$posnr, $this->supplier['id'], $this->item['id'], $levVarenr]
        );
    }

    /**
     * One Bestil, as Lager > Indkøb posts it.
     *
     * @return array{status:int, html:string, warnings:list<string>}
     */
    private function bestil(string $antal): array
    {
        $res = $this->runChildJson('run_orderapi_request.php', [
            http_build_query(['vare_id' => (string)$this->item['id'], 'antal' => $antal]),
            CharacterizationEnv::sessionId(),
        ]);
        return ['status' => (int)$res['status'], 'html' => (string)$res['html'], 'warnings' => $res['warnings']];
    }

    /**
     * Nothing the request raised may come from the endpoint itself (doc/ai/convention_testing_error_visibility.md); a
     * status that could not be sent shows up here as a warning. online.php printed nothing before the status.
     *
     * @param array{status:int, html:string, warnings:list<string>} $res
     */
    private function assertNothingPrintedBeforeTheStatus(array $res): void
    {
        $own = array_values(array_filter($res['warnings'], static fn(string $w): bool => str_starts_with($w, self::ENDPOINT . ':')));
        $this->assertSame([], $own, 'Bestil raised warnings in ' . self::ENDPOINT);
        $this->assertStringNotContainsString('<style', $res['html'], 'online.php printed its button styles');
        $this->assertStringNotContainsString('<head>', $res['html'], 'online.php printed the page head');
    }

    /** @return list<array{ordre_id:string, lev_varenr:string, antal:string}> the supplier's creditor orders' lines */
    private function orderLines(): array
    {
        return self::rows(
            "SELECT l.ordre_id, l.lev_varenr, l.antal FROM ordrelinjer l JOIN ordrer o ON o.id = l.ordre_id
             WHERE o.konto_id = $1 AND o.art = 'KO' ORDER BY l.id",
            [$this->supplier['id']]
        );
    }

    private function orderCount(): int
    {
        return (int)self::one("SELECT count(*) AS n FROM ordrer WHERE konto_id = $1 AND art = 'KO'", [$this->supplier['id']])['n'];
    }

    /** @return array<string, array{0: int|null}> */
    public static function positions(): array
    {
        return ['the ticket: position 2' => [2], 'no position' => [null], 'position 1, as before' => [1]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('positions')]
    public function test_the_only_supplier_line_puts_the_item_on_the_order(?int $posnr): void
    {
        $this->supplierLine($posnr);

        $res = $this->bestil('3');

        $this->assertSame(200, $res['status']);
        $this->assertSame(1, $this->orderCount());
        $lines = $this->orderLines();
        $this->assertCount(1, $lines, 'the order has no line');
        $this->assertSame('LEV-1', $lines[0]['lev_varenr']);
        $this->assertSame(3.0, (float)$lines[0]['antal']);
        $this->assertNothingPrintedBeforeTheStatus($res);
    }

    public function test_an_item_that_cannot_be_ordered_answers_422_and_opens_no_order(): void
    {
        $this->supplierLine(2);
        self::rows('UPDATE varer SET gruppe = 99999 WHERE id = $1', [$this->item['id']]); // an item group that does not exist

        $res = $this->bestil('3');

        $this->assertSame(422, $res['status'], 'the callers would show the order as made');
        $this->assertSame(0, $this->orderCount(), 'an order without lines was opened');
        $this->assertNothingPrintedBeforeTheStatus($res);
    }

    /** @return array<string, array{0: string, 1: int, 2: int}> antal, status, orders */
    public static function serialQuantities(): array
    {
        return ['3 with 2 serial numbers: refused' => ['3', 422, 0], '2 with 2 serial numbers: ordered' => ['2', 200, 1]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('serialQuantities')]
    public function test_the_serial_number_check_answers_with_the_status(string $antal, int $status, int $orders): void
    {
        $this->supplierLine(2);
        self::rows("UPDATE varer SET serienr = 'on' WHERE id = $1", [$this->item['id']]);
        foreach (['SN-A', 'SN-B'] as $serial) {
            self::rows('INSERT INTO serienr (vare_id, kobslinje_id, serienr) VALUES ($1, 1, $2)', [$this->item['id'], $serial]);
        }

        $res = $this->bestil($antal);

        $this->assertSame($status, $res['status']);
        $this->assertSame($orders, $this->orderCount());
        $this->assertCount($orders, $this->orderLines());
        $this->assertNothingPrintedBeforeTheStatus($res);
    }
}
