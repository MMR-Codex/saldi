<?php
// tests/characterization/debitor/PosItemTextTillTest.test.php
//
// SST-1249: the till (debitor/pos_ordre.php) driven as a cashier drives it, through support/run_pos_ordre_page.php:
// scan an item by its barcode, type the quantity and send the form the till rendered, twice; and correct a line
// (the line's link ?ret=) whose text differs from the item card and send a new quantity. The text the line gets
// comes back from the page's hidden field beskrivelse_old, which pos_ordre.php now escapes without input conversion.
// On a LATIN9 ledger the browser sends the form in the charset the page declares (ISO-8859-1), so the test does too.
// Asserts the line's text byte for byte, one line, and its quantity. Made-up items only.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1249 Created, after SST-1241's two-scan till test.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';
require_once __DIR__ . '/../../../includes/std_func.php';

final class PosItemTextTillTest extends CharacterizationTestCase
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
     * debitor/pos_ordre.php: a GET of this query, or a POST of the till form. On a LATIN9 ledger the form is sent in
     * ISO-8859-1, the charset the page declares; the page comes back as UTF-8 (run_pos_ordre_page.php).
     *
     * @param array<string, string> $post
     * @return array{html:string, warnings:list<string>}
     */
    private function till(string $query, array $post, string $encode): array
    {
        // opret_posordre()'s one-second double-click guard (../temp/<db>/<kasse>.tid); tests are faster than a cashier.
        $guard = CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb() . '/1.tid';
        if (is_file($guard)) {
            unlink($guard);
        }
        if ($encode !== 'UTF8') {
            $post = array_map(static fn($v) => is_string($v) ? mb_convert_encoding($v, 'ISO-8859-1', 'UTF-8') : $v, $post);
        }
        $res = $this->runChildJson(
            'run_pos_ordre_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), $encode]
        );
        $this->assertStringNotContainsString('Fatal error', $res['html'], "pos_ordre.php?$query crashed");
        return ['html' => (string)$res['html'], 'warnings' => $res['warnings'] ?? []];
    }

    /** @return array{query:string, fields:array<string, string>} the till form as the browser sends it back */
    private static function form(array $page): array
    {
        preg_match("/<form name='pos_ordre' action='pos_ordre\\.php\\?([^']*)'/", $page['html'], $m);
        return ['query' => html_entity_decode($m[1] ?? '', ENT_QUOTES), 'fields' => PageForm::fields($page['html'], 'pos_ordre')];
    }

    /** The SQL errors the request ran into, as db_select()/db_modify() report them on the page. */
    private static function sqlErrors(array $page): array
    {
        $errors = array_filter($page['warnings'], static fn(string $w): bool => stripos($w, 'pg_query') !== false);
        if (preg_match_all('/(Uforudset hændelse[^<"\n]*|invalid input syntax[^<"\n]*)/i', $page['html'], $m)) {
            $errors = array_merge($errors, $m[1]);
        }
        return array_values($errors);
    }

    /** @return list<array{id:string, hex:string, antal:float}> the item lines of the test's sales, text as UTF-8 hex */
    private function lines(): array
    {
        return array_map(static fn(array $r): array => ['id' => $r['id'], 'hex' => $r['hex'], 'antal' => (float)$r['antal']], self::rows(
            "SELECT id, encode(convert_to(beskrivelse, 'UTF8'), 'hex') AS hex, antal::float8 AS antal
               FROM ordrelinjer WHERE ordre_id > $1 AND vare_id > 0 ORDER BY id",
            [$this->lastOrderId]
        ));
    }

    /** An item with this text and a barcode of its own; the barcode is returned. */
    private function item(string $text): string
    {
        $item = self::$fx->item(['varenr' => 'SST1249T' . (count($this->items) + 1), 'beskrivelse' => $text, 'salgspris' => 40.00, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        $barcode = 'SST1249BAR' . (int)$item['id'];
        self::rows('UPDATE varer SET stregkode = $1 WHERE id = $2', [$barcode, (int)$item['id']]);
        return $barcode;
    }

    /** Scan the barcode, type the quantity, send; the query of the page that comes back. */
    private function scan(string $query, string $barcode, string $quantity, string $charset): string
    {
        $form = self::form($this->till($query, ['varenr_ny' => $barcode, 'fokus' => 'varenr_ny'], $charset));
        $form['fields']['antal_ny'] = $quantity;
        $page = $this->till($form['query'], $form['fields'], $charset);
        $this->assertSame([], self::sqlErrors($page), 'no SQL error');
        return self::form($page)['query'];
    }

    /** @return array<string, array{string, string}> installation charset, item text (as UTF-8 here) */
    public static function texts(): array
    {
        return [
            'LATIN9, bytes that are also valid UTF-8' => ['LATIN9', 'BrÃžd'],
            'LATIN9, Danish letters' => ['LATIN9', 'Rødt brød'],
            'LATIN9, apostrophe and euro' => ['LATIN9', "Kong's brød € 5"],
            'UTF8, Danish letters' => ['UTF8', 'Rødt brød'],
            'UTF8, apostrophe and euro' => ['UTF8', "Kong's brød € 5"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('texts')]
    public function test_two_scans_give_one_line_with_the_item_cards_text(string $charset, string $text): void
    {
        $barcode = $this->item($text);

        $query = $this->scan('id=0&kasse=1', $barcode, '1', $charset);
        $this->scan($query, $barcode, '1', $charset);

        $lines = $this->lines();
        $this->assertCount(1, $lines, 'one line after two scans');
        $this->assertEqualsWithDelta(2.0, $lines[0]['antal'], 0.0001, 'quantity 2');
        $this->assertSame(bin2hex($text), $lines[0]['hex'], 'the item card\'s text');
    }

    /** A line whose text is not the item card's (changed after it was sold): correcting its quantity keeps that text. */
    #[\PHPUnit\Framework\Attributes\DataProvider('texts')]
    public function test_a_corrected_line_keeps_its_own_text(string $charset, string $text): void
    {
        $barcode = $this->item('SST-1249 varekort');
        $query = $this->scan('id=0&kasse=1', $barcode, '1', $charset);
        $lines = $this->lines();
        $this->assertCount(1, $lines);
        self::rows('UPDATE ordrelinjer SET beskrivelse = $1 WHERE id = $2', [$text, (int)$lines[0]['id']]);
        parse_str($query, $q);
        $orderId = (int)($q['id'] ?? 0);
        $this->assertGreaterThan(0, $orderId, 'the till names its order');

        // The line's link on the till (debitor/pos_ordre_includes/showPosLines/productLines.php).
        $form = self::form($this->till("id=$orderId&ret={$lines[0]['id']}&antal=1&leveret=0", [], $charset));
        $form['fields']['antal_ny'] = '3';
        $page = $this->till($form['query'], $form['fields'], $charset);
        $this->assertSame([], self::sqlErrors($page), 'no SQL error');

        $lines = $this->lines();
        $this->assertCount(1, $lines, 'one line after the correction');
        $this->assertEqualsWithDelta(3.0, $lines[0]['antal'], 0.0001, 'the new quantity');
        $this->assertSame(bin2hex($text), $lines[0]['hex'], 'the line keeps its own text');
    }
}
