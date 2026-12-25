<?php
// tests/characterization/kreditor/CreditorOrderDeliveryAddressTest.test.php
//
// «Leveringsadresse» on a purchase order (kreditor/orderIncludes/dropshipping.php) copies the picked address to the
// order's delivery address. A new order that is not saved yet has no id: the button linked to the page without one,
// and the pick then updated «where id=» (a database error: error box and error mail) or «where id=0» (nothing), so
// the picked address was lost. The button now waits until the order is saved, and the page reads both ids as numbers
// and writes nothing without an order.
//
// Requires the test PostgreSQL server - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1314 Created.
//                 The page runs with E_ALL; a fatal error fails every test, and a separate test wants no diagnostic raised in the page (Codex round 1).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class CreditorOrderDeliveryAddressTest extends CharacterizationTestCase
{
    /**
     * One GET request to the delivery address page; the page redirects (header + exit) after a pick. Fails when the
     * page stops with a fatal error; the diagnostics raised in the page itself (not in the includes, which keep their
     * own legacy floor) are returned for test_a_pick_raises_no_diagnostic_in_the_page().
     *
     * @return array{stdout:string, stderr:string, page:string, pageDiagnostics:list<string>}
     */
    private static function pick(array $get): array
    {
        $file = tempnam(sys_get_temp_dir(), 'dsaddr');
        $res = self::runChild('run_dropshipping_page.php', [json_encode(['get' => $get]), CharacterizationEnv::sessionId(), $file]);
        $page = (string)file_get_contents($file);
        $diagnostics = json_decode((string)file_get_contents("$file.diagnostics.json"), true);
        foreach ([$file, "$file.diagnostics.json"] as $f) {
            self::assertTrue(unlink($f), "could not remove $f");
        }
        self::assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], $res['stderr']);
        self::assertIsArray($diagnostics, 'the runner wrote no diagnostics');
        $pageDiagnostics = [];
        foreach ($diagnostics as $d) {
            self::assertNotSame(E_ERROR, $d['type'] ?? null, 'the page stopped: ' . ($d['message'] ?? ''));
            if (str_ends_with((string)($d['file'] ?? ''), '/kreditor/orderIncludes/dropshipping.php')) {
                $pageDiagnostics[] = ($d['message'] ?? '') . ' line ' . ($d['line'] ?? '');
            }
        }
        return $res + ['page' => $page, 'pageDiagnostics' => $pageDiagnostics];
    }

    public function test_a_pick_raises_no_diagnostic_in_the_page(): void
    {
        $address = self::$fx->creditor(['firmanavn' => 'Lager Midt']);
        $order = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => self::$fx->item(), 'antal' => 1, 'pris' => 10.0]], ['status' => 0]);

        // The address list and a pick from it, with the parameters its links send (no search)
        $this->assertSame([], self::pick(['id' => (string)$order['id']])['pageDiagnostics'], 'the address list');
        $this->assertSame([], self::pick(['id' => (string)$order['id'], 'adresse' => (string)$address['id']])['pageDiagnostics'], 'the pick');
    }

    /** The open order page as kreditor/ordre.php renders it. */
    private static function orderPage(array $get): string
    {
        $file = tempnam(sys_get_temp_dir(), 'dsorder');
        $req = tempnam(sys_get_temp_dir(), 'dsreq');
        file_put_contents($req, json_encode(['get' => $get, 'post' => []]));
        $res = self::runChild('run_kreditor_ordre_page.php', [$req, CharacterizationEnv::sessionId(), $file]);
        $page = (string)file_get_contents($file);
        foreach ([$file, $req, "$file.diagnostics.json"] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        self::assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], $res['stderr']);
        return $page;
    }

    public function test_picking_an_address_on_a_saved_order_sets_the_delivery_address(): void
    {
        $address = self::$fx->creditor(['firmanavn' => 'Lager Nord']);
        $order = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => self::$fx->item(), 'antal' => 1, 'pris' => 10.0]], ['status' => 0]);

        $res = self::pick(['id' => (string)$order['id'], 'adresse' => (string)$address['id']]);

        $this->assertStringNotContainsString('db_modify failed', $res['stderr']);
        $this->assertSame('Lager Nord', self::one('SELECT lev_navn FROM ordrer WHERE id = $1', [$order['id']])['lev_navn']);
    }

    public function test_a_pick_with_order_id_0_changes_no_order(): void
    {
        $address = self::$fx->creditor(['firmanavn' => 'Lager Syd']);

        $res = self::pick(['id' => '0', 'adresse' => (string)$address['id']]);

        $this->assertStringNotContainsString('Uforudset h', $res['page'], 'no error message');
        $this->assertSame('0', (string)self::one("SELECT count(*) AS n FROM ordrer WHERE lev_navn = 'Lager Syd'")['n'], 'no order gets the address');
    }

    public function test_a_pick_with_an_empty_order_id_gives_no_database_error(): void
    {
        $address = self::$fx->creditor(['firmanavn' => 'Lager Øst']);

        $res = self::pick(['id' => '', 'adresse' => (string)$address['id']]);

        $this->assertStringNotContainsString('Uforudset h', $res['page'], 'no error message');
        $this->assertSame('0', (string)self::one("SELECT count(*) AS n FROM ordrer WHERE lev_navn = 'Lager Øst'")['n'], 'no order gets the address');
    }

    public function test_the_order_id_is_read_as_a_number(): void
    {
        $address = self::$fx->creditor(['firmanavn' => 'Lager Vest']);
        $a = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => self::$fx->item(), 'antal' => 1, 'pris' => 10.0]], ['status' => 0]);
        $b = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => self::$fx->item(), 'antal' => 1, 'pris' => 10.0]], ['status' => 0]);

        $res = self::pick(['id' => $a['id'] . ' or id=' . $b['id'], 'adresse' => (string)$address['id']]);

        $this->assertStringNotContainsString('db_modify failed', $res['stderr']);
        $this->assertSame('Lager Vest', (string)self::one('SELECT lev_navn FROM ordrer WHERE id = $1', [$a['id']])['lev_navn'], 'the order in the link gets the address');
        $this->assertNotSame('Lager Vest', (string)self::one('SELECT lev_navn FROM ordrer WHERE id = $1', [$b['id']])['lev_navn'], 'no other order changes');
    }

    public function test_a_new_purchase_order_shows_leveringsadresse_only_once_it_is_saved(): void
    {
        $this->assertStringNotContainsString('orderIncludes/dropshipping.php', self::orderPage([]), 'no button before the order has an id');

        $order = self::$fx->creditorOrder(self::$fx->creditor(), [['item' => self::$fx->item(), 'antal' => 1, 'pris' => 10.0]], ['status' => 0]);
        $this->assertStringContainsString("orderIncludes/dropshipping.php?id={$order['id']}'", self::orderPage(['id' => (string)$order['id']]));
    }
}
