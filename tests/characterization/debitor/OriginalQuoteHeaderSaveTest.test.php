<?php
// tests/characterization/debitor/OriginalQuoteHeaderSaveTest.test.php --- 2026-12-23
//
// An original quote (ordrer.art 'OT', the copy Saldi keeps when a case order's quote is approved with Godkend) keeps
// its stored header when Gem, Udskriv or Send is pressed on it (SST-1227). The OT page draws the header fields
// disabled, so a browser does not post them; the save used to store Att. (kontakt) from the customer card, clear
// Att. tlf. (kontakt_tlf), and store the other header fields blank or from the card.
// Gem on an OT also keeps its delivery date (with and without quick invoicing, also an empty one) and leaves the
// customer's delivery addresses (delivery_addresses) alone. Opening an OT without a delivery address, or showing its delivery
// address (Vis leveringsadresse), does not fill it from the customer's primary delivery address.
// An ordinary order still saves the header as typed, and an order made from the customer still takes the card.
//
// Each request runs debitor/ordre.php in a child process (run_debitor_order_page.php) and posts the form the page drew,
// as a browser posts it (PageForm: disabled fields are left out). Requires a local test master (CharacterizationEnv);
// skips cleanly otherwise. All data is made up.
//
// History:
// 20261223 CL/MMR SST-1227 Created.
//                 Codex round 1: the delivery date (quick invoicing on and off, an empty one) and the customer's delivery addresses.
//                 A phone number with an apostrophe, as the live twin escapes the stored values itself.
//                 Codex round 2: an OT without a delivery address, opened and saved with the delivery address shown.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class OriginalQuoteHeaderSaveTest extends CharacterizationTestCase
{
    /** The header columns the OT page draws disabled, with values that differ from the customer card. */
    private const HEADER = [
        'firmanavn' => "Ordre O'Neil \"A\" & B ApS",
        'addr1' => 'Ordrevej 7',
        'addr2' => "c/o O'Neil",
        'postnr' => '5000',
        'bynavn' => 'Odense C',
        'land' => 'Sverige',
        'kontakt' => 'Hans',
        'kontakt_tlf' => '22222222',
        'cvrnr' => '12345678',
        'ean' => '5790000000001',
        'institution' => 'Afd. 4',
        'phone' => "3333'4444",
        'lev_navn' => "Lager \"Syd\" O'Brien",
        'lev_addr1' => 'Levvej 3',
        'lev_addr2' => 'Port 2',
        'lev_postnr' => '6000',
        'lev_bynavn' => 'Kolding',
        'lev_land' => 'Norge',
        'lev_email' => 'lev@example.invalid',
        'lev_kontakt' => 'Lene',
        'ordredate' => '2026-11-02',
        'levdate' => '2026-11-20',
        'betalingsbet' => 'Lb. md',
        'betalingsdage' => '30',
        'momssats' => '12.5',
    ];

    /** @var array{id:int, kontonr:string} */
    private array $debtor;
    /** @var list<int> */
    private array $orders = [];
    private int $caseId = 0;
    /** grupper DIV 3 box4 (hurtigfakturering) before the test, restored in tearDown() */
    private ?array $quickInvoicing = null;
    /** @var list<array<string, string>> the «Vis leveringsadresse» settings rows before the test, restored in tearDown() */
    private array $showDelivery = [];

    protected function setUp(): void
    {
        $this->quickInvoicing = self::one("SELECT box4 FROM grupper WHERE art = 'DIV' AND kodenr = 3");
        $this->quickInvoicingOn(false);
        $this->showDelivery = self::rows("SELECT id, var_value FROM settings WHERE var_name = 'vis_lev_addr' AND var_grp = 'ordrer'");
        // The card has no Att. and other details, so a header read from the card shows up in every column.
        $this->debtor = self::$fx->debtor(['betalingsbet' => 'Netto', 'betalingsdage' => 8]);
        self::rows("UPDATE adresser SET kontakt = '', tlf = '99999999', cvrnr = '87654321' WHERE id = $1", [$this->debtor['id']]);
        self::rows(
            "INSERT INTO ansatte (konto_id, navn, mobil, posnr) VALUES ($1, 'Peter', '11111111', 1), ($1, 'Hans', '22222222', 2)",
            [$this->debtor['id']]
        );
    }

    protected function tearDown(): void
    {
        if ($this->quickInvoicing !== null) {
            self::rows("UPDATE grupper SET box4 = $1 WHERE art = 'DIV' AND kodenr = 3", [$this->quickInvoicing['box4']]);
        }
        self::rows('DELETE FROM delivery_addresses WHERE account_id = $1', [$this->debtor['id']]);
        $keep = array_map(static fn(array $r): int => (int)$r['id'], $this->showDelivery);
        foreach (self::rows("SELECT id FROM settings WHERE var_name = 'vis_lev_addr' AND var_grp = 'ordrer'") as $r) {
            if (!in_array((int)$r['id'], $keep, true)) {
                self::rows('DELETE FROM settings WHERE id = $1', [(int)$r['id']]);
            }
        }
        foreach ($this->showDelivery as $r) {
            self::rows('UPDATE settings SET var_value = $1 WHERE id = $2', [$r['var_value'], (int)$r['id']]);
        }
        foreach ($this->orders as $orderId) {
            self::rows('DELETE FROM ordrelinjer WHERE ordre_id = $1', [$orderId]);
            self::rows('DELETE FROM ordrer WHERE id = $1', [$orderId]);
        }
        self::rows('DELETE FROM ordrer WHERE konto_id = $1', [$this->debtor['id']]);
        if ($this->caseId) {
            self::rows('DELETE FROM sager WHERE id = $1', [$this->caseId]);
        }
        self::rows('DELETE FROM ansatte WHERE konto_id = $1', [$this->debtor['id']]);
        self::rows('DELETE FROM adresser WHERE id = $1', [$this->debtor['id']]);
    }

    /** Hurtigfakturering (grupper DIV 3 box4) on or off. */
    private function quickInvoicingOn(bool $on): void
    {
        self::rows("UPDATE grupper SET box4 = $1 WHERE art = 'DIV' AND kodenr = 3", [$on ? 'on' : '']);
    }

    /** @return list<array<string, string>> the customer's delivery addresses */
    private function deliveryAddresses(): array
    {
        return self::rows(
            'SELECT id, company_name, address_line1, address_line2, postal_code, city, country, contact_name, email, is_primary::text AS is_primary
             FROM delivery_addresses WHERE account_id = $1 ORDER BY id',
            [$this->debtor['id']]
        );
    }

    /** The page's HTML through run_debitor_order_page.php; a GET when $post is empty. It must not have crashed. */
    private function page(string $query, array $post = []): string
    {
        $res = $this->runChildJson('run_debitor_order_page.php', [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post)]);
        $this->assertStringNotContainsString('Fatal error', $res['html'], "debitor/ordre.php?$query crashed");
        $own = array_values(array_filter($res['warnings'], static fn(string $w): bool => str_contains($w, 'debitor/ordre.php:') && str_contains($w, 'lockedOtHeader')));
        $this->assertSame([], $own, 'the change raises no PHP warning');
        return $res['html'];
    }

    /** An order of the debtor with the header above, as the approval leaves an OT (status 0). */
    private function order(string $art, bool $onCase = false): int
    {
        $orderId = self::$fx->order($this->debtor, [], ['art' => $art, 'status' => 0, 'firmanavn' => self::HEADER['firmanavn']])['id'];
        $this->orders[] = $orderId;
        $set = [];
        $params = [];
        foreach (self::HEADER as $column => $value) {
            $params[] = $value;
            $set[] = "$column = $" . count($params);
        }
        $params[] = $orderId;
        self::rows('UPDATE ordrer SET ' . implode(', ', $set) . ' WHERE id = $' . count($params), $params);
        if ($art !== 'OT') {
            // An ordinary order posts its phone; live (before SST-1031) writes a posted phone unescaped, outside this ticket.
            self::rows("UPDATE ordrer SET phone = '33334444' WHERE id = $1", [$orderId]);
        }
        if ($onCase) {
            $case = self::one(
                "INSERT INTO sager (konto_id, firmanavn, beskrivelse) VALUES ($1, 'SST1227 sag', 'SST1227 test') RETURNING id",
                [$this->debtor['id']]
            );
            $this->caseId = (int)$case['id'];
            self::rows('UPDATE ordrer SET sag_id = $1 WHERE id = $2', [$this->caseId, $orderId]);
        }
        return $orderId;
    }

    /** @return array<string, string> the header columns as stored */
    private function header(int $orderId): array
    {
        $row = self::one('SELECT ' . implode(', ', array_keys(self::HEADER)) . ' FROM ordrer WHERE id = $1', [$orderId]);
        $row['momssats'] = (string)(float)$row['momssats'];
        $row['betalingsdage'] = (string)(int)$row['betalingsdage'];
        $row['levdate'] = (string)$row['levdate'];
        return array_map('strval', $row);
    }

    /** @return array<string, string> the expected header, in the form header() returns it */
    private static function expected(): array
    {
        $expected = self::HEADER;
        $expected['momssats'] = (string)(float)$expected['momssats'];
        return $expected;
    }

    /** Presses a button on the drawn order page, with the fields a browser posts, and returns the page's answer. */
    private function press(int $orderId, string $button, string $label, array $typed = []): string
    {
        $form = PageForm::fields($this->page("id=$orderId"), 'ordre');
        foreach ($typed as $name => $value) {
            $form[$name] = $value;
        }
        $form[$button] = $label;
        return $this->page("id=$orderId", $form);
    }

    /** @return array<string, array{0:string, 1:string, 2:bool, 3:bool}> button, label, on a case, quick invoicing */
    public static function buttons(): array
    {
        return [
            'Gem' => ['save', 'Gem', false, false],
            'Udskriv' => ['print', 'Udskriv', false, false],
            'Send' => ['send', 'Send', false, false],
            'Gem on a case' => ['save', 'Gem', true, false],
            'Udskriv on a case' => ['print', 'Udskriv', true, false],
            'Gem, quick invoicing' => ['save', 'Gem', false, true],
            'Gem on a case, quick invoicing' => ['save', 'Gem', true, true],
            'Udskriv, quick invoicing' => ['print', 'Udskriv', false, true],
        ];
    }

    #[DataProvider('buttons')]
    public function test_a_button_on_an_original_quote_keeps_its_stored_header(string $button, string $label, bool $onCase, bool $quick): void
    {
        $this->quickInvoicingOn($quick);
        $orderId = $this->order('OT', $onCase);
        $form = PageForm::fields($this->page("id=$orderId"), 'ordre');
        $this->assertArrayNotHasKey('kontakt_tlf', $form, 'the OT page draws Att. tlf. disabled, so a browser does not post it');
        $this->assertArrayNotHasKey('firmanavn', $form, 'nor the name');

        $this->press($orderId, $button, $label);

        $this->assertSame(self::expected(), $this->header($orderId), "$label on the OT keeps every stored header field");
        $this->assertSame('OT', self::one('SELECT art FROM ordrer WHERE id = $1', [$orderId])['art'], 'it is still an OT');
    }

    public function test_a_second_save_of_an_original_quote_still_keeps_it(): void
    {
        $orderId = $this->order('OT', true);
        $this->press($orderId, 'save', 'Gem');
        $this->press($orderId, 'save', 'Gem');
        $this->assertSame(self::expected(), $this->header($orderId));
    }

    /** @return array<string, array{0:bool}> quick invoicing */
    public static function quickInvoicing(): array
    {
        return ['quick invoicing off' => [false], 'quick invoicing on' => [true]];
    }

    #[DataProvider('quickInvoicing')]
    public function test_an_original_quote_without_a_delivery_date_keeps_none(bool $quick): void
    {
        $this->quickInvoicingOn($quick);
        $orderId = $this->order('OT');
        self::rows('UPDATE ordrer SET levdate = NULL WHERE id = $1', [$orderId]);
        $this->press($orderId, 'save', 'Gem');
        $row = self::one('SELECT levdate, ordredate FROM ordrer WHERE id = $1', [$orderId]);
        $this->assertNull($row['levdate'], 'the OT still has no delivery date');
        $this->assertSame(self::HEADER['ordredate'], $row['ordredate']);
    }

    public function test_gem_on_an_original_quote_leaves_the_customers_delivery_addresses_alone(): void
    {
        // A primary address of today, and an older one under the OT's delivery name with newer details.
        self::rows(
            "INSERT INTO delivery_addresses (account_id, company_name, address_line1, postal_code, city, country, is_primary, sort_order)
             VALUES ($1, 'Current', 'Now 1', '7000', 'Fredericia', 'Danmark', true, 0),
                    ($1, $2, 'Nyere vej 5', '6000', 'Kolding', 'Danmark', false, 1)",
            [$this->debtor['id'], self::HEADER['lev_navn']]
        );
        $before = $this->deliveryAddresses();
        $orderId = $this->order('OT', true);

        $this->press($orderId, 'save', 'Gem');
        $this->assertSame($before, $this->deliveryAddresses(), 'Gem on the OT changes no delivery address');
        $this->press($orderId, 'save', 'Gem');
        $this->assertSame($before, $this->deliveryAddresses(), 'nor a second Gem');
        $this->assertSame(self::expected(), $this->header($orderId));
    }

    /** @return array<string, string> the order's delivery fields */
    private function delivery(int $orderId): array
    {
        return self::one('SELECT lev_navn, lev_addr1, lev_postnr FROM ordrer WHERE id = $1', [$orderId]);
    }

    /** An order of the given art without a delivery address, for a customer whose primary delivery address is Current. */
    private function orderWithoutDeliveryAddress(string $art): int
    {
        self::rows(
            "INSERT INTO delivery_addresses (account_id, company_name, address_line1, postal_code, city, country, is_primary, sort_order)
             VALUES ($1, 'Current', 'Now 1', '1000', 'Kobenhavn K', 'Danmark', true, 0)",
            [$this->debtor['id']]
        );
        $orderId = $this->order($art, true);
        self::rows(
            "UPDATE ordrer SET lev_navn = '', lev_addr1 = '', lev_addr2 = '', lev_postnr = '', lev_bynavn = '', lev_land = '',
                               lev_kontakt = '', lev_email = '' WHERE id = $1",
            [$orderId]
        );
        return $orderId;
    }

    public function test_showing_the_delivery_address_of_an_original_quote_without_one_leaves_it_empty(): void
    {
        $orderId = $this->orderWithoutDeliveryAddress('OT');
        $addresses = $this->deliveryAddresses();
        $empty = ['lev_navn' => '', 'lev_addr1' => '', 'lev_postnr' => ''];
        $expected = array_merge(self::expected(), array_fill_keys(['lev_navn', 'lev_addr1', 'lev_addr2', 'lev_postnr', 'lev_bynavn', 'lev_land', 'lev_kontakt', 'lev_email'], ''));

        $this->page("id=$orderId");
        $this->assertSame($empty, $this->delivery($orderId), 'opening the OT with the delivery address hidden');
        $this->press($orderId, 'save', 'Gem', ['vis_lev_addr' => 'on']); // Vis leveringsadresse: the page saves with Gem
        $this->assertSame($empty, $this->delivery($orderId), 'showing the delivery address');
        $this->page("id=$orderId");
        $this->assertSame($empty, $this->delivery($orderId), 'opening the OT with the delivery address shown');
        $this->press($orderId, 'save', 'Gem');
        $this->page("id=$orderId");
        $this->assertSame($expected, $this->header($orderId), 'saving and opening it again keeps the whole header');
        $this->assertSame($addresses, $this->deliveryAddresses(), 'the customer\'s delivery addresses are unchanged');
    }

    public function test_an_ordinary_order_without_a_delivery_address_still_takes_the_primary_one_when_it_is_shown(): void
    {
        $orderId = $this->orderWithoutDeliveryAddress('DO');
        $this->press($orderId, 'save', 'Gem', ['vis_lev_addr' => 'on']);
        $this->page("id=$orderId");
        $this->assertSame(['lev_navn' => 'Current', 'lev_addr1' => 'Now 1', 'lev_postnr' => '1000'], $this->delivery($orderId), 'as before');
    }

    public function test_gem_on_an_ordinary_order_still_saves_its_delivery_address_for_the_customer(): void
    {
        self::rows(
            "INSERT INTO delivery_addresses (account_id, company_name, address_line1, postal_code, city, country, is_primary, sort_order)
             VALUES ($1, 'Current', 'Now 1', '7000', 'Fredericia', 'Danmark', true, 0)",
            [$this->debtor['id']]
        );
        $orderId = $this->order('DO');
        $this->press($orderId, 'save', 'Gem', ['lev_navn' => 'Nyt lager', 'lev_addr1' => 'Lagervej 1', 'lev_postnr' => '6000', 'lev_bynavn' => 'Kolding']);

        $primary = array_values(array_filter($this->deliveryAddresses(), static fn(array $a): bool => $a['is_primary'] === 'true'));
        $this->assertCount(1, $primary, 'one primary delivery address');
        $this->assertSame(['Nyt lager', 'Lagervej 1'], [$primary[0]['company_name'], $primary[0]['address_line1']], 'the order\'s delivery address became the primary one, as before');
    }

    public function test_an_ordinary_order_still_saves_the_header_as_typed(): void
    {
        $orderId = $this->order('DO');
        $this->press($orderId, 'save', 'Gem', ['kontakt' => 'Lise', 'kontakt_tlf' => '55555555', 'addr1' => 'Nyvej 9', 'firmanavn' => 'Nyt navn ApS']);

        $row = self::one('SELECT kontakt, kontakt_tlf, addr1, firmanavn FROM ordrer WHERE id = $1', [$orderId]);
        $this->assertSame(['kontakt' => 'Lise', 'kontakt_tlf' => '55555555', 'addr1' => 'Nyvej 9', 'firmanavn' => 'Nyt navn ApS'], $row);
    }

    public function test_an_ordinary_order_without_a_name_still_reads_the_customer_card(): void
    {
        $orderId = $this->order('DO');
        $this->press($orderId, 'save', 'Gem', ['firmanavn' => '']);

        $card = self::one('SELECT firmanavn, addr1, cvrnr FROM adresser WHERE id = $1', [$this->debtor['id']]);
        $row = self::one('SELECT firmanavn, addr1, cvrnr FROM ordrer WHERE id = $1', [$orderId]);
        $this->assertSame($card, $row, 'a save without a name fills the header from the card, as before');
    }

    public function test_a_new_order_from_the_customer_still_takes_the_card(): void
    {
        $this->page("konto_id={$this->debtor['id']}");
        $row = self::one('SELECT id, art, firmanavn, addr1, cvrnr FROM ordrer WHERE konto_id = $1 ORDER BY id DESC LIMIT 1', [$this->debtor['id']]);
        $this->assertNotNull($row, 'the page made an order for the customer');
        $this->orders[] = (int)$row['id'];
        $card = self::one('SELECT firmanavn, addr1, cvrnr FROM adresser WHERE id = $1', [$this->debtor['id']]);
        $this->assertSame(['art' => 'DO'] + $card, ['art' => $row['art'], 'firmanavn' => $row['firmanavn'], 'addr1' => $row['addr1'], 'cvrnr' => $row['cvrnr']]);
    }
}
