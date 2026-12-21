<?php
// tests/characterization/debitor/InvoicedOrderDeliveryAddressTest.test.php --- 2026-12-21
//
// SST-1066: an invoiced order (status 3 or higher, the locked view of debitor/ordre.php) with «Vis leveringsadresse»
// only shows its delivery address. The locked view used to draw a delivery-address dropdown whose script never
// parsed (a literal \n in the JavaScript, «daFillDeliveryNtr is not defined»), and the only thing it could have done
// was post clear_delivery=1, which emptied the delivery address of the invoiced order.
// - The locked view draws no dropdown and no script, and shows the delivery company name as text.
// - clear_delivery=1 (a stale page or a hand-made request) leaves the delivery address of an invoiced order alone.
// - On an order that is not invoiced (status below 3, the editable view) clear_delivery=1 still empties the delivery address.
// Each page is drawn in a child process (run_debitor_order_page.php) and read back with a DOM parser.
//
// Requires a local test master (CharacterizationEnv) - skips cleanly otherwise. Data here is synthetic.
//
// History:
// 20261221 CL/MMR SST-1066 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class InvoicedOrderDeliveryAddressTest extends CharacterizationTestCase
{
    /** Markup, both quotes and an ampersand, so the test sees whether the name is drawn as text. */
    private const LEV_NAVN = "Demo <em>Lager</em> & \"Nord\" 'A/S'";

    /** @var array{id:int, kontonr:string} */
    private array $debtor;
    /** @var list<int> */
    private array $orderIds = [];

    protected function setUp(): void
    {
        $this->debtor = self::$fx->debtor();
        foreach ([[true, 0, 'Lager Nord', self::LEV_NAVN, 'Nordvej 2', '2000', 'Nordby'],
            [false, 1, 'Butik Syd', 'Demo Butik Syd', 'Sydvej 3', '3000', 'Sydby']] as [$primary, $sort, $description, $company, $addr, $postnr, $city]) {
            self::rows(
                'INSERT INTO delivery_addresses (account_id, is_primary, sort_order, description, company_name, address_line1, postal_code, city, country)
                 VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9)',
                [$this->debtor['id'], $primary ? 't' : 'f', $sort, $description, $company, $addr, $postnr, $city, 'Danmark']
            );
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->orderIds as $id) {
            self::rows('DELETE FROM ordrelinjer WHERE ordre_id = $1', [$id]);
            self::rows('DELETE FROM ordrer WHERE id = $1', [$id]);
        }
        self::rows('DELETE FROM delivery_addresses WHERE account_id = $1', [$this->debtor['id']]);
        self::rows('DELETE FROM adresser WHERE id = $1', [$this->debtor['id']]);
    }

    /** An order of the debtor at $status with «Vis leveringsadresse» on and the delivery address filled in. */
    private function order(int $status): int
    {
        $id = self::$fx->order($this->debtor, [], ['status' => $status])['id'];
        $this->orderIds[] = $id;
        self::rows(
            "UPDATE ordrer SET vis_lev_addr = 'on', lev_navn = $1, lev_addr1 = 'Nordvej 2', lev_postnr = '2000', lev_bynavn = 'Nordby',
                    lev_land = 'Danmark', lev_kontakt = 'Anna Test', lev_email = 'lager@example.invalid' WHERE id = $2",
            [self::LEV_NAVN, $id]
        );
        return $id;
    }

    /** @return array{status:int, html:string, warnings:list<string>} */
    private function page(int $id, string $body = ''): array
    {
        $res = $this->runChildJson('run_debitor_order_page.php', ["id=$id", CharacterizationEnv::sessionId(), $body]);
        $this->assertStringNotContainsString('Fatal error', $res['html'], 'debitor/ordre.php crashed');
        return $res;
    }

    /** @return array<string, mixed> the stored delivery fields of the order */
    private static function delivery(int $id): array
    {
        return self::one('SELECT lev_navn, lev_addr1, lev_postnr, lev_bynavn, lev_kontakt, lev_email FROM ordrer WHERE id = $1', [$id]);
    }

    private static function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'));
        libxml_clear_errors();
        return new DOMXPath($doc);
    }

    public function test_an_invoiced_order_shows_its_delivery_company_name_as_text_without_the_dropdown(): void
    {
        $id = $this->order(3);

        $html = $this->page($id)['html'];

        $this->assertStringNotContainsString('da_select_ntr', $html, 'no delivery-address dropdown on the locked order');
        $this->assertStringNotContainsString('daFillDeliveryNtr', $html, 'no dropdown script on the locked order');
        $cells = self::xpath($html)->query("//tr[contains(@class, 'tableTexting2')][td[1]/b and following-sibling::tr[1]/td[2][normalize-space(.)='Nordvej 2']]/td[2]");
        $this->assertSame(1, $cells->length, 'one delivery company-name row, followed by the delivery street');
        $cell = $cells->item(0);
        $this->assertSame(self::LEV_NAVN, $cell->textContent, 'the delivery company name is shown as stored');
        $this->assertSame(0, (new DOMXPath($cell->ownerDocument))->query('.//*', $cell)->length, 'the name is text, not markup');
    }

    public function test_a_stale_clear_request_keeps_the_delivery_address_of_an_invoiced_order(): void
    {
        $id = $this->order(3);
        $before = self::delivery($id);

        $this->page($id, "id=$id&clear_delivery=1");

        $this->assertSame(self::LEV_NAVN, $before['lev_navn']);
        $this->assertSame($before, self::delivery($id), 'the invoiced order keeps its delivery address');
    }

    public function test_the_dropdown_still_clears_the_delivery_address_of_an_editable_order(): void
    {
        $id = $this->order(1);

        // What the editable view's «Ingen leveringsadresse» (daFillDelivery) posts.
        $this->page($id, "id=$id&clear_delivery=1");

        $this->assertSame(
            ['lev_navn' => '', 'lev_addr1' => '', 'lev_postnr' => '', 'lev_bynavn' => '', 'lev_kontakt' => '', 'lev_email' => ''],
            self::delivery($id),
            'an order that is not invoiced loses its delivery address, as before'
        );
    }
}
