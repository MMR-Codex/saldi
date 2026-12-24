<?php
// tests/characterization/debitor/OrderLinePreviewVatRateTest.test.php
//
// SST-1245: on a customer order with prices incl. VAT, the new line previews the picked item's price
// (the grey placeholder in Pris). ordreside() added the order's VAT rate, but Gem (opret_ordrelinje())
// saves the line with the rate of the VAT code on the item group's sales account, and ordre.php shows
// the line at that rate, capped at the order's. With a 12 % account on a 25 % order the preview said
// 125,00 and the saved line showed 112,00. The preview now uses order_line_vat_rate()
// (includes/stdFunc/orderLineVatRate.php), which follows opret_ordrelinje() and the cap.
//
// Each case is driven as a user drives it, through support/run_debitor_order_page.php: pick the item
// (?vare_id=), read the preview, press Gem with the price left empty, open the order again and read the
// saved line's price. Made-up data only; the VAT codes, account and item group are the test's own.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1245 Created.
// 20261224 CL/MMR SST-1245 Codex r1: the department the form sends with Gem (one department, two departments with the first selected, a stored department that is not listed) and a reverse-charge line.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';
require_once __DIR__ . '/../../../includes/stdFunc/orderLineVatRate.php';

final class OrderLinePreviewVatRateTest extends CharacterizationTestCase
{
    /** The test's own sales VAT code, sales account, item group and department. */
    private const VAT_CODE = '61';
    private const ACCOUNT = '61450';
    private const ITEM_GROUP = '61';
    private const DEPARTMENT = '7';
    private const OTHER_DEPARTMENT = '8';
    private const UNLISTED_DEPARTMENT = '9';

    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** @var list<int> adresser.id of the customers a test made */
    private array $debtors = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;
    /** @var array<string, string> DG kodenr => its box9 (reverse charge) before a test changed it */
    private array $debtorGroupBox9 = [];

    protected function setUp(): void
    {
        $max = self::one('SELECT COALESCE(max(id), 0) AS id FROM ordrer');
        $this->lastOrderId = (int)$max['id'];
        $this->removeSetup();
        // Prices on the order page incl. VAT for private customers (the test's customers are private).
        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('vatPrivateCustomers', 'ordre', 'on')");
    }

    protected function tearDown(): void
    {
        self::rows('DELETE FROM ordrelinjer WHERE ordre_id > $1', [$this->lastOrderId]);
        self::rows('DELETE FROM ordrer WHERE id > $1', [$this->lastOrderId]);
        if ($this->items) {
            $ids = '{' . implode(',', $this->items) . '}';
            self::rows('DELETE FROM batch_salg WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM reservation WHERE vare_id = ANY($1::int[])', [$ids]);
            self::rows('DELETE FROM varer WHERE id = ANY($1::int[])', [$ids]);
        }
        if ($this->debtors) {
            self::rows('DELETE FROM adresser WHERE id = ANY($1::int[])', ['{' . implode(',', $this->debtors) . '}']);
        }
        foreach ($this->debtorGroupBox9 as $kodenr => $box9) {
            self::rows("UPDATE grupper SET box9 = $1 WHERE art = 'DG' AND kodenr = $2 AND fiscal_year = $3", [$box9, (string)$kodenr, self::$fx->regnaar()]);
        }
        $this->items = $this->debtors = $this->debtorGroupBox9 = [];
        $this->removeSetup();
    }

