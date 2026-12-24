<?php
// tests/characterization/debitor/PosItemNumberHtmlTest.test.php
//
// SST-1201: the till, debitor/pos_ordre.php, draws the typed item number back into its Varenr field
// (varescan(), debitor/func/pos_ordre_itemscan.php) as value="...". The number went in without HTML escaping,
// so an item number with a double quote (AB"1) was cut off at the quote: the field held AB, and Enter in the
// quantity field sent AB back. With an item AB as well, the till sold AB instead of AB"1.
// The number is now written into the field with htmlspecialchars(), and the browser posts it back as typed.
// htmlspecialchars() is told the page's charset: without it PHP assumes UTF-8 and returns an empty string for a
// LATIN9 number with æøå (RØD42), so on a LATIN9 installation the field came back empty and nothing was sold.
//
// find_pris() escapes the item number with db_escape_string(), which on a LATIN9 connection re-encodes text that reads as
// UTF-8. An item found by its barcode is priced by its stored number, already in the connection's encoding: stored as
// the LATIN9 bytes c3 b8 (Ãž), re-encoding made them f8 (ø), so the price lookup missed the item and the till showed no price.
// The stored number is now escaped as it is (find_pris(..., false)).
//
// Each case is driven as the till's browser drives it, through support/run_pos_ordre_page.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1201 Created.
// 20261224 CL/MMR SST-1201 Danish letters on a UTF8 and a LATIN9 installation (run_pos_ordre_page.php argv 4).
// 20261224 CL/MMR SST-1201 CodeRabbit on #1540: a LATIN9 item number whose stored bytes also read as UTF-8 gets its price when the item is found by its barcode.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';
require_once __DIR__ . '/../../../includes/std_func.php'; // ifset()

final class PosItemNumberHtmlTest extends CharacterizationTestCase
{
    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Register 1 with a cash and a card payment, as PosItemNumberQuoteTest sets it up.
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

    /**
     * Item numbers a cashier can type, the installation's charset ('' = the stack's own includes/connect.php)
     * and another item the till must not sell instead ('' = none besides the number up to a double quote).
     *
     * @return array<string, array{string, string, string}>
     */
    public static function itemNumbers(): array
    {
        return [
            'double quote'                     => ['HTM"1', '', ''],
            'double quote at the start'        => ['"HTM2', '', ''],
            'angle brackets, ampersand'        => ['HTM<3>&4', '', ''],
            'apostrophe, as SST-1175'          => ["HTM'5", '', ''],
            'plain, as before'                 => ['HTMPLAIN6', '', ''],
            'UTF8: Danish letters'             => ['RØD42', 'UTF8', 'RØD'],
            'UTF8: Danish letters, quote'      => ['BLÅ"æ7', 'UTF8', ''],
            'LATIN9: Danish letters'           => ['RØD42', 'LATIN9', 'RØD'],
            'LATIN9: Danish letters, quote'    => ['RØD"42', 'LATIN9', ''],
            'LATIN9: æ, å and an ampersand'    => ['ÆBLE&å9', 'LATIN9', ''],
            'LATIN9: plain'                    => ['HTMPLAIN8', 'LATIN9', ''],
        ];
    }

