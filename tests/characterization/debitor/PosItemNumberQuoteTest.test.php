<?php
// tests/characterization/debitor/PosItemNumberQuoteTest.test.php
//
// SST-1175: an item whose number holds an apostrophe (e.g. ABC'1) is sold in the till, debitor/pos_ordre.php,
// typed into the Varenr field or picked in the item lookup (pos_ordre.php?vare_id=).
//
// Typed, the till escaped the number when it read the form and varescan() escaped it again, so the lookup searched
// for ABC''1, found nothing and opened the item lookup. Sent together with a quantity, the escaped number went on to
// opret_ordrelinje(), which escaped it once more and added no line. Picked, varescan() handed the raw number to
// find_pris(), which put it straight into its SQL: «Uforudset hændelse» and an error mail.
// The contract is now: the till keeps the number as typed and escapes it only in its own queries; varescan(),
// opret_ordrelinje() and find_pris() escape it once themselves.
//
// Each case is driven as the till's browser drives it, through support/run_pos_ordre_page.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1175 Created.
// 20261223 CL/MMR SST-1175 Review on #1538/#1539: an 11-character number with an apostrophe that starts like a letter barcode (a12345...) sells as typed.
//                 A genuine letter barcode is still read as its number, and the zero-price notice is one JavaScript string.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';
require_once __DIR__ . '/../../../includes/std_func.php'; // ifset()

