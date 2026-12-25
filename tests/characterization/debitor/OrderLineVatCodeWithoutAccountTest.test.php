<?php
// tests/characterization/debitor/OrderLineVatCodeWithoutAccountTest.test.php
//
// SST-1250: Gem on a customer order adds the picked item through opret_ordrelinje() (includes/ordrefunc.php).
// The line's VAT account comes from the sales VAT code (grupper art 'SM', box1): the code on the item group's
// sales account, or with the setting maxDepVatRate_<department> the code whose number is the department.
// When that VAT code has no VAT account, or the department has the setting but no VAT code of its own, the VAT
// account was never set, and the insert wrote vat_account = '' into a numeric column: an SQL error («Uforudset
// hændelse»), no line, an error mail, and the request stopped. Now the line is not added either, but the user is told
// why («Manglende konto for salgsmoms: momskode S..»), and an API caller gets that text back instead of a printed
// alert. A sales account without any VAT code keeps the existing warning («... indsat uden moms»): the line is added
// without VAT, now also with vat_price without VAT, and a webshop still gets its JSON answer.
//
// Driven as a user drives it, through support/run_debitor_order_page.php: pick the item (?vare_id=), press Gem.
// And as a webshop adds a line, through support/run_rest_api.php (insert_shop_orderline), and as the till adds a
// scanned item, through support/run_pos_ordre_page.php. The message is a JavaScript string from jsString(), so an
// item number with an apostrophe is shown as it is.
// Made-up data only; the VAT code, account, item group and department are the test's own.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1250 Created.
// 20261225 CL/MMR SST-1256 The webshop's answer for an item without an item group is opret_ordrelinje()'s reason, no longer null.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';
require_once __DIR__ . '/../../../includes/std_func.php';

final class OrderLineVatCodeWithoutAccountTest extends CharacterizationTestCase
{
    /** The test's own sales VAT code, sales account, item group and department. */
    private const VAT_CODE = '62';
    private const ACCOUNT = '62450';
    private const ITEM_GROUP = '62';
    private const DEPARTMENT = '17';

