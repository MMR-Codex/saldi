<?php
// tests/characterization/debitor/OrderAccountNumberLinkTest.test.php
//
// SST-811: an order was posted to another customer than the account number it showed. The order's kontonr said one
// account, but its konto_id still pointed at the customer it was linked to before, and the posting
// (includes/ordrefunc.php) follows konto_id. debitor/ordre.php shows the Kontonr. field as an open text field when the
// order's kontonr is empty or 0, also when the order is already linked to a customer. A number typed there was saved
// on Gem without a lookup, because the lookup only ran for an order without konto_id.
// The tests open the order page, fill in its form as drawn and press Gem (support/run_debitor_order_page.php), then
// read the order and, where it matters, invoice it (support/run_order_invoice.php) and read where the receivable went.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261221 CL/MMR SST-811 Created.
// 20261221 CL/MMR SST-811 Codex round 2: a stored kontonr that is NULL, with a line quantity changed in the same Gem.
// 20261222 CL/SZ SST-811 Review of PR #1590: a moved order takes the new customer's header; a closed customer and Kopier leave it where it was.
// 20261223 CL/SZ SST-811 Review of PR #1590, round 2: another button than Gem with another number typed is refused.
//                A moved order takes the new customer's phone, invoice e-mail and PBS and keeps its order fields.
//                A number of only spaces is not looked up.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class OrderAccountNumberLinkTest extends CharacterizationTestCase
{
    private const REFERENCE = 'SST-811 ref';

    /** @var array{id:int, kontonr:string} the customer the order is linked to */
    private array $customerA;
    /** @var array{id:int, kontonr:string} another customer, the one typed in the field */
    private array $customerB;
    /** @var array{id:int, varenr:string, salgspris:float, kostpris:float, gruppe:int} */
    private array $item;
    private int $lastOrderId;

    protected function setUp(): void
    {
        $this->customerA = self::$fx->debtor();
        $this->customerB = self::$fx->debtor();
        $this->item = self::$fx->item(['salgspris' => 125]);
        $max = self::one('SELECT COALESCE(max(id), 0) AS id FROM ordrer');
        $this->lastOrderId = (int)$max['id'];
    }

    protected function tearDown(): void
    {
        $customers = '{' . $this->customerA['id'] . ',' . $this->customerB['id'] . '}';
        self::rows('DELETE FROM openpost WHERE konto_id = ANY($1::int[])', [$customers]);
        self::rows('DELETE FROM kontakt_emails WHERE konto_id = ANY($1::int[])', [$customers]);
        self::rows('DELETE FROM transaktioner WHERE ordre_id > $1', [$this->lastOrderId]);
        self::rows('DELETE FROM batch_salg WHERE vare_id = $1', [$this->item['id']]);
        self::rows('DELETE FROM ordrelinjer WHERE ordre_id > $1', [$this->lastOrderId]);
        self::rows('DELETE FROM ordrer WHERE id > $1', [$this->lastOrderId]);
        self::rows('DELETE FROM varer WHERE id = $1', [$this->item['id']]);
        self::rows('DELETE FROM adresser WHERE id = ANY($1::int[])', [$customers]);
    }

    /** An open order (status 1) with one line, linked to $konto_id, whose own kontonr is $kontonr. */
    private function order(int $kontoId, string $kontonr): int
    {
        $id = self::$fx->order($this->customerA, [['item' => $this->item, 'antal' => 2]], ['status' => 1])['id'];
        self::rows('UPDATE ordrer SET konto_id = $1, kontonr = $2 WHERE id = $3', [$kontoId, $kontonr, $id]);
        return $id;
    }

    /**
     * Opens debitor/ordre.php?id= (a GET), or saves its form (a POST).
     *
     * @param array<string, string> $post the form's fields, or [] for a GET
     * @return array{html:string, stderr:string}
     */
    private function page(int $orderId, array $post = []): array
    {
        $res = CharacterizationEnv::runChild(__DIR__ . '/../support/run_debitor_order_page.php',
            ["id=$orderId", CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post)]);
        $lines = array_values(array_filter(explode("\n", trim($res['stdout']))));
        $json = $lines !== [] ? json_decode(end($lines), true) : null;
        $this->assertIsArray($json, "the order page answered no JSON line.\nstdout: {$res['stdout']}\nstderr: {$res['stderr']}");
        return ['html' => (string)$json['html'], 'stderr' => $res['stderr']];
    }

    /** The order form as drawn, with this number typed in Kontonr., a reference typed in Kundeordre and Gem pressed. */
    private function typedForm(array $form, string $kontonr): array
    {
        $this->assertArrayHasKey('kontonr', $form, 'the form has the Kontonr. field');
        $form['kontonr'] = $kontonr;
        $form['kundeordnr'] = self::REFERENCE;
        $form['save'] = 'Gem';
        return $form;
    }

    /** The order form drawn now, and a check that its Kontonr. field is the open one. */
    private function openForm(int $orderId): array
    {
        $html = $this->page($orderId)['html'];
        $this->assertMatchesRegularExpression("/<input class='inputbox' type='text' style='width:200px' name='kontonr'/", $html,
            'the order shows Kontonr. as an open field');
        return PageForm::fields($html, 'ordre');
    }

    /** The form's line number x of the line with this id: the form posts it as linje_id[x]. */
    private static function formLine(array $form, int $lineId): string
    {
        foreach ($form as $name => $value) {
            if (preg_match('/^linje_id\[(\d+)\]$/', $name, $m) && (int)$value === $lineId) {
                return $m[1];
            }
        }
        self::fail("the form shows line $lineId");
    }

    /** @return array{konto_id:string, kontonr:string, kundeordnr:string, status:string} */
    private static function stored(int $orderId): array
    {
        return self::one('SELECT konto_id, kontonr, kundeordnr, status FROM ordrer WHERE id = $1', [$orderId]);
    }

    private function invoice(int $orderId): void
    {
        $this->runChildJson('run_order_invoice.php', ['invoice', $orderId, CharacterizationEnv::testDb()]);
        $this->assertGreaterThanOrEqual(3, (int)self::stored($orderId)['status'], 'the order is invoiced');
    }

    /** @return list<int> openpost.konto_id of the order's invoice */
    private static function receivableOwners(int $orderId): array
    {
        return array_map('intval', array_column(self::rows('SELECT konto_id FROM openpost WHERE refnr = $1 ORDER BY id', [$orderId]), 'konto_id'));
    }

    public function test_the_customers_case_another_customers_number_typed_moves_the_order_and_its_invoice(): void
    {
        $orderId = $this->order($this->customerA['id'], '0');
        self::rows("UPDATE adresser SET lev_firmanavn = 'B lager', lev_addr1 = 'Lagervej 1' WHERE id = $1", [$this->customerB['id']]);

        $this->page($orderId, $this->typedForm($this->openForm($orderId), $this->customerB['kontonr']));

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerB['id'], $stored['konto_id'], 'the order is linked to the customer whose number was typed');
        $this->assertSame($this->customerB['kontonr'], $stored['kontonr']);
        $this->assertSame(self::REFERENCE, $stored['kundeordnr'], 'the rest of the form is saved');
        $this->assertSame(self::header($this->customerB['id']), self::orderHeader($orderId), 'and the order has that customer\'s name, address and e-mail');
        $this->assertSame(['lev_navn' => 'B lager', 'lev_addr1' => 'Lagervej 1'],
            self::one('SELECT lev_navn, lev_addr1 FROM ordrer WHERE id = $1', [$orderId]), 'and its delivery name and address');
        $this->invoice($orderId);
        $this->assertSame([$this->customerB['id']], self::receivableOwners($orderId), 'the invoice is posted to the customer the order shows');
    }

    /** Review of PR #1590: a closed customer is refused before anything is written, so the order stays where it was. */
    public function test_a_closed_customers_number_leaves_the_order_where_it_was(): void
    {
        $orderId = $this->order($this->customerA['id'], '0');
        self::rows("UPDATE adresser SET lukket = 'on' WHERE id = $1", [$this->customerB['id']]);

        $this->page($orderId, $this->typedForm($this->openForm($orderId), $this->customerB['kontonr']));

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerA['id'], $stored['konto_id'], 'the order stays with its customer');
        $this->assertSame('0', $stored['kontonr']);
        $this->assertNotSame(self::REFERENCE, $stored['kundeordnr'], 'nothing of the refused Gem is saved');
    }

    /** Review of PR #1590: only Gem moves the order; Kopier with another number typed leaves the order it copies alone. */
    public function test_kopier_with_another_number_typed_leaves_the_order_where_it_was(): void
    {
        $orderId = $this->order($this->customerA['id'], '0');
        $form = $this->typedForm($this->openForm($orderId), $this->customerB['kontonr']);
        unset($form['save']);
        $form['copy'] = 'Kopier';

        $this->page($orderId, $form);

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerA['id'], $stored['konto_id'], 'the copied order stays with its customer');
        $this->assertSame('0', $stored['kontonr']);
    }

    /** @return array<string, array{0:string, 1:string}> buttons other than Gem that act on the order: the form field and its value */
    public static function otherButtons(): array
    {
        return [
            'Fakturér' => ['doInvoice', 'Fakturér'],
            'Lever' => ['deliver', 'Lever'],
            'Udskriv' => ['print', 'Udskriv'],
            'Send' => ['send', 'Send'],
            'Krediter' => ['credit', 'Krediter'],
        ];
    }

    /**
     * Review of PR #1590, round 2: only Gem moves the order. Another button with another customer's number typed carried on
     * with the old customer, so Fakturér posted the invoice to it. It is refused before anything is saved.
     */
    #[DataProvider('otherButtons')]
    public function test_another_button_than_gem_with_another_number_typed_is_refused(string $field, string $label): void
    {
        $orderId = $this->order($this->customerA['id'], '0');
        $form = $this->typedForm($this->openForm($orderId), $this->customerB['kontonr']);
        unset($form['save']);
        $form[$field] = $label;

        $html = $this->page($orderId, $form)['html'];

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerA['id'], $stored['konto_id'], 'the order stays with its customer');
        $this->assertSame('0', $stored['kontonr']);
        $this->assertNotSame(self::REFERENCE, $stored['kundeordnr'], 'nothing of the refused request is saved');
        $this->assertSame('1', $stored['status'], 'the order is not delivered or invoiced');
        $this->assertStringContainsString('Tryk Gem', $html, 'the user is told to press Gem first');
        $this->assertDoesNotMatchRegularExpression('/URL=(levering|bogfor)\.php/', $html, 'no delivery or invoice run follows');
        $this->assertSame([], self::receivableOwners($orderId), 'nothing is posted');
    }

    /**
     * Review of PR #1590, round 2: a moved order takes what Skift (orderMoveToCustomer()) takes from the new customer: the
     * phone, the invoice e-mail and the PBS choice. An order field keeps its value when the new customer's card has none.
     */
    public function test_a_moved_order_takes_the_new_customers_phone_invoice_email_and_pbs_and_keeps_its_order_fields(): void
    {
        $orderId = $this->order($this->customerA['id'], '0');
        self::rows("UPDATE ordrer SET phone = '11111111', pbs = 'BS', udskriv_til = 'PBS', felt_1 = 'Kontant', felt_2 = '500' WHERE id = $1", [$orderId]);
        self::rows("UPDATE adresser SET tlf = '22222222', pbs = '', pbs_nr = '' WHERE id = $1", [$this->customerB['id']]);
        self::rows("INSERT INTO kontakt_emails (konto_id, email, email_type) VALUES ($1, 'b-hoved@example.invalid', 'hoved'), ($1, 'b-faktura@example.invalid', 'faktura')",
            [$this->customerB['id']]);

        $this->page($orderId, $this->typedForm($this->openForm($orderId), $this->customerB['kontonr']));

        $this->assertSame((string)$this->customerB['id'], self::stored($orderId)['konto_id'], 'the order moved');
        $this->assertSame(
            ['phone' => '22222222', 'email' => 'b-faktura@example.invalid', 'pbs' => '', 'felt_1' => 'Kontant', 'felt_2' => '500'],
            self::one('SELECT phone, email, pbs, felt_1, felt_2 FROM ordrer WHERE id = $1', [$orderId]));
        $this->assertNotSame('PBS', self::one('SELECT udskriv_til FROM ordrer WHERE id = $1', [$orderId])['udskriv_til'],
            'a customer without PBS is not sent a PBS invoice');
    }

    /** Review of PR #1590, round 2: a number of only spaces is no number, so it is not looked up (a card may have a blank one). */
    public function test_a_number_of_only_spaces_is_not_looked_up(): void
    {
        $orderId = $this->order($this->customerA['id'], '0');
        self::rows("UPDATE adresser SET kontonr = '' WHERE id = $1", [$this->customerB['id']]);

        $this->page($orderId, $this->typedForm($this->openForm($orderId), '   '));

        $this->assertSame((string)$this->customerA['id'], self::stored($orderId)['konto_id'], 'the order stays with its customer');
    }

    /** @return array{firmanavn:string, addr1:string, email:string} */
    private static function header(int $customerId): array
    {
        return self::one('SELECT firmanavn, addr1, email FROM adresser WHERE id = $1', [$customerId]);
    }

    /** @return array{firmanavn:string, addr1:string, email:string} */
    private static function orderHeader(int $orderId): array
    {
        return self::one('SELECT firmanavn, addr1, email FROM ordrer WHERE id = $1', [$orderId]);
    }

    public function test_an_empty_stored_number_works_the_same(): void
    {
        $orderId = $this->order($this->customerA['id'], '');

        $this->page($orderId, $this->typedForm($this->openForm($orderId), $this->customerB['kontonr']));

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerB['id'], $stored['konto_id']);
        $this->assertSame($this->customerB['kontonr'], $stored['kontonr']);
    }

    public function test_a_stored_number_that_is_null_works_the_same_and_saves_the_rest_of_the_form(): void
    {
        $orderId = $this->order($this->customerA['id'], '0');
        self::rows('UPDATE ordrer SET kontonr = NULL WHERE id = $1', [$orderId]);
        $lineId = (int)self::one('SELECT id FROM ordrelinjer WHERE ordre_id = $1', [$orderId])['id'];
        $form = $this->typedForm($this->openForm($orderId), $this->customerB['kontonr']);
        $line = self::formLine($form, $lineId);
        $form["dkan$line"] = '3';

        $this->page($orderId, $form);

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerB['id'], $stored['konto_id'], 'the order is linked to the customer whose number was typed');
        $this->assertSame($this->customerB['kontonr'], $stored['kontonr']);
        $this->assertSame(self::REFERENCE, $stored['kundeordnr'], 'the rest of the form is saved');
        $this->assertSame('3', rtrim(rtrim(self::one('SELECT antal FROM ordrelinjer WHERE id = $1', [$lineId])['antal'], '0'), '.'), 'and the line');
        $this->invoice($orderId);
        $this->assertSame([$this->customerB['id']], self::receivableOwners($orderId), 'the invoice is posted to the customer the order shows');
    }

    public function test_a_number_typed_with_spaces_is_read_without_them(): void
    {
        $orderId = $this->order($this->customerA['id'], '0');

        $this->page($orderId, $this->typedForm($this->openForm($orderId), ' ' . $this->customerB['kontonr'] . ' '));

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerB['id'], $stored['konto_id']);
        $this->assertSame($this->customerB['kontonr'], $stored['kontonr']);
        $this->assertSame(self::REFERENCE, $stored['kundeordnr']);
    }

    public function test_an_unknown_number_keeps_the_customer_gives_its_number_and_saves_the_rest_of_the_form(): void
    {
        $orderId = $this->order($this->customerA['id'], '0');
        $linesBefore = self::rows('SELECT id, antal, pris FROM ordrelinjer WHERE ordre_id = $1 ORDER BY id', [$orderId]);

        $this->page($orderId, $this->typedForm($this->openForm($orderId), '99999999'));

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerA['id'], $stored['konto_id'], 'the order stays with its customer');
        $this->assertSame($this->customerA['kontonr'], $stored['kontonr'], 'and shows that customer\'s number');
        $this->assertSame(self::REFERENCE, $stored['kundeordnr'], 'the rest of the form is saved');
        $this->assertSame($linesBefore, self::rows('SELECT id, antal, pris FROM ordrelinjer WHERE ordre_id = $1 ORDER BY id', [$orderId]));
    }

    public function test_a_form_drawn_before_the_order_was_invoiced_changes_nothing(): void
    {
        $orderId = $this->order($this->customerA['id'], '0');
        $staleForm = $this->openForm($orderId);
        // Meanwhile a colleague gives the order its customer's number and invoices it.
        self::rows('UPDATE ordrer SET kontonr = $1 WHERE id = $2', [$this->customerA['kontonr'], $orderId]);
        $this->invoice($orderId);
        $this->assertSame([$this->customerA['id']], self::receivableOwners($orderId));

        $this->page($orderId, $this->typedForm($staleForm, $this->customerB['kontonr']));

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerA['id'], $stored['konto_id'], 'the invoiced order keeps its customer');
        $this->assertSame($this->customerA['kontonr'], $stored['kontonr']);
        $this->assertSame([$this->customerA['id']], self::receivableOwners($orderId), 'the receivable stays where it was posted');
    }

    public function test_a_form_drawn_before_a_colleague_gave_the_order_its_number_keeps_that_number(): void
    {
        $orderId = $this->order($this->customerA['id'], '0');
        $staleForm = $this->openForm($orderId);
        self::rows('UPDATE ordrer SET kontonr = $1 WHERE id = $2', [$this->customerA['kontonr'], $orderId]);

        $this->page($orderId, $this->typedForm($staleForm, $this->customerB['kontonr']));

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerA['id'], $stored['konto_id']);
        $this->assertSame($this->customerA['kontonr'], $stored['kontonr'], 'the number and the customer still agree');
    }

    public function test_an_order_without_a_customer_is_linked_to_the_typed_number_as_before(): void
    {
        $orderId = $this->order(0, '');

        $this->page($orderId, $this->typedForm($this->openForm($orderId), $this->customerB['kontonr']));

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerB['id'], $stored['konto_id']);
        $this->assertSame($this->customerB['kontonr'], $stored['kontonr']);
    }

    public function test_an_order_without_a_customer_and_an_unknown_number_is_saved_as_before(): void
    {
        $orderId = $this->order(0, '');

        $res = $this->page($orderId, $this->typedForm($this->openForm($orderId), '99999999'));

        $this->assertStringNotContainsString('Undefined array key', $res['stderr'], 'no warning');
        $stored = self::stored($orderId);
        $this->assertSame('0', $stored['konto_id']);
        $this->assertSame('', $stored['kontonr'], 'as on master: the number becomes 0 and the save skips the order (ordre.php: $kontonr is falsy)');
    }

    public function test_a_gem_of_a_linked_order_with_its_own_number_changes_nothing_of_the_link(): void
    {
        $orderId = $this->order($this->customerA['id'], $this->customerA['kontonr']);
        $form = PageForm::fields($this->page($orderId)['html'], 'ordre');
        $form['kundeordnr'] = self::REFERENCE;
        $form['save'] = 'Gem';

        $this->page($orderId, $form);

        $stored = self::stored($orderId);
        $this->assertSame((string)$this->customerA['id'], $stored['konto_id']);
        $this->assertSame($this->customerA['kontonr'], $stored['kontonr']);
        $this->assertSame(self::REFERENCE, $stored['kundeordnr']);
    }
}