final class PosItemNumberQuoteTest extends CharacterizationTestCase
{
    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Register 1 with a cash and a card payment, as PosDeliveryNoteNavigationTest sets it up.
        self::rows("DELETE FROM grupper WHERE art='POS'");
        self::rows("INSERT INTO grupper (art,kodenr,fiscal_year,box1,box2,box3,box4,box5,box6,box7,box9)
            VALUES ('POS','1',$1,'1','58200','1','1','Dankort','58050','1','')", [self::$regnaar]);
        self::rows("INSERT INTO grupper (art,kodenr,fiscal_year,box3,box4,box5,box6,box7,box10,box12)
            VALUES ('POS','2',$1,'localhost','','','','','','on')", [self::$regnaar]);
        self::rows("INSERT INTO grupper (art,kodenr,fiscal_year,box2,box3)
            VALUES ('POS','3',$1,'10','')", [self::$regnaar]);
        // A side menu (H, shown all day) with one button that opens menu 92 (funktion 2): its link carries the typed item number.
        self::rows("DELETE FROM grupper WHERE art='POSBUT'");
        self::rows("INSERT INTO grupper (art,kodenr,kode,beskrivelse,box1,box2,box3,box4,box5,box6,box7,box8,box12)
            VALUES ('POSBUT','91','H','Side','!','1','1','30','100','on','00:00','23:59','')");
        self::rows("DELETE FROM pos_buttons WHERE menu_id = 91");
        self::rows("INSERT INTO pos_buttons (menu_id,col,row,beskrivelse,vare_id,funktion,color) VALUES (91,1,1,'Menu 92',92,2,'')");
    }

    protected function setUp(): void
    {
        $max = self::one('SELECT COALESCE(max(id), 0) AS id FROM ordrer');
        $this->lastOrderId = (int)$max['id'];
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
        $this->items = [];
    }

    /** @return array<string, array{string, string}> item numbers a cashier can type, and the barcode of the item ('' for none) */
    public static function itemNumbers(): array
    {
        return [
            'apostrophe'             => ["SST1175'1", ''],
            'apostrophe, barcode'    => ["SST1175'2", '1175002'],
            'backslash'              => ['SST1175\\3', ''],
            'plain, as before'       => ['SST1175PLAIN4', ''],
            'plain barcode, as before' => ['SST1175PLAIN5', '1175005'],
            // 11 characters, 12 once the apostrophe is escaped: the letter-barcode rule (a12345... -> 1012345...) must not rewrite it.
            'apostrophe, starts like a letter barcode' => ["a12345A'BCD", ''],
        ];
    }

    /** @return array{id:int, varenr:string} an item with this number, 40,00 kr. ex VAT (50,00 kr. with 25 % VAT) unless another price is given */
    private function item(string $varenr, string $barcode = '', float $price = 40.00): array
    {
        $item = self::$fx->item(['varenr' => $varenr, 'salgspris' => $price, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        if ($barcode !== '') {
            self::rows('UPDATE varer SET stregkode = $1 WHERE id = $2', [$barcode, (int)$item['id']]);
        }
        return ['id' => (int)$item['id'], 'varenr' => $varenr];
    }

    /**
     * debitor/pos_ordre.php: a GET of this query, or a POST of the till form.
     *
     * @param array<string, string> $post
     * @return array{html:string, warnings:list<string>}
     */
    private function till(string $query, array $post = []): array
    {
        // opret_posordre() refuses a second new sale on a register within the same second (../temp/<db>/<kasse>.tid,
        // a double-click guard) and redirects instead; the tests start a sale far faster than a cashier.
        $guard = CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb() . '/1.tid';
        if (is_file($guard)) {
            unlink($guard);
        }
        $res = $this->runChildJson(
            'run_pos_ordre_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post)]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "pos_ordre.php?$query crashed");
        return ['html' => (string)$res['html'], 'warnings' => ifset($res, 'warnings', [])];
    }

    /**
     * The till form the page drew, and the query of its action, as the browser posts it back.
     *
     * @return array{query:string, fields:array<string, string>}
     */
    private static function form(array $page): array
    {
        preg_match("/<form name='pos_ordre' action='pos_ordre\\.php\\?([^']*)'/", $page['html'], $m);
        return ['query' => html_entity_decode(ifset($m, 1, ''), ENT_QUOTES), 'fields' => PageForm::fields($page['html'], 'pos_ordre')];
    }

    /** The SQL errors the request ran into, as db_select()/db_modify() report them on the page. */
    private static function sqlErrors(array $page): array
    {
        $errors = array_filter($page['warnings'], static fn(string $w): bool => stripos($w, 'pg_query') !== false || stripos($w, 'syntax') !== false);
        if (preg_match_all('/(Uforudset hændelse[^<"\n]*|syntax error[^<"\n]*|unterminated quoted string[^<"\n]*)/i', $page['html'], $m)) {
            $errors = array_merge($errors, $m[1]);
        }
        return array_values($errors);
    }

    /** @return list<array{vare_id:string, varenr:string, antal:string, pris:string}> the item lines of the test's till sales */
    private function lines(): array
    {
        return self::rows(
            'SELECT vare_id, varenr, antal::float8 AS antal, pris::float8 AS pris FROM ordrelinjer
              WHERE ordre_id > $1 AND vare_id > 0 ORDER BY id',
            [$this->lastOrderId]
        );
    }

    /** The till went on to the quantity for this item: the number as typed, its price with VAT, and no item lookup. */
    private function assertAtQuantity(array $page, string $varenr, string $what): void
    {
        $this->assertSame([], self::sqlErrors($page), "$what runs no broken SQL");
        $this->assertStringNotContainsString("name='vareopslag'", $page['html'], "$what does not open the item lookup");
        $fields = self::form($page)['fields'];
        $this->assertSame($varenr, ifset($fields, 'varenr_ny'), "$what shows the item number as typed");
        $this->assertArrayHasKey('antal_ny', $fields, "$what goes on to the quantity");
        $this->assertSame('50,00', ifset($fields, 'pris_old'), "$what shows the price with VAT");
    }

    /** Enter in the quantity field: the line is saved. */
    private function confirmQuantity(array $page): array
    {
        $form = self::form($page);
        $form['fields']['antal_ny'] = '1';
        return $this->till($form['query'], $form['fields']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('itemNumbers')]
    public function test_a_typed_item_number_goes_on_to_the_quantity_and_sells_one_line(string $varenr, string $barcode): void
    {
        $item = $this->item($varenr, $barcode);
        $typed = $barcode !== '' ? $barcode : $varenr;

        $first = $this->till('id=0&kasse=1', ['varenr_ny' => $typed, 'fokus' => 'varenr_ny']);
        $this->assertAtQuantity($first, $typed, 'Enter after the item number');

        $saved = $this->confirmQuantity($first);
        $this->assertSame([], self::sqlErrors($saved), 'Enter after the quantity runs no broken SQL');
        $this->assertSame([['vare_id' => (string)$item['id'], 'varenr' => $varenr, 'antal' => '1', 'pris' => '40']],
            $this->lines(), 'one line of the item at 40,00 kr. ex VAT');
    }

    /** A scanner that sends the number and the quantity in one go: the number reaches the till's own lookups and opret_ordrelinje(). */
    #[\PHPUnit\Framework\Attributes\DataProvider('itemNumbers')]
    public function test_an_item_number_sent_with_its_quantity_sells_one_line(string $varenr, string $barcode): void
    {
        $item = $this->item($varenr, $barcode);
        $typed = $barcode !== '' ? $barcode : $varenr;
        // The quantity form of a plain item, with this number in it: the fields the browser sends with both filled in.
        $plain = $this->item('SST1175FORM' . count($this->items));
        $form = self::form($this->till('id=0&kasse=1', ['varenr_ny' => $plain['varenr'], 'fokus' => 'varenr_ny']));
        $form['fields']['varenr_ny'] = $typed;
        $form['fields']['antal_ny'] = '1';

        $saved = $this->till($form['query'], $form['fields']);
        $this->assertSame([], self::sqlErrors($saved), 'number and quantity together run no broken SQL');
        $this->assertSame([['vare_id' => (string)$item['id'], 'varenr' => $varenr, 'antal' => '1', 'pris' => '40']],
            $this->lines(), 'one line of the item at 40,00 kr. ex VAT');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('itemNumbers')]
    public function test_an_item_picked_in_the_item_lookup_sells_one_line(string $varenr, string $barcode): void
    {
        $item = $this->item($varenr, $barcode);

        $picked = $this->till('vare_id=' . $item['id']);
        $this->assertAtQuantity($picked, $varenr, 'picking the item in the lookup');

        $saved = $this->confirmQuantity($picked);
        $this->assertSame([], self::sqlErrors($saved), 'Enter after the quantity runs no broken SQL');
        $this->assertSame([['vare_id' => (string)$item['id'], 'varenr' => $varenr, 'antal' => '1', 'pris' => '40']],
            $this->lines(), 'one line of the item at 40,00 kr. ex VAT');
    }

    /**
     * The side menu drawn with a typed item number: the button's link is one JavaScript string,
     * and the item number comes back from its query as typed.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('itemNumbers')]
    public function test_the_side_menu_link_carries_the_typed_item_number(string $varenr, string $barcode): void
    {
        $this->item($varenr, $barcode);
        $typed = $barcode !== '' ? $barcode : $varenr;

        $page = $this->till('id=0&kasse=1', ['varenr_ny' => $typed, 'fokus' => 'varenr_ny']);
        $this->assertSame([], self::sqlErrors($page), 'the side menu runs no broken SQL');
        $this->assertSame(1, preg_match('/<span onclick = "location\.href = \'([^\'"]*sidemenu=92[^\'"]*)\'">/', $page['html'], $m),
            'the menu button\'s handler is one quoted JavaScript string');
        parse_str((string)parse_url(html_entity_decode($m[1], ENT_QUOTES), PHP_URL_QUERY), $query);
        $this->assertSame($typed, ifset($query, 'varenr_ny'), 'the link carries the item number as typed');
    }

    /** A letter and five digits at length 12 is still read as a barcode: a12345XYZXYZ sells the item 1012345XYZXYZ. */
    public function test_a_letter_barcode_is_still_read_as_its_number(): void
    {
        $item = $this->item('1012345XYZXYZ');

        $first = $this->till('id=0&kasse=1', ['varenr_ny' => 'a12345XYZXYZ', 'fokus' => 'varenr_ny']);
        $this->assertAtQuantity($first, '1012345XYZXYZ', 'Enter after the letter barcode');

        $saved = $this->confirmQuantity($first);
        $this->assertSame([], self::sqlErrors($saved), 'Enter after the quantity runs no broken SQL');
        $this->assertSame([['vare_id' => (string)$item['id'], 'varenr' => '1012345XYZXYZ', 'antal' => '1', 'pris' => '40']],
            $this->lines(), 'one line of the item the barcode stands for');
    }

    /**
     * An item sold at 0,00 kr.: the notice «Obs, vare X sælges til kr 0,00» is one JavaScript string,
     * so an item number with an apostrophe or </script> stays text inside the alert.
     */
    public function test_the_zero_price_notice_keeps_the_item_number_as_text(): void
    {
        $varenr = "SST1175</script>'6";
        $item = $this->item($varenr, '', 0.00);

        $first = $this->till('id=0&kasse=1', ['varenr_ny' => $varenr, 'fokus' => 'varenr_ny']);
        $this->assertSame([], self::sqlErrors($first), 'Enter after the item number runs no broken SQL');
        // An item without a price: after the quantity the till asks for the price, and the cashier types 0,00.
        $askPrice = $this->confirmQuantity($first);
        $this->assertSame([], self::sqlErrors($askPrice), 'Enter after the quantity runs no broken SQL');
        $form = self::form($askPrice);
        $this->assertSame('pris_ny', ifset($form['fields'], 'fokus'), 'the till asks for the price');
        $form['fields']['pris_ny'] = '0,00';
        $saved = $this->till($form['query'], $form['fields']);
        $this->assertSame([], self::sqlErrors($saved), 'Enter after the price runs no broken SQL');
        $this->assertSame([['vare_id' => (string)$item['id'], 'varenr' => $varenr, 'antal' => '1', 'pris' => '0']],
            $this->lines(), 'one line of the item at 0,00 kr.');

        $this->assertSame(1, preg_match('/<script>alert\(("[^"<>\']*")\);<\/script>/', $saved['html'], $m),
            'the notice is one quoted JavaScript string with no < > or apostrophe in its source');
        $this->assertSame("Obs, vare $varenr sælges til kr 0,00", json_decode($m[1]), 'the notice shows the item number as stored');
        $this->assertStringNotContainsString("Obs, vare SST1175</script>", $saved['html'], 'the notice never closes the script block');
    }
}