    private function removeSetup(): void
    {
        $year = self::$fx->regnaar();
        self::rows("DELETE FROM settings WHERE var_name = 'vatPrivateCustomers' AND var_grp = 'ordre'");
        self::rows("DELETE FROM settings WHERE var_name = 'maxDepVatRate_" . self::DEPARTMENT . "'");
        self::rows("DELETE FROM grupper WHERE art = 'SM' AND kodenr IN ($1, $2) AND fiscal_year = $3", [self::VAT_CODE, self::DEPARTMENT, $year]);
        self::rows("DELETE FROM grupper WHERE art = 'AFD' AND kodenr IN ($1, $2, $3)", [self::DEPARTMENT, self::OTHER_DEPARTMENT, self::UNLISTED_DEPARTMENT]);
        self::rows("DELETE FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [self::ITEM_GROUP, $year]);
        self::rows('DELETE FROM kontoplan WHERE kontonr = $1 AND regnskabsaar = $2', [self::ACCOUNT, $year]);
    }

    /** A copy of a row of $table without its id, with these columns changed. */
    private static function copyRow(string $table, string $where, array $whereParams, array $changes): void
    {
        $info = self::rows(
            "SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = $1 AND column_name <> 'id' ORDER BY ordinal_position",
            [$table]
        );
        $columns = array_column($info, 'column_name');
        $select = [];
        $params = $whereParams;
        foreach ($info as $column) {
            if (array_key_exists($column['column_name'], $changes)) {
                $params[] = $changes[$column['column_name']];
                $select[] = '$' . count($params) . '::' . $column['data_type'];
            } else {
                $select[] = '"' . $column['column_name'] . '"';
            }
        }
        $quoted = implode(',', array_map(static fn(string $c): string => '"' . $c . '"', $columns));
        self::rows("INSERT INTO $table ($quoted) SELECT " . implode(',', $select) . " FROM $table WHERE $where LIMIT 1", $params);
    }

    /**
     * The test's item: 100,00 excl. VAT in its own item group, whose sales account has the VAT code $accountVat
     * ('S61' or ''). VAT code 61 has the rate $rate and a VAT account.
     *
     * @return array{id:int, varenr:string}
     */
    private function item(string $rate, string $accountVat = 'S' . self::VAT_CODE): array
    {
        $year = self::$fx->regnaar();
        $item = self::$fx->item(['beskrivelse' => 'SST1245 vare', 'salgspris' => 100.00]);
        $this->items[] = (int)$item['id'];
        $source = self::one("SELECT box4 FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], $year]);
        $sm = self::one("SELECT kodenr, box1 FROM grupper WHERE art = 'SM' AND fiscal_year = $1 AND COALESCE(trim(box1), '') <> '' ORDER BY kodenr LIMIT 1", [$year]);
        $this->assertNotNull($sm, 'the tenant has a sales VAT code with a VAT account');

        self::copyRow('grupper', "art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [(string)$sm['kodenr'], $year],
            ['kodenr' => self::VAT_CODE, 'box1' => (string)$sm['box1'], 'box2' => $rate]);
        self::copyRow('kontoplan', 'kontonr = $1 AND regnskabsaar = $2', [(string)$source['box4'], $year],
            ['kontonr' => self::ACCOUNT, 'moms' => $accountVat, 'beskrivelse' => 'SST1245 salg']);
        self::copyRow('grupper', "art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], $year],
            ['kodenr' => self::ITEM_GROUP, 'box4' => self::ACCOUNT, 'box7' => '', 'beskrivelse' => 'SST1245 varegruppe']);
        self::rows('UPDATE varer SET gruppe = $1 WHERE id = $2', [(int)self::ITEM_GROUP, (int)$item['id']]);
        return ['id' => (int)$item['id'], 'varenr' => $item['varenr']];
    }

    /** @return int ordrer.id of a new open order without lines, at the order VAT rate 25 */
    private function emptyOrder(): int
    {
        $debtor = self::$fx->debtor();
        $this->debtors[] = (int)$debtor['id'];
        $id = (int)self::$fx->order($debtor, [], ['status' => 0])['id'];
        self::rows("UPDATE ordrer SET momssats = 25 WHERE id = $1", [$id]);
        return $id;
    }

    /**
     * debitor/ordre.php: a GET of this query, or a POST of the order form to ordre.php?id=.
     *
     * @param array<string, string> $post
     * @return array{html:string, warnings:list<string>}
     */
    private function page(string $query, array $post = []): array
    {
        $res = $this->runChildJson(
            'run_debitor_order_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post)]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "ordre.php?$query crashed");
        return ['html' => (string)$res['html'], 'warnings' => $res['warnings'] ?? []];
    }

    /** The SQL errors the request ran into. */
    private static function sqlErrors(array $page): array
    {
        $errors = array_values(array_filter($page['warnings'], static fn(string $w): bool => stripos($w, 'pg_query') !== false));
        if (preg_match_all('/(Uforudset hændelse[^<"\n]*|invalid input syntax[^<"\n]*|syntax error[^<"\n]*)/i', $page['html'], $m)) {
            $errors = array_merge($errors, $m[1]);
        }
        return $errors;
    }

    /** The new line's Pris placeholder after picking the item, the saved line's Pris after Gem, and the stored line. */
    private function pickSaveAndShow(int $orderId, int $itemId): array
    {
        $picked = $this->page("id=$orderId&vare_id=$itemId");
        $this->assertSame([], self::sqlErrors($picked), 'picking the item runs no broken SQL');
        preg_match('/name="pris0" placeholder="([^"]*)"/', $picked['html'], $p);

        $form = PageForm::fields($picked['html'], 'ordre');
        $form['save'] = 'Gem';
        $this->assertSame('', $form['pris0'] ?? '', 'the price is left empty, so Gem takes the item\'s price');
        $saved = $this->page("id=$orderId", $form);
        $this->assertSame([], self::sqlErrors($saved), 'Gem runs no broken SQL');

        $lines = self::rows('SELECT pris::float8 AS pris, momssats::float8 AS momssats FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0', [$orderId]);
        $this->assertCount(1, $lines, 'Gem adds one line');
        $shown = PageForm::fields($this->page("id=$orderId")['html'], 'ordre');
        return ['preview' => $p[1] ?? '', 'shown' => $shown['pris1'] ?? '', 'net' => (float)$lines[0]['pris'], 'rate' => (float)$lines[0]['momssats']];
    }

    /** @return array<string, array{string, string, string, float}> VAT code rate, account VAT code, shown price, stored rate */
    public static function accounts(): array
    {
        return [
            'a lower rate on the sales account' => ['12', 'S' . self::VAT_CODE, '112,00', 12.0],
            'a higher rate on the sales account, capped at the order\'s' => ['30', 'S' . self::VAT_CODE, '125,00', 30.0],
            'no VAT code on the sales account' => ['12', '', '125,00', 0.0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('accounts')]
    public function test_the_preview_shows_the_price_the_saved_line_gets(string $rate, string $accountVat, string $shownPrice, float $storedRate): void
    {
        $item = $this->item($rate, $accountVat);
        $orderId = $this->emptyOrder();

        $result = $this->pickSaveAndShow($orderId, $item['id']);

        $this->assertEqualsWithDelta(100.0, $result['net'], 0.001, 'Gem saves the item\'s net price');
        $this->assertEqualsWithDelta($storedRate, $result['rate'], 0.001, 'the rate opret_ordrelinje() stores');
        $this->assertSame($shownPrice, $result['shown'], 'the saved line is shown at its rate, capped at the order\'s');
        $this->assertSame($result['shown'], $result['preview'], 'the preview shows the price the saved line gets');
    }

    /** With the setting maxDepVatRate_<department>, the line gets the department's VAT code (kodenr = department). */
    public function test_a_department_rate_is_previewed_as_saved(): void
    {
        $year = self::$fx->regnaar();
        $item = $this->item('30');
        $sm = self::one("SELECT box1 FROM grupper WHERE art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [self::VAT_CODE, $year]);
        self::copyRow('grupper', "art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [self::VAT_CODE, $year],
            ['kodenr' => self::DEPARTMENT, 'box1' => (string)$sm['box1'], 'box2' => '12']);
        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('maxDepVatRate_" . self::DEPARTMENT . "', 'ordre', '12')");
        $orderId = $this->emptyOrder();
        self::rows('UPDATE ordrer SET afd = $1 WHERE id = $2', [(int)self::DEPARTMENT, $orderId]);

        $result = $this->pickSaveAndShow($orderId, $item['id']);

        $this->assertEqualsWithDelta(12.0, $result['rate'], 0.001, 'the department\'s rate, not the account\'s 30');
        $this->assertSame('112,00', $result['shown']);
        $this->assertSame('112,00', $result['preview'], 'the preview uses the department\'s rate too');
    }

    /** An ordinary item (the tenant's own group and account, at the order's rate) previews as before. */
    public function test_an_item_at_the_orders_rate_previews_as_before(): void
    {
        $item = self::$fx->item(['beskrivelse' => 'SST1245 almindelig', 'salgspris' => 100.00]);
        $this->items[] = (int)$item['id'];
        $orderId = $this->emptyOrder();

        $result = $this->pickSaveAndShow($orderId, $item['id']);

        $this->assertSame('125,00', $result['preview']);
        $this->assertSame('125,00', $result['shown']);
    }

    /**
     * Department 7 with the setting maxDepVatRate_7 and its own sales VAT code 7 at $rate (with code 61's VAT account),
     * and the departments $listed (grupper art 'AFD', in this order) that the order form lists.
     *
     * @param list<string> $listed
     */
    private function departments(string $rate, array $listed): void
    {
        $year = self::$fx->regnaar();
        $this->assertSame([], self::rows("SELECT kodenr FROM grupper WHERE art = 'AFD'"), 'the tenant has no departments of its own');
        $sm = self::one("SELECT box1 FROM grupper WHERE art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [self::VAT_CODE, $year]);
        self::copyRow('grupper', "art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [self::VAT_CODE, $year],
            ['kodenr' => self::DEPARTMENT, 'box1' => (string)$sm['box1'], 'box2' => $rate]);
        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('maxDepVatRate_" . self::DEPARTMENT . "', 'ordre', $1)", [$rate]);
        foreach ($listed as $department) {
            self::rows("INSERT INTO grupper (beskrivelse, kodenr, kode, art, box1, fiscal_year) VALUES ($1, $2, '', 'AFD', '', $3)", ['SST1245 afd ' . $department, $department, $year]);
        }
    }

    /** @return array<string, array{string, string, list<string>, int, string, float, float}> department rate, stored department, listed departments, department Gem sends, shown price, stored rate, order rate after Gem */
    public static function formDepartments(): array
    {
        return [
            'one department: its hidden field sends it' => ['5', '0', [self::DEPARTMENT], 7, '105,00', 5.0, 25.0],
            'two departments, none stored: the first is selected' => ['25', '0', [self::DEPARTMENT, self::OTHER_DEPARTMENT], 7, '125,00', 25.0, 25.0],
            'a stored department that is not listed: the first is selected and the order takes its rate' => ['30', self::UNLISTED_DEPARTMENT, [self::DEPARTMENT, self::OTHER_DEPARTMENT], 7, '130,00', 30.0, 30.0],
        ];
    }

    /**
     * The order's own department is 0 or not among the listed ones, so the form sends another department with Gem
     * than the stored one. Gem gives the line that department's rate (12 % sales account), as the preview must.
     *
     * @param list<string> $listed
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('formDepartments')]
    public function test_the_preview_uses_the_department_the_form_sends(string $rate, string $stored, array $listed, int $sent, string $shownPrice, float $storedRate, float $orderRate): void
    {
        $item = $this->item('12');
        $this->departments($rate, $listed);
        $orderId = $this->emptyOrder();
        self::rows('UPDATE ordrer SET afd = $1 WHERE id = $2', [(int)$stored, $orderId]);

        $picked = $this->page("id=$orderId&vare_id={$item['id']}");
        $this->assertSame((string)$sent, PageForm::fields($picked['html'], 'ordre')['afd'] ?? '', 'the department the form sends with Gem');
        $result = $this->pickSaveAndShow($orderId, $item['id']);

        $order = self::one('SELECT afd, momssats::float8 AS momssats FROM ordrer WHERE id = $1', [$orderId]);
        $this->assertSame($sent, (int)$order['afd'], 'Gem stores that department');
        $this->assertEqualsWithDelta($orderRate, (float)$order['momssats'], 0.001, 'the order\'s rate after Gem');
        $this->assertEqualsWithDelta(100.0, $result['net'], 0.001);
        $this->assertEqualsWithDelta($storedRate, $result['rate'], 0.001, 'the department\'s rate, not the account\'s 12');
        $this->assertSame($shownPrice, $result['shown']);
        $this->assertSame($shownPrice, $result['preview'], 'the preview uses the department Gem uses');
    }

    /** A debtor group with reverse charge and an item group with reverse charge: the line is shown without VAT. */
    public function test_a_reverse_charge_line_is_previewed_without_vat(): void
    {
        $year = self::$fx->regnaar();
        $item = $this->item('12');
        self::rows("UPDATE grupper SET box6 = 'on' WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [self::ITEM_GROUP, $year]);
        $orderId = $this->emptyOrder();
        $group = self::one('SELECT g.kodenr, g.box9 FROM grupper g JOIN adresser a ON a.gruppe::text = g.kodenr::text JOIN ordrer o ON o.konto_id = a.id WHERE o.id = $1 AND g.art = \'DG\' AND g.fiscal_year = $2', [$orderId, $year]);
        $this->assertNotNull($group, 'the test customer has a debtor group');
        $this->debtorGroupBox9[(string)$group['kodenr']] ??= (string)($group['box9'] ?? '');
        self::rows("UPDATE grupper SET box9 = 'on' WHERE art = 'DG' AND kodenr = $1 AND fiscal_year = $2", [(string)$group['kodenr'], $year]);

        $result = $this->pickSaveAndShow($orderId, $item['id']);

        $this->assertEqualsWithDelta(100.0, $result['net'], 0.001);
        $this->assertSame('100,00', $result['shown'], 'a reverse-charge line is shown without VAT');
        $this->assertSame('100,00', $result['preview'], 'and previewed without VAT');
    }

    public function test_the_department_the_form_sends(): void
    {
        $this->assertSame(0, order_form_department(5, [array()]), 'no departments: no field, Gem uses the stored one');
        $this->assertSame(7, order_form_department(0, ['7']), 'one department: its hidden field');
        $this->assertSame(8, order_form_department(8, ['7', '8']), 'the order\'s own department is selected');
        $this->assertSame(7, order_form_department(9, ['7', '8']), 'else the first one');
        $this->assertSame(7, order_form_department(0, ['7', '8']));
    }
}