    /** @return array{id:int, varenr:string} an item with this number, 40,00 kr. ex VAT (50,00 kr. with 25 % VAT) */
    private function item(string $varenr): array
    {
        $item = self::$fx->item(['varenr' => $varenr, 'salgspris' => 40.00, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        return ['id' => (int)$item['id'], 'varenr' => $varenr];
    }

    /**
     * debitor/pos_ordre.php: a GET of this query, or a POST of the till form.
     *
     * On a LATIN9 installation ($encode) the browser posts the form in the page's charset, so the
     * fields are sent as ISO-8859-15; the page comes back as UTF-8 (run_pos_ordre_page.php).
     *
     * @param array<string, string> $post
     * @return array{html:string, warnings:list<string>}
     */
    private function till(string $query, array $post = [], string $encode = ''): array
    {
        // opret_posordre()'s one-second double-click guard (../temp/<db>/<kasse>.tid); tests are faster than a cashier.
        $guard = CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb() . '/1.tid';
        if (is_file($guard)) {
            unlink($guard);
        }
        if ($encode !== '' && $encode !== 'UTF8') {
            $post = array_map(static fn($v) => is_string($v) ? mb_convert_encoding($v, 'ISO-8859-15', 'UTF-8') : $v, $post);
        }
        $res = $this->runChildJson(
            'run_pos_ordre_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), $encode]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "pos_ordre.php?$query crashed");
        return ['html' => (string)$res['html'], 'warnings' => ifset($res, 'warnings', [])];
    }

    /** @return array{query:string, fields:array<string, string>} the till form as the browser posts it back */
    private static function form(array $page): array
    {
        preg_match("/<form name='pos_ordre' action='pos_ordre\\.php\\?([^']*)'/", $page['html'], $m);
        return ['query' => html_entity_decode(ifset($m, 1, ''), ENT_QUOTES), 'fields' => PageForm::fields($page['html'], 'pos_ordre')];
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

    #[\PHPUnit\Framework\Attributes\DataProvider('itemNumbers')]
    public function test_the_varenr_field_holds_the_typed_number_and_the_quantity_sells_it(string $varenr, string $encode, string $other): void
    {
        $item = $this->item($varenr);
        // The number up to a double quote is another item too: what a cut-off field would sell instead.
        $cut = strstr($varenr, '"', true);
        if ($cut !== false && $cut !== '') {
            $this->item($cut);
        }
        if ($other !== '' && $other !== $cut) {
            $this->item($other);
        }

        $first = $this->till('id=0&kasse=1', ['varenr_ny' => $varenr, 'fokus' => 'varenr_ny'], $encode);
        $this->assertStringNotContainsString("name='vareopslag'", $first['html'], 'Enter after the item number does not open the item lookup');
        $form = self::form($first);
        $this->assertSame($varenr, ifset($form['fields'], 'varenr_ny'), 'the Varenr field holds the item number as typed');
        $this->assertArrayHasKey('antal_ny', $form['fields'], 'the till goes on to the quantity');
        $this->assertSame(1, preg_match('/<input class="inputbox" type="text" style="[^"]*" name = "varenr_ny" value="([^"]*)">/', $first['html']),
            'the Varenr field is one well-formed input');

        $form['fields']['antal_ny'] = '1';
        $this->till($form['query'], $form['fields'], $encode);
        $this->assertSame([['vare_id' => (string)$item['id'], 'varenr' => $varenr, 'antal' => '1', 'pris' => '40']],
            $this->lines(), 'Enter in the quantity field sells one line of the typed item at 40,00 kr. ex VAT');
    }

    public function test_latin9_an_item_found_by_its_barcode_is_priced_by_its_stored_number_as_it_is(): void
    {
        // Stored on a LATIN9 ledger as the bytes 4c 41 54 c3 b8 39: the characters Ãž, and also valid UTF-8 for ø.
        $item = $this->item('LATÃž9');
        self::rows('UPDATE varer SET stregkode = $1 WHERE id = $2', ['LATBAR77', $item['id']]);
        $this->item('LATø9'); // what a re-encoded number would find instead: another item, at another price
        self::rows('UPDATE varer SET salgspris = 8 WHERE id = $1', [end($this->items)]);

        $scan = $this->till('id=0&kasse=1', ['varenr_ny' => 'LATBAR77', 'fokus' => 'varenr_ny'], 'LATIN9');
        $this->assertStringNotContainsString("name='vareopslag'", $scan['html'], 'the barcode finds the item');
        $form = self::form($scan);
        $this->assertSame('50,00', ifset($form['fields'], 'pris_old'), 'the till shows the item\'s own price, 40,00 kr. ex VAT');

        $form['fields']['antal_ny'] = '1';
        $this->till($form['query'], $form['fields'], 'LATIN9');
        // The line's own varenr text is written by opret_ordrelinje() (ordrefunc.php), outside this change, so only the item is compared.
        $lines = array_map(static fn(array $l): array => ['vare_id' => $l['vare_id'], 'antal' => $l['antal'], 'pris' => $l['pris']], $this->lines());
        $this->assertSame([['vare_id' => (string)$item['id'], 'antal' => '1', 'pris' => '40']],
            $lines, 'Enter in the quantity field sells one line of the item at 40,00 kr. ex VAT');
    }
}
