<?php
// tests/characterization/api/RestShopLineRefusalTest.test.php
//
// SST-1256: the REST API's insert_shop_orderline (api/rest_api.php) adds a webshop line through opret_ordrelinje()
// (includes/ordrefunc.php) and answers the new line's id, read as the newest line of the item on the order. When
// opret_ordrelinje() refused the line (it returns its reason as text), that lookup still found an earlier line of the
// same item, so the shop got that line's id and took the line as added; on an order without such a line it got null.
// Now a refusal is answered with opret_ordrelinje()'s reason (UTF-8) and no line id, also a quantity too large to
// write (opret_ordrelinje() prints an alert and still returns a sum there, so it signals the refusal explicitly). What opret_ordrelinje() prints
// for a browser (the alert for an item group without a sales account) is caught by the API, so it no longer comes
// before the JSON answer; browser callers still get it.
//
// Driven as a webshop calls it, through support/run_rest_api.php. Made-up data only; the item group, account and
// item are the test's own.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1256 Created.
// 20261225 CL/MMR SST-1259 A unit merged into an earlier line of the item at the same price (PO) is answered with that line's id.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class RestShopLineRefusalTest extends CharacterizationTestCase
{
    /** The test's own item group and sales account. */
    private const ITEM_GROUP = '64';
    private const ACCOUNT = '64450';

    /** The test tenant's own API key (grupper art API). */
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
            self::rows('DELETE FROM variant_varer WHERE vare_id = ANY($1::int[])', [$ids]);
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
     * The test's item: 100,00 in its own item group (a copy of the tenant's, sales account 64450 with the tenant's VAT
     * code), sent by its barcode.
     *
     * @return array{id:int, varenr:string, barcode:string}
     */
    private function item(string $itemNo): array
    {
        $year = self::$fx->regnaar();
        $item = self::$fx->item(['beskrivelse' => 'SST-1256 vare', 'salgspris' => 100.00, 'varenr' => self::stored($itemNo)]);
        $this->items[] = (int)$item['id'];
        $source = self::one("SELECT box4 FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], $year]);
        self::copyRow('kontoplan', 'kontonr = $1 AND regnskabsaar = $2', [(string)$source['box4'], $year],
            ['kontonr' => self::ACCOUNT, 'beskrivelse' => 'SST-1256 salg']);
        self::copyRow('grupper', "art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string)$item['gruppe'], $year],
            ['kodenr' => self::ITEM_GROUP, 'box4' => self::ACCOUNT, 'box7' => '', 'beskrivelse' => 'SST-1256 varegruppe']);
        $barcode = 'SST1256BAR' . $item['id'];
        self::rows('UPDATE varer SET gruppe = $1, stregkode = $2 WHERE id = $3', [(int)self::ITEM_GROUP, $barcode, (int)$item['id']]);
        return ['id' => (int)$item['id'], 'varenr' => $itemNo, 'barcode' => $barcode];
    }

    /** The text as the tenant stores it: UTF-8, or LATIN9 in a LATIN9 regnskab. */
    private static function stored(string $text): string
    {
        $encoding = self::one('SELECT pg_encoding_to_char(encoding) AS e FROM pg_database WHERE datname = current_database()');
        return ($encoding['e'] ?? 'UTF8') === 'UTF8' ? $text : mb_convert_encoding($text, 'ISO-8859-15', 'UTF-8');
    }

    /** @return int ordrer.id of a new open order (art $art) without lines, at 25 % */
    private function emptyOrder(string $art = 'DO'): int
    {
        $debtor = self::$fx->debtor();
        $this->debtors[] = (int)$debtor['id'];
        $id = (int)self::$fx->order($debtor, [], ['status' => 0, 'art' => $art])['id'];
        self::rows('UPDATE ordrer SET momssats = 25 WHERE id = $1', [$id]);
        return $id;
    }

    /**
     * The webshop adds the item to the order by its barcode (insert_shop_orderline, 1 at $price).
     *
     * @return array{answer:mixed, lines:list<array{id:string, antal:float, pris:float}>}
     */
    private function shopLine(int $orderId, array $item, string $price = '100', string $encode = '', string $quantity = '1'): array
    {
        $res = self::runChild('run_rest_api.php', [json_encode([
            'db' => CharacterizationEnv::testDb(),
            'saldiuser' => 'chartest',
            'key' => self::$apiKey,
            'action' => 'insert_shop_orderline',
            'saldi_ordre_id' => (string)$orderId,
            'stregkode' => $item['barcode'],
            'beskrivelse' => 'SST-1256 webshop',
            'antal' => $quantity,
            'pris' => $price,
            'lager' => '1',
            'rabat' => '0',
            'momsfri' => '',
        ]), $encode]);
        $stdout = trim($res['stdout']);
        $answer = json_decode($stdout, true);
        $this->assertNotSame('', $stdout, 'the answer is not empty');
        $this->assertSame(JSON_ERROR_NONE, json_last_error(), "the whole answer is one JSON document, nothing printed before it: $stdout");
        $lines = array_map(
            static fn(array $r): array => ['id' => (string)$r['id'], 'antal' => (float)$r['antal'], 'pris' => (float)$r['pris']],
            self::rows('SELECT id, antal, pris FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2 ORDER BY id', [$orderId, $item['id']])
        );
        return ['answer' => $answer, 'lines' => $lines];
    }

    /**
     * An order with a valid line of the item; then the line is refused for $reason: the answer is that reason (twice,
     * as a shop retries), not the earlier line's id, and the earlier line is the only one, unchanged.
     */
    private function assertRefusedAfterAnEarlierLine(array $item, callable $break, string $reason, string $price = '100', string $encode = ''): void
    {
        $orderId = $this->emptyOrder();
        $first = $this->shopLine($orderId, $item, '100', $encode);
        $this->assertCount(1, $first['lines'], 'the first line is added');
        $this->assertSame($first['lines'][0]['id'], (string)$first['answer'], 'and answered with its id');

        $break();
        foreach ([1, 2] as $try) {
            $result = $this->shopLine($orderId, $item, $price, $encode);
            $this->assertSame($reason, $result['answer'], "try $try: the reason, not the earlier line's id");
            $this->assertSame($first['lines'], $result['lines'], "try $try: no new line, the earlier line unchanged");
        }
    }

    /** An item with variants, sent without its variant. */
    public function test_an_item_with_variants_sent_without_a_variant_is_answered_with_the_reason(): void
    {
        $item = $this->item('SST1256-V');
        $this->assertRefusedAfterAnEarlierLine($item, function () use ($item): void {
            self::rows("INSERT INTO variant_varer (vare_id, variant_type, variant_stregkode) VALUES ($1, '0', $2)", [$item['id'], 'SST1256VAR' . $item['id']]);
        }, 'Brug stregkode ved variant_varer');
    }

    /** An item group without a sales account: the reason, and no browser alert printed before the JSON answer. */
    public function test_an_item_group_without_a_sales_account_is_answered_with_the_reason(): void
    {
        $item = $this->item('SST1256-K');
        $this->assertRefusedAfterAnEarlierLine($item, function (): void {
            self::rows("UPDATE grupper SET box4 = '' WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [self::ITEM_GROUP, self::$fx->regnaar()]);
        }, 'Bogføringskonto ikke sat for varegruppe: ' . self::ITEM_GROUP . '!');
    }

    /** @return array<string, array{string, string}> installation charset, item number (UTF-8 here) */
    public static function itemNumbers(): array
    {
        return [
            'UTF8, plain' => ['UTF8', 'SST1256-G'],
            'UTF8, Å®' => ['UTF8', 'BLÅ®-3'],
            'LATIN9, Ø' => ['LATIN9', 'RØD-3'],
            // Not 'BLÅ®-3' on LATIN9: its bytes C5 AE are also valid UTF-8, and opret_ordrelinje() escapes the item number it read
            // with db_escape_string(), whose encoding guess turns them into '?' (the order line gets 'BL?-3' too); a separate matter.
        ];
    }

    /** An item without an item group: the reason with the item number as the item card has it, in UTF-8. */
    #[\PHPUnit\Framework\Attributes\DataProvider('itemNumbers')]
    public function test_an_item_without_an_item_group_is_answered_with_the_reason(string $encode, string $itemNo): void
    {
        $item = $this->item($itemNo);
        $this->assertRefusedAfterAnEarlierLine($item, function () use ($item): void {
            self::rows('UPDATE varer SET gruppe = NULL WHERE id = $1', [$item['id']]);
        }, "Varenr $itemNo er ikke tilknyttet en varegruppe!", '100', $encode);
    }

    /** A price above the limit. */
    public function test_a_price_above_the_limit_is_answered_with_the_reason(): void
    {
        $item = $this->item('SST1256-P');
        $this->assertRefusedAfterAnEarlierLine($item, static function (): void {
        }, 'Ulovlig v&aelig;rdi i prisfelt', '100000000');
    }

    /** Control: a valid line on an order with an earlier line of the item is answered with the new line's id, as before. */
    public function test_a_valid_line_is_answered_with_its_id_as_before(): void
    {
        $item = $this->item('SST1256-OK');
        $orderId = $this->emptyOrder();
        $first = $this->shopLine($orderId, $item);
        $second = $this->shopLine($orderId, $item, '80');
        $this->assertCount(2, $second['lines'], 'a line at another price is a new line');
        $this->assertSame($second['lines'][1]['id'], (string)$second['answer'], 'answered with the new line\'s id');
        $this->assertSame($first['lines'][0], $second['lines'][0]);
    }

    /** @return array<string, array{string}> installation charset */
    public static function encodings(): array
    {
        return ['UTF8' => ['UTF8'], 'LATIN9' => ['LATIN9']];
    }

    /** @return list<array{id:string, antal:float, pris:float}> the order's lines of the item */
    private static function itemLines(int $orderId, array $item): array
    {
        return array_map(
            static fn(array $r): array => ['id' => (string)$r['id'], 'antal' => (float)$r['antal'], 'pris' => (float)$r['pris']],
            self::rows('SELECT id, antal, pris FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2 ORDER BY id', [$orderId, $item['id']])
        );
    }

    /**
     * A quantity too large to write (opret_ordrelinje() prints an alert, writes nothing and still returns a sum): on an empty
     * order, after an earlier line, and on a PO where the merged quantity reaches the limit. Each is answered with the reason
     * twice, nothing changes, and a valid unit afterwards is answered with its line's id.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('encodings')]
    public function test_a_quantity_too_large_is_answered_with_the_reason(string $encode): void
    {
        $item = $this->item('SST1256-Q' . $encode);

        $orderId = $this->emptyOrder();
        foreach ([1, 2] as $try) {
            $result = $this->shopLine($orderId, $item, '100', $encode, '100000000000');
            $this->assertSame('Antal (100.000.000.000,00) er for stort, reducer antal', $result['answer'], "empty order, try $try");
            $this->assertSame([], $result['lines'], "empty order, try $try: no line");
        }
        $valid = $this->shopLine($orderId, $item, '100', $encode);
        $this->assertCount(1, $valid['lines']);
        $this->assertSame($valid['lines'][0]['id'], (string)$valid['answer'], 'a valid unit afterwards gets its id');

        $orderId = $this->emptyOrder();
        $first = $this->shopLine($orderId, $item, '100', $encode);
        foreach ([1, 2] as $try) {
            $result = $this->shopLine($orderId, $item, '100', $encode, '100000000000');
            $this->assertSame('Antal (100.000.000.000,00) er for stort, reducer antal', $result['answer'], "after an earlier line, try $try");
            $this->assertSame($first['lines'], $result['lines'], "after an earlier line, try $try: unchanged");
        }

        $orderId = $this->emptyOrder('PO');
        $first = $this->shopLine($orderId, $item, '100', $encode);
        $this->assertCount(1, $first['lines']);
        foreach ([1, 2] as $try) {
            $result = $this->shopLine($orderId, $item, '100', $encode, '99999999999');
            $this->assertSame('Antal (100.000.000.000,00) er for stort, reducer antal', $result['answer'], "PO merge reaching the limit, try $try");
            $this->assertSame($first['lines'], self::itemLines($orderId, $item), "PO merge, try $try: unchanged");
        }
        $more = $this->shopLine($orderId, $item, '100', $encode);
        $this->assertSame($first['lines'][0]['id'], (string)$more['answer'], 'a valid unit afterwards is merged into the line and answered with its id');
        $this->assertSame(2.0, self::itemLines($orderId, $item)[0]['antal']);
    }

    /**
     * On a PO, opret_ordrelinje() adds a unit at the price of an earlier line of the item to that line. The answer is the
     * id of the line the unit went to, not the newest line of the item (prices 100, 100, 80, 100: the fourth unit goes to
     * the 100 line, the newest line is the 80 one). The id is answered as a JSON string, as before (compared without a cast).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('encodings')]
    public function test_a_unit_merged_into_an_earlier_line_is_answered_with_that_lines_id(string $encode): void
    {
        $item = $this->item('SST1256-M' . $encode);

        $orderId = $this->emptyOrder('PO');
        $first = $this->shopLine($orderId, $item, '100', $encode);
        $this->assertSame($first['lines'][0]['id'], $first['answer'], 'the first unit is a line, answered with its id');
        $same = $this->shopLine($orderId, $item, '100', $encode);
        $this->assertSame([['id' => $first['lines'][0]['id'], 'antal' => 2.0, 'pris' => 100.0]], $same['lines'], 'the second unit at 100 goes to that line');
        $this->assertSame($first['lines'][0]['id'], $same['answer'], 'and is answered with its id');
        $other = $this->shopLine($orderId, $item, '80', $encode);
        $this->assertCount(2, $other['lines'], 'a unit at 80 is a new line');
        $this->assertSame($other['lines'][1]['id'], $other['answer'], 'answered with the new line\'s id');
        $again = $this->shopLine($orderId, $item, '100', $encode);
        $this->assertSame(
            [['id' => $first['lines'][0]['id'], 'antal' => 3.0, 'pris' => 100.0], ['id' => $other['lines'][1]['id'], 'antal' => 1.0, 'pris' => 80.0]],
            $again['lines'],
            'a fourth unit at 100 goes to the 100 line'
        );
        $this->assertSame($first['lines'][0]['id'], $again['answer'], 'and is answered with the 100 line\'s id, not the 80 line\'s');
    }

    /** Control: on a DO every unit is a line of its own (prices 100, 80, 100), answered with its id. */
    #[\PHPUnit\Framework\Attributes\DataProvider('encodings')]
    public function test_each_unit_on_a_do_is_answered_with_its_own_lines_id(string $encode): void
    {
        $item = $this->item('SST1256-D' . $encode);
        $orderId = $this->emptyOrder('DO');
        $answers = [];
        foreach (['100', '80', '100'] as $price) {
            $answers[] = $this->shopLine($orderId, $item, $price, $encode)['answer'];
        }
        $this->assertSame(array_column(self::itemLines($orderId, $item), 'id'), $answers, 'on a DO each unit is a line of its own, answered with its id');
    }
}
