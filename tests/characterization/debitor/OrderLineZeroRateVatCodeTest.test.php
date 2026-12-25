<?php
// tests/characterization/debitor/OrderLineZeroRateVatCodeTest.test.php
//
// SST-1255: opret_ordrelinje() (includes/ordrefunc.php) takes an order line's VAT rate from the sales VAT code that
// applies (grupper art 'SM', box2): the code on the item group's sales account, or with the setting
// maxDepVatRate_<department> the code numbered as the department. A rate of 0 counted as no rate when it was stored
// as '0', which is how Indstillinger > Moms saves 0 (includes/settings/rows.php, a decimal column is saved as
// (string)(float)): the line then got the order's rate (25 %) with the 0 % code's VAT account, and PHP warned about the
// undefined $varemomssats. Now a rate of 0 gives the line 0 %. A VAT code without any rate ('') still gives the order's
// rate, as before, without the warning.
//
// Driven as a user drives it, through support/run_debitor_order_page.php (pick the item, press Gem), and as the till
// adds a scanned item with a price incl. VAT, through support/run_pos_ordre_page.php.
// Made-up data only; the VAT codes, account, item group and department are the test's own.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1255 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class OrderLineZeroRateVatCodeTest extends CharacterizationTestCase
{
    /** The test's own sales VAT code, sales account, item group and department. */
    private const VAT_CODE = '63';
    private const ACCOUNT = '63450';
    private const ITEM_GROUP = '63';
    private const DEPARTMENT = '18';

    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** @var list<int> adresser.id of the customers a test made */
    private array $debtors = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Till register 1 with a cash and a card payment, as OrderLineVatCodeWithoutAccountTest sets it up.
        self::rows("DELETE FROM grupper WHERE art='POS'");
        self::rows("INSERT INTO grupper (art,kodenr,fiscal_year,box1,box2,box3,box4,box5,box6,box7,box9)
            VALUES ('POS','1',$1,'1','58200','1','1','Dankort','58050','1','')", [self::$regnaar]);
        self::rows("INSERT INTO grupper (art,kodenr,fiscal_year,box3,box4,box5,box6,box7,box10,box12)
            VALUES ('POS','2',$1,'localhost','','','','','','on')", [self::$regnaar]);
        self::rows("INSERT INTO grupper (art,kodenr,fiscal_year,box2,box3)
            VALUES ('POS','3',$1,'10','')", [self::$regnaar]);
    }

    protected function setUp(): void
    {
        $max = self::one('SELECT COALESCE(max(id), 0) AS id FROM ordrer');
        $this->lastOrderId = (int)$max['id'];
        $this->removeSetup();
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
        $this->items = $this->debtors = [];
        $this->removeSetup();
    }

    private function removeSetup(): void
    {
        $year = self::$fx->regnaar();
        self::rows("DELETE FROM settings WHERE var_name = 'maxDepVatRate_" . self::DEPARTMENT . "'");
        self::rows("DELETE FROM grupper WHERE art = 'SM' AND kodenr IN ($1, $2) AND fiscal_year = $3", [self::VAT_CODE, self::DEPARTMENT, $year]);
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

    /** A VAT account of one of the tenant's own sales VAT codes. */
    private function tenantVatAccount(): string
    {
        $sm = self::one("SELECT box1 FROM grupper WHERE art = 'SM' AND fiscal_year = $1 AND COALESCE(trim(box1), '') <> '' ORDER BY kodenr LIMIT 1", [self::$fx->regnaar()]);
        $this->assertNotNull($sm, 'the tenant has a sales VAT code with a VAT account');
        return (string)$sm['box1'];
    }

    /**
     * The test's item: 100,00 excl. VAT in its own item group, whose sales account has the test's VAT code SM 63, with
     * the tenant's VAT account and the rate $rate as Indstillinger stores it.
     *
     * @return array{id:int, varenr:string}
     */
    private function item(string $rate): array
    {
        $year = self::$fx->regnaar();
        $item = self::$fx->item(['beskrivelse' => 'SST-1255 vare', 'salgspris' => 100.00]);
        $this->items[] = (int)$item['id'];
        $source = self::one("SELECT box4 FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], $year]);
        $sm = self::one("SELECT kodenr FROM grupper WHERE art = 'SM' AND fiscal_year = $1 ORDER BY kodenr LIMIT 1", [$year]);
        $this->assertNotNull($sm, 'the tenant has a sales VAT code');

        self::copyRow('grupper', "art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [(string)$sm['kodenr'], $year],
            ['kodenr' => self::VAT_CODE, 'box1' => $this->tenantVatAccount(), 'box2' => $rate]);
        self::copyRow('kontoplan', 'kontonr = $1 AND regnskabsaar = $2', [(string)$source['box4'], $year],
            ['kontonr' => self::ACCOUNT, 'moms' => 'S' . self::VAT_CODE, 'beskrivelse' => 'SST-1255 salg']);
        self::copyRow('grupper', "art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], $year],
            ['kodenr' => self::ITEM_GROUP, 'box4' => self::ACCOUNT, 'box7' => '', 'beskrivelse' => 'SST-1255 varegruppe']);
        self::rows('UPDATE varer SET gruppe = $1 WHERE id = $2', [(int)self::ITEM_GROUP, (int)$item['id']]);
        return ['id' => (int)$item['id'], 'varenr' => (string)$item['varenr']];
    }

    /** The department's own VAT code SM 18 (a copy of SM 63 with this account and rate) and the setting maxDepVatRate_18. */
    private function departmentVatCode(string $vatAccount, string $rate): void
    {
        $year = self::$fx->regnaar();
        self::copyRow('grupper', "art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [self::VAT_CODE, $year],
            ['kodenr' => self::DEPARTMENT, 'box1' => $vatAccount, 'box2' => $rate]);
        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('maxDepVatRate_" . self::DEPARTMENT . "', 'ordre', $1)", [$rate]);
    }

    /** @return int ordrer.id of a new open order without lines, at the order VAT rate 25 (in $department, when given) */
    private function emptyOrder(?string $department = null): int
    {
        $debtor = self::$fx->debtor();
        $this->debtors[] = (int)$debtor['id'];
        $id = (int)self::$fx->order($debtor, [], ['status' => 0])['id'];
        self::rows('UPDATE ordrer SET momssats = 25, afd = $1 WHERE id = $2', [$department === null ? null : (int)$department, $id]);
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

    /**
     * Pick the item on the order and press Gem with the price left empty.
     *
     * @return array{warnings:list<string>, lines:list<array<string, mixed>>} the warnings about $varemomssats, and the item's lines
     */
    private function pickAndSave(int $orderId, int $itemId): array
    {
        $picked = $this->page("id=$orderId&vare_id=$itemId");
        $form = PageForm::fields($picked['html'], 'ordre');
        $form['save'] = 'Gem';
        $saved = $this->page("id=$orderId", $form);
        $this->assertStringNotContainsString('Uforudset hændelse', $saved['html']);
        return ['warnings' => self::rateWarnings($saved['warnings']), 'lines' => self::lines($orderId, $itemId)];
    }

    /** @return list<string> the warnings about $varemomssats */
    private static function rateWarnings(array $warnings): array
    {
        return array_values(array_unique(array_filter($warnings, static fn(string $w): bool => strpos($w, '$varemomssats') !== false)));
    }

    /** @return list<array{pris:float, vat_price:float, momssats:float, vat_account:float}> */
    private static function lines(int $orderId, int $itemId): array
    {
        return array_map(
            static fn(array $r): array => array_map('floatval', $r),
            self::rows(
                'SELECT pris, vat_price, momssats, vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2 ORDER BY id',
                [$orderId, $itemId]
            )
        );
    }

    /** A sales VAT code at 0 % (as Indstillinger saves it): the line is at 0 % with the code's VAT account. */
    public function test_a_vat_code_at_zero_percent_gives_the_line_zero_percent(): void
    {
        $item = $this->item('0');

        $result = $this->pickAndSave($this->emptyOrder(), $item['id']);

        $this->assertEquals([['pris' => 100.0, 'vat_price' => 100.0, 'momssats' => 0.0, 'vat_account' => (float)$this->tenantVatAccount()]], $result['lines'], 'the line is at the code\'s 0 %, not the order\'s 25 %');
        $this->assertSame([], $result['warnings'], 'no warning about $varemomssats');
    }

    /** The department's own VAT code at 0 % (maxDepVatRate_<department>): the line is at 0 % with that code's VAT account. */
    public function test_a_department_vat_code_at_zero_percent_gives_the_line_zero_percent(): void
    {
        $item = $this->item('25');
        $this->departmentVatCode($this->tenantVatAccount(), '0');

        $result = $this->pickAndSave($this->emptyOrder(self::DEPARTMENT), $item['id']);

        $this->assertEquals([['pris' => 100.0, 'vat_price' => 100.0, 'momssats' => 0.0, 'vat_account' => (float)$this->tenantVatAccount()]], $result['lines'], 'the line is at the department\'s 0 %');
        $this->assertSame([], $result['warnings'], 'no warning about $varemomssats');
    }

    /** A VAT code without any rate (only possible directly in the database) still gives the order's rate, as before, without the warning. */
    public function test_a_vat_code_without_a_rate_gives_the_orders_rate_as_before(): void
    {
        $item = $this->item('');

        $result = $this->pickAndSave($this->emptyOrder(), $item['id']);

        $this->assertEquals([['pris' => 100.0, 'vat_price' => 125.0, 'momssats' => 25.0, 'vat_account' => (float)$this->tenantVatAccount()]], $result['lines'], 'the order\'s rate, as before');
        $this->assertSame([], $result['warnings'], 'no warning about $varemomssats');
    }

    /** Control: the department's own VAT code at 12 % gives the line 12 %, and the account's code at 25 % gives 25 %, as before. */
    public function test_rates_above_zero_are_used_as_before(): void
    {
        $item = $this->item('25');
        $result = $this->pickAndSave($this->emptyOrder(), $item['id']);
        $this->assertSame([], $result['warnings']);
        $this->assertEquals([['pris' => 100.0, 'vat_price' => 125.0, 'momssats' => 25.0, 'vat_account' => (float)$this->tenantVatAccount()]], $result['lines']);

        $this->departmentVatCode($this->tenantVatAccount(), '12');
        $result = $this->pickAndSave($this->emptyOrder(self::DEPARTMENT), $item['id']);
        $this->assertSame([], $result['warnings']);
        $this->assertEquals([['pris' => 100.0, 'vat_price' => 112.0, 'momssats' => 12.0, 'vat_account' => (float)$this->tenantVatAccount()]], $result['lines']);
    }

    /** The till: a scanned item of a 0 % VAT code is added at 0 %, so its price incl. VAT is its price (100,00, not 125,00). */
    public function test_the_till_adds_an_item_of_a_zero_percent_vat_code_at_zero_percent(): void
    {
        $item = $this->item('0');
        $barcode = 'SSTXXXXBAR' . $item['id'];
        self::rows('UPDATE varer SET stregkode = $1 WHERE id = $2', [$barcode, $item['id']]);
        $guard = CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb() . '/1.tid';

        $warnings = [];
        $till = function (string $query, array $post) use ($guard, &$warnings): string {
            if (is_file($guard)) {
                unlink($guard); // opret_posordre()'s one-second double-click guard
            }
            $res = $this->runChildJson('run_pos_ordre_page.php', [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post)]);
            $warnings = array_merge($warnings, $res['warnings'] ?? []);
            return (string)$res['html'];
        };
        $html = $till('id=0&kasse=1', ['varenr_ny' => $barcode, 'fokus' => 'varenr_ny']);
        preg_match("/<form name='pos_ordre' action='pos_ordre\\.php\\?([^']*)'/", $html, $m);
        $fields = PageForm::fields($html, 'pos_ordre');
        $fields['antal_ny'] = '1';
        $html = $till(html_entity_decode($m[1] ?? '', ENT_QUOTES), $fields);
        if (preg_match("/<form name='pos_ordre' action='pos_ordre\\.php\\?([^']*)'/", $html, $m)) {
            // Should the till ask for a price (focus pris_ny), the cashier types the item's price.
            $fields = PageForm::fields($html, 'pos_ordre');
            if (array_key_exists('pris_ny', $fields)) {
                $fields['pris_ny'] = '100,00';
                $till(html_entity_decode($m[1], ENT_QUOTES), $fields);
            }
        }

        $lines = array_map(
            static fn(array $r): array => array_map('floatval', $r),
            self::rows('SELECT pris, vat_price, momssats FROM ordrelinjer WHERE vare_id = $1', [$item['id']])
        );
        $this->assertCount(1, $lines, 'one line');
        $this->assertEqualsWithDelta(0.0, $lines[0]['momssats'], 0.001, 'at the code\'s 0 %');
        $this->assertEqualsWithDelta(100.0, $lines[0]['pris'], 0.001, 'the item\'s price');
        $this->assertEqualsWithDelta(100.0, $lines[0]['vat_price'], 0.001, 'the price incl. VAT is the price');
        $this->assertSame([], self::rateWarnings($warnings), 'no warning about $varemomssats');
    }
}