    /** The test tenant's own API key (grupper art API), for the webshop calls. */
    private static string $apiKey;

    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** @var list<int> adresser.id of the customers a test made */
    private array $debtors = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$apiKey = bin2hex(random_bytes(16));
        self::rows("DELETE FROM grupper WHERE art = 'API'");
        self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, box1, box2) VALUES ($1, 'API', '1', $2, '*')", [Fixtures::TAG, self::$apiKey]);
        // Till register 1 with a cash and a card payment, as PosItemNumberQuoteTest sets it up.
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
     * The test's item: 100,00 excl. VAT in its own item group, whose sales account has the VAT code $accountVat
     * (default the test's SM 62, '' = none); SM 62 is at 25 % with the VAT account $vatAccount ('' = none).
     *
     * @return int varer.id
     */
    private function item(string $vatAccount, string $accountVat = 'S' . self::VAT_CODE): int
    {
        return $this->itemRow($vatAccount, $accountVat)['id'];
    }

    /** @return array{id:int, varenr:string} the item of item() */
    private function itemRow(string $vatAccount, string $accountVat = 'S' . self::VAT_CODE, ?string $itemNo = null): array
    {
        $year = self::$fx->regnaar();
        $item = self::$fx->item(['beskrivelse' => 'SST-1250 vare', 'salgspris' => 100.00] + ($itemNo === null ? [] : ['varenr' => $itemNo]));
        $this->items[] = (int)$item['id'];
        $source = self::one("SELECT box4 FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], $year]);
        $sm = self::one("SELECT kodenr FROM grupper WHERE art = 'SM' AND fiscal_year = $1 ORDER BY kodenr LIMIT 1", [$year]);
        $this->assertNotNull($sm, 'the tenant has a sales VAT code');

        self::copyRow('grupper', "art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [(string)$sm['kodenr'], $year],
            ['kodenr' => self::VAT_CODE, 'box1' => $vatAccount, 'box2' => '25']);
        self::copyRow('kontoplan', 'kontonr = $1 AND regnskabsaar = $2', [(string)$source['box4'], $year],
            ['kontonr' => self::ACCOUNT, 'moms' => $accountVat, 'beskrivelse' => 'SST-1250 salg']);
        self::copyRow('grupper', "art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], $year],
            ['kodenr' => self::ITEM_GROUP, 'box4' => self::ACCOUNT, 'box7' => '', 'beskrivelse' => 'SST-1250 varegruppe']);
        self::rows('UPDATE varer SET gruppe = $1 WHERE id = $2', [(int)self::ITEM_GROUP, (int)$item['id']]);
        return ['id' => (int)$item['id'], 'varenr' => (string)$item['varenr']];
    }

    /** @return int ordrer.id of a new open order without lines, at the order VAT rate 25 */
    private function emptyOrder(): int
    {
        $debtor = self::$fx->debtor();
        $this->debtors[] = (int)$debtor['id'];
        $id = (int)self::$fx->order($debtor, [], ['status' => 0])['id'];
        self::rows('UPDATE ordrer SET momssats = 25 WHERE id = $1', [$id]);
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

    /**
     * Pick the item on the order and press Gem with the price left empty.
     *
     * @return array{saved:array{html:string, warnings:list<string>}, lines:list<array<string, mixed>>}
     */
    private function pickAndSave(int $orderId, int $itemId): array
    {
        $picked = $this->page("id=$orderId&vare_id=$itemId");
        $this->assertSame([], self::sqlErrors($picked), 'picking the item runs no broken SQL');
        $form = PageForm::fields($picked['html'], 'ordre');
        $form['save'] = 'Gem';
        $saved = $this->page("id=$orderId", $form);
        $lines = self::rows(
            'SELECT pris::float8 AS pris, vat_price::float8 AS vat_price, momssats::float8 AS momssats, vat_account::float8 AS vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2',
            [$orderId, $itemId]
        );
        return ['saved' => $saved, 'lines' => $lines];
    }

    /** The cases this ticket is about: no SQL error, no line, and the page says which VAT code lacks its account. */
    private function assertNotAddedAndExplained(array $result, string $vatCode): void
    {
        $this->assertSame([], self::sqlErrors($result['saved']), 'Gem runs no broken SQL');
        $this->assertSame([], $result['lines'], 'the line is not added, as before');
        $this->assertStringContainsString("Manglende konto for salgsmoms: momskode $vatCode", $result['saved']['html'], 'the user is told why');
    }

    /** The text of the page's alert(...) built by jsString(), decoded; null when there is none that parses. */
    private static function alertText(string $html): ?string
    {
        if (!preg_match('/<script>alert\(("(?:[^"\\\\]|\\\\.)*")\);<\/script>/', $html, $m)) {
            return null;
        }
        $text = json_decode($m[1]);
        return is_string($text) ? $text : null;
    }

    /**
     * An item number with characters JavaScript and HTML treat specially: the alert is a valid JavaScript string with the
     * item number as it is, on both VAT branches. (An apostrophe is in the till test below: on live the order page cannot
     * add an item whose number has an apostrophe or a double quote at all, before and after this change.)
     */
    public function test_the_message_shows_the_item_number_as_it_is_on_both_vat_branches(): void
    {
        $itemNo = 'SST1250&<A';
        $item = $this->itemRow('', 'S' . self::VAT_CODE, $itemNo);
        $result = $this->pickAndSave($this->emptyOrder(), $item['id']);
        $this->assertSame([], $result['lines']);
        $this->assertSame("Manglende konto for salgsmoms: momskode S62 (Varenr: $itemNo er ikke indsat)", self::alertText($result['saved']['html']), 'the account branch');

        self::rows("UPDATE grupper SET box1 = $1 WHERE art = 'SM' AND kodenr = $2 AND fiscal_year = $3", [$this->tenantVatAccount(), self::VAT_CODE, self::$fx->regnaar()]);
        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('maxDepVatRate_" . self::DEPARTMENT . "', 'ordre', '25')");
        $orderId = $this->emptyOrder();
        self::rows('UPDATE ordrer SET afd = $1 WHERE id = $2', [(int)self::DEPARTMENT, $orderId]);
        $result = $this->pickAndSave($orderId, $item['id']);
        $this->assertSame([], $result['lines']);
        $this->assertSame("Manglende konto for salgsmoms: momskode S17 for afdeling 17 (Varenr: $itemNo er ikke indsat)", self::alertText($result['saved']['html']), 'the department branch');
    }

    /** The till: a scanned item whose VAT code has no VAT account is not added, and the till says why. */
    public function test_the_till_stops_with_the_message(): void
    {
        $item = $this->itemRow('', 'S' . self::VAT_CODE, "SST1250'P");
        $barcode = 'SST1250BAR' . $item['id'];
        self::rows('UPDATE varer SET stregkode = $1 WHERE id = $2', [$barcode, $item['id']]);
        $guard = CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb() . '/1.tid';

        $till = function (string $query, array $post) use ($guard): string {
            if (is_file($guard)) {
                unlink($guard); // opret_posordre()'s one-second double-click guard
            }
            $res = $this->runChildJson('run_pos_ordre_page.php', [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post)]);
            return (string)$res['html'];
        };
        $html = $till('id=0&kasse=1', ['varenr_ny' => $barcode, 'fokus' => 'varenr_ny']);
        preg_match("/<form name='pos_ordre' action='pos_ordre\\.php\\?([^']*)'/", $html, $m);
        $fields = PageForm::fields($html, 'pos_ordre');
        $fields['antal_ny'] = '1';
        $html = $till(html_entity_decode($m[1] ?? '', ENT_QUOTES), $fields);
        if (preg_match("/<form name='pos_ordre' action='pos_ordre\\.php\\?([^']*)'/", $html, $m)) {
            // The till shows this item without a price and asks for one (focus pris_ny); the cashier types it.
            $fields = PageForm::fields($html, 'pos_ordre');
            $fields['pris_ny'] = '125,00';
            $html = $till(html_entity_decode($m[1], ENT_QUOTES), $fields);
        }

        $this->assertSame([], self::rows('SELECT id FROM ordrelinjer WHERE vare_id = $1', [$item['id']]), 'no line');
        $this->assertSame("Manglende konto for salgsmoms: momskode S62 (Varenr: SST1250'P er ikke indsat)", self::alertText($html));
        $this->assertStringNotContainsString('invalid input syntax', $html);
    }

    /** A sales VAT code with a rate but without a VAT account. */
    public function test_a_vat_code_without_a_vat_account_stops_with_a_clear_message(): void
    {
        $itemId = $this->item('');
        $orderId = $this->emptyOrder();

        $this->assertNotAddedAndExplained($this->pickAndSave($orderId, $itemId), 'S' . self::VAT_CODE);
    }

    /** The setting maxDepVatRate_<department> without a VAT code numbered as the department. */
    public function test_a_department_setting_without_its_own_vat_code_stops_with_a_clear_message(): void
    {
        $itemId = $this->item($this->tenantVatAccount());
        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('maxDepVatRate_" . self::DEPARTMENT . "', 'ordre', '25')");
        $orderId = $this->emptyOrder();
        self::rows('UPDATE ordrer SET afd = $1 WHERE id = $2', [(int)self::DEPARTMENT, $orderId]);

        $this->assertNotAddedAndExplained($this->pickAndSave($orderId, $itemId), 'S' . self::DEPARTMENT);
    }

    /** A sales account without a VAT code: the existing warning adds the line without VAT, now with vat_price without VAT. */
    public function test_a_sales_account_without_a_vat_code_adds_the_line_without_vat_as_before(): void
    {
        $itemId = $this->item($this->tenantVatAccount(), '');
        $orderId = $this->emptyOrder();

        $result = $this->pickAndSave($orderId, $itemId);

        $this->assertSame([], self::sqlErrors($result['saved']));
        $this->assertCount(1, $result['lines'], 'the line is added');
        $this->assertEqualsWithDelta(0.0, $result['lines'][0]['momssats'], 0.001, 'without VAT, as the warning says');
        $this->assertEqualsWithDelta(0.0, $result['lines'][0]['vat_account'], 0.001);
        $this->assertEqualsWithDelta(100.0, $result['lines'][0]['vat_price'], 0.001, 'the price incl. VAT is the net price');
        $this->assertStringContainsString('indsat uden moms', $result['saved']['html'], 'the existing warning');
    }

    /**
     * A webshop adds the item to the order (api/rest_api.php insert_shop_orderline, 1 at 100,00).
     *
     * @return array{stdout:string, answer:mixed, lines:list<array<string, mixed>>}
     */
    private function shopLine(int $orderId, array $item, string $encode = '', ?string $sentItemNo = null): array
    {
        $res = self::runChild('run_rest_api.php', [json_encode([
            'db' => CharacterizationEnv::testDb(),
            'saldiuser' => 'chartest',
            'key' => self::$apiKey,
            'action' => 'insert_shop_orderline',
            'saldi_ordre_id' => (string)$orderId,
            'varenr' => $sentItemNo ?? $item['varenr'],
            'beskrivelse' => 'SST-1250 webshop',
            'antal' => '1',
            'pris' => '100',
            'lager' => '1',
            'rabat' => '0',
            'momsfri' => '',
        ]), $encode]);
        $stdout = trim($res['stdout']);
        $answer = json_decode($stdout, true);
        $this->assertNotSame('', $stdout, 'the answer is not empty');
        $this->assertSame(JSON_ERROR_NONE, json_last_error(), "the whole answer is one JSON document, nothing printed before it: $stdout");
        $lines = self::rows(
            'SELECT id, pris::float8 AS pris, vat_price::float8 AS vat_price, momssats::float8 AS momssats, vat_account::float8 AS vat_account FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2',
            [$orderId, $item['id']]
        );
        return ['stdout' => $stdout, 'answer' => $answer, 'lines' => $lines];
    }

    /** No line, and the answer is the reason (JSON), also when the shop sends the line again. */
    private function assertShopLineNotAdded(int $orderId, array $item, string $vatCode): void
    {
        foreach ([1, 2] as $try) {
            $result = $this->shopLine($orderId, $item);
            $this->assertSame([], $result['lines'], "try $try: no line");
            $this->assertSame("Manglende konto for salgsmoms: $vatCode (Varenr: {$item['varenr']} er ikke indsat)", $result['answer'], "try $try: the reason, no line id");
        }
    }

    public function test_a_webshop_line_with_a_vat_code_without_a_vat_account_is_not_added(): void
    {
        $item = $this->itemRow('');
        $orderId = $this->emptyOrder();

        $this->assertShopLineNotAdded($orderId, $item, 'momskode S62');
    }

    /** An order that already has a line of the item: a refused line is not answered with that line's id. */
    public function test_a_refused_webshop_line_is_not_answered_with_an_earlier_lines_id(): void
    {
        $item = $this->itemRow($this->tenantVatAccount());
        $orderId = $this->emptyOrder();
        $first = $this->shopLine($orderId, $item);
        $this->assertCount(1, $first['lines']);
        self::rows("UPDATE grupper SET box1 = '' WHERE art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [self::VAT_CODE, self::$fx->regnaar()]);

        foreach ([1, 2] as $try) {
            $result = $this->shopLine($orderId, $item);
            $this->assertSame("Manglende konto for salgsmoms: momskode S62 (Varenr: {$item['varenr']} er ikke indsat)", $result['answer'], "try $try: the reason, not the earlier line's id");
        }
        $after = self::rows('SELECT id, antal::float8 AS antal, pris::float8 AS pris FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', [$orderId, $item['id']]);
        $this->assertSame([['id' => $first['lines'][0]['id'], 'antal' => 1.0, 'pris' => 100.0]], array_map(static fn($r) => ['id' => $r['id'], 'antal' => (float)$r['antal'], 'pris' => (float)$r['pris']], $after), 'the earlier line is unchanged');
    }

    public function test_a_webshop_line_with_a_department_setting_without_its_own_vat_code_is_not_added(): void
    {
        $item = $this->itemRow($this->tenantVatAccount());
        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('maxDepVatRate_" . self::DEPARTMENT . "', 'ordre', '25')");
        $orderId = $this->emptyOrder();
        self::rows('UPDATE ordrer SET afd = $1 WHERE id = $2', [(int)self::DEPARTMENT, $orderId]);

        $this->assertShopLineNotAdded($orderId, $item, 'momskode S17 for afdeling 17');
    }

    /** @return array<string, array{string, string}> installation charset, item number (UTF-8 here) */
    public static function shopItemNumbers(): array
    {
        return [
            'LATIN9, Ø' => ['LATIN9', 'RØD-2'],
            'LATIN9, bytes that are also valid UTF-8 (Å® is C5 AE)' => ['LATIN9', 'BLÅ®-2'],
            'UTF8, Å®' => ['UTF8', 'BLÅ®-2'],
        ];
    }

    /**
     * The item number with non-ASCII letters, sent by its barcode: the answer is one JSON string with the item number as
     * the item card has it (opret_ordrelinje() converts it from the connection's encoding), for both VAT branches and
     * after an earlier valid line; a valid line still gets its id; an item without an item group is answered as before.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('shopItemNumbers')]
    public function test_a_webshop_refusal_is_one_json_string_with_the_item_number(string $encode, string $itemNo): void
    {
        $vatAccount = $this->tenantVatAccount();
        $item = $this->itemRow('', 'S' . self::VAT_CODE, $itemNo);
        $barcode = 'SST1250BAR' . $item['id'];
        self::rows('UPDATE varer SET stregkode = $1 WHERE id = $2', [$barcode, $item['id']]);

        $orderId = $this->emptyOrder();
        foreach ([1, 2] as $try) {
            $result = $this->shopLine($orderId, $item, $encode, $barcode);
            $this->assertSame("Manglende konto for salgsmoms: momskode S62 (Varenr: $itemNo er ikke indsat)", $result['answer'], "account branch, try $try");
            $this->assertSame([], $result['lines']);
        }

        self::rows("UPDATE grupper SET box1 = $1 WHERE art = 'SM' AND kodenr = $2 AND fiscal_year = $3", [$vatAccount, self::VAT_CODE, self::$fx->regnaar()]);
        $valid = $this->shopLine($orderId, $item, $encode, $barcode);
        $this->assertCount(1, $valid['lines'], 'a valid line is added');
        $this->assertSame((string)$valid['lines'][0]['id'], (string)$valid['answer'], 'and answered with its id');

        self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('maxDepVatRate_" . self::DEPARTMENT . "', 'ordre', '25')");
        self::rows('UPDATE ordrer SET afd = $1 WHERE id = $2', [(int)self::DEPARTMENT, $orderId]);
        foreach ([1, 2] as $try) {
            $result = $this->shopLine($orderId, $item, $encode, $barcode);
            $this->assertSame("Manglende konto for salgsmoms: momskode S17 for afdeling 17 (Varenr: $itemNo er ikke indsat)", $result['answer'], "department branch after an earlier valid line, try $try");
            $this->assertSame([$valid['lines'][0]['id']], array_column($result['lines'], 'id'), 'the earlier line is the only one');
        }

        self::rows("DELETE FROM settings WHERE var_name = 'maxDepVatRate_" . self::DEPARTMENT . "'");
        self::rows('UPDATE varer SET gruppe = NULL WHERE id = $1', [$item['id']]);
        $result = $this->shopLine($this->emptyOrder(), $item, $encode, $barcode);
        // SST-1256: answered with opret_ordrelinje()'s reason, not a line id (the item number as opret_ordrelinje() escapes it)
        $this->assertIsString($result['answer'], 'an item without an item group is answered with the reason, no line id');
        $this->assertStringStartsWith('Varenr ', $result['answer']);
        $this->assertStringEndsWith(' er ikke tilknyttet en varegruppe!', $result['answer']);
        $this->assertSame([], $result['lines']);
    }

    /** A sales account without a VAT code through the webshop: added without VAT as before, and the answer is clean JSON. */
    public function test_a_webshop_line_with_a_sales_account_without_a_vat_code_gets_a_json_answer(): void
    {
        $item = $this->itemRow($this->tenantVatAccount(), '');
        $orderId = $this->emptyOrder();

        $result = $this->shopLine($orderId, $item);

        $this->assertCount(1, $result['lines']);
        $this->assertSame((string)$result['lines'][0]['id'], (string)$result['answer'], 'the answer is the new line\'s id');
        $this->assertEqualsWithDelta(0.0, $result['lines'][0]['momssats'], 0.001);
        $this->assertEqualsWithDelta($result['lines'][0]['pris'], $result['lines'][0]['vat_price'], 0.001, 'vat_price is the net price');
    }

    /** Control: a webshop line with a VAT code that has a VAT account gets its rate and account and a JSON answer, as before. */
    public function test_a_webshop_line_with_a_vat_account_is_used_as_before(): void
    {
        $vatAccount = $this->tenantVatAccount();
        $item = $this->itemRow($vatAccount);
        $orderId = $this->emptyOrder();

        $result = $this->shopLine($orderId, $item);

        $this->assertCount(1, $result['lines']);
        $this->assertSame((string)$result['lines'][0]['id'], (string)$result['answer']);
        $this->assertEqualsWithDelta(25.0, $result['lines'][0]['momssats'], 0.001);
        $this->assertEqualsWithDelta((float)$vatAccount, $result['lines'][0]['vat_account'], 0.001);
        $this->assertEqualsWithDelta(125.0, $result['lines'][0]['vat_price'], 0.001);
    }

    /** Control: the same VAT code with a VAT account gives the line its rate and account, as before. */
    public function test_a_vat_code_with_a_vat_account_is_used_as_before(): void
    {
        $vatAccount = $this->tenantVatAccount();
        $itemId = $this->item($vatAccount);
        $orderId = $this->emptyOrder();

        $result = $this->pickAndSave($orderId, $itemId);

        $this->assertSame([], self::sqlErrors($result['saved']), 'Gem runs no broken SQL');
        $this->assertCount(1, $result['lines']);
        $this->assertEqualsWithDelta(25.0, $result['lines'][0]['momssats'], 0.001);
        $this->assertEqualsWithDelta(125.0, $result['lines'][0]['vat_price'], 0.001);
        $this->assertEqualsWithDelta((float)$vatAccount, $result['lines'][0]['vat_account'], 0.001);
        $this->assertStringNotContainsString('Manglende konto for salgsmoms', $result['saved']['html']);
    }
}
