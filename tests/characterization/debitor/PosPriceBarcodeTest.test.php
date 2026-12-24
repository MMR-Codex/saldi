<?php
// tests/characterization/debitor/PosPriceBarcodeTest.test.php
//
// SST-1202: a barcode with the price in the code (a label from a scale: 2345678 + price 05000 + check digit) scanned in
// the till, debitor/pos_ordre.php. varescan() (debitor/func/pos_ordre_itemscan.php) finds the item by its masked
// barcode (2345678XXXXXX or 231234XXXXXXX), but its later lookup of the item groups that keep stock reused $qtxt,
// so the item itself was read with "select kodenr from grupper where art = 'VG' and box8 = 'on'": a grupper row,
// not the item. With a stock group the item group was then empty («Uforudset hændelse», kodenr = '', an error mail)
// and the item's description was lost; without any stock group the till found nothing and opened the item lookup.
// The masked-barcode branch now reads the item it found. The item group lookup that followed only fed a branch that never
// ran and is gone, so an item without an item group no longer asks for kodenr = '' either; it gets the answer
// opret_ordrelinje() has always given: «... er ikke tilknyttet en varegruppe!». A closed (udgået) item says so with its
// own number. The card price (12,00) differs from the price in the code (50,00), so the price shown is the code's.
// Besides SQL errors, the price label branch and the alert raise no PHP warning of their own.
// The alert is a JavaScript string from jsString(), read in the ledger's encoding: on a LATIN9 installation the
// number and description with æøå are shown as they are, not as �.
//
// Each case is driven as the till's browser drives it, through support/run_pos_ordre_page.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1202 Created.
// 20261224 CL/MMR SST-1202 The closed-item alert with æøå on a UTF8 and a LATIN9 installation (run_pos_ordre_page.php argv 4).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';
require_once __DIR__ . '/../../../includes/std_func.php'; // ifset()

final class PosPriceBarcodeTest extends CharacterizationTestCase
{
    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;
    /** @var list<array{id:string, box8:string}> the VG groups' stock flag before a test changed it */
    private array $stockFlags = [];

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
        $this->stockFlags = self::rows("SELECT id, COALESCE(box8, '') AS box8 FROM grupper WHERE art = 'VG'");
    }

    protected function tearDown(): void
    {
        foreach ($this->stockFlags as $group) {
            self::rows('UPDATE grupper SET box8 = $1 WHERE id = $2', [$group['box8'], (int)$group['id']]);
        }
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
     * The label the cashier scans and the masked barcode on the item card; the price in both codes is 50,00.
     *
     * @return array<string, array{string, string, bool}> scanned, stregkode, whether a VG group keeps stock
     */
    public static function labels(): array
    {
        return [
            '7-digit mask, with a stock group'    => ['2345678050001', '2345678XXXXXX', true],
            '6-digit mask, with a stock group'    => ['2312341050001', '231234XXXXXXX', true],
            '7-digit mask, without a stock group' => ['2345678050001', '2345678XXXXXX', false],
            '6-digit mask, without a stock group' => ['2312341050001', '231234XXXXXXX', false],
        ];
    }

    /** @return array{id:int, varenr:string} a scale item, 12,00 kr. ex VAT on its card, with this masked barcode */
    private function item(string $barcode, bool $group = true): array
    {
        $varenr = 'SCALE' . (count($this->items) + 1);
        $item = self::$fx->item(['varenr' => $varenr, 'beskrivelse' => 'Vaegtvare ' . $varenr, 'salgspris' => 12.00, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        self::rows('UPDATE varer SET stregkode = $1 WHERE id = $2', [$barcode, (int)$item['id']]);
        if (!$group) {
            self::rows('UPDATE varer SET gruppe = NULL WHERE id = $1', [(int)$item['id']]);
        }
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

    /** The SQL errors the request ran into, as db_select()/db_modify() report them on the page. */
    private static function sqlErrors(array $page): array
    {
        $errors = array_filter($page['warnings'], static fn(string $w): bool => stripos($w, 'pg_query') !== false || stripos($w, 'syntax') !== false);
        if (preg_match_all('/(Uforudset hændelse[^<"\n]*|invalid input syntax[^<"\n]*)/i', $page['html'], $m)) {
            $errors = array_merge($errors, $m[1]);
        }
        return array_values($errors);
    }

    /**
     * The PHP warnings varescan()'s file raised in the request on what the price label branch and the closed alert read:
     * a missing group row (offset on false), a key the group lookup never selected (momsfri), the undefined $varenr.
     * (Its other warnings, e.g. the unposted antal_ny, come with every scan, plain items too.)
     *
     * @return list<string>
     */
    private static function scanWarnings(array $page): array
    {
        return array_values(array_filter($page['warnings'], static fn(string $w): bool => str_starts_with($w, 'debitor/func/pos_ordre_itemscan.php:')
            && preg_match('/on false|on null|momsfri|box7|\$varenr\b/', $w) === 1));
    }

    /** @return list<array{vare_id:string, beskrivelse:string, antal:string, pris:string}> the item lines of the test's till sales */
    private function lines(): array
    {
        return self::rows(
            'SELECT vare_id, beskrivelse, antal::float8 AS antal, pris::float8 AS pris FROM ordrelinjer
              WHERE ordre_id > $1 AND vare_id > 0 ORDER BY id',
            [$this->lastOrderId]
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('labels')]
    public function test_a_price_label_reads_its_item_and_sells_one_line_at_the_price_in_the_code(string $scanned, string $barcode, bool $stockGroup): void
    {
        $item = $this->item($barcode); // the fixture puts the item in a stock group
        if (!$stockGroup) {
            self::rows("UPDATE grupper SET box8 = '' WHERE art = 'VG'");
        }

        $scan = $this->till('id=0&kasse=1', ['varenr_ny' => $scanned, 'fokus' => 'varenr_ny']);
        $this->assertSame([], self::sqlErrors($scan), 'the scan runs no broken SQL');
        $this->assertSame([], self::scanWarnings($scan), 'the scan raises no PHP warning in varescan()');
        $this->assertStringNotContainsString("name='vareopslag'", $scan['html'], 'the scan does not open the item lookup');
        $form = self::form($scan);
        $this->assertSame('50,00', ifset($form['fields'], 'pris_old'), 'the till shows the price in the code');
        $this->assertSame('Vaegtvare ' . $item['varenr'], ifset($form['fields'], 'beskrivelse_old'), 'the till read the item: its description');

        $form['fields']['antal_ny'] = '1';
        $confirm = $this->till($form['query'], $form['fields']);
        $this->assertSame([], self::sqlErrors($confirm), 'Enter after the quantity runs no broken SQL');
        $this->assertSame([], self::scanWarnings($confirm), 'Enter after the quantity raises no PHP warning in varescan()');
        $this->assertSame([['vare_id' => (string)$item['id'], 'beskrivelse' => 'Vaegtvare ' . $item['varenr'], 'antal' => '1', 'pris' => '40']],
            $this->lines(), 'one line of the item at 50,00 kr. with VAT (40,00 ex VAT)');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('labels')]
    public function test_a_price_label_of_an_item_without_a_group_runs_no_broken_sql_and_is_refused(string $scanned, string $barcode, bool $stockGroup): void
    {
        $item = $this->item($barcode, false);
        if (!$stockGroup) {
            self::rows("UPDATE grupper SET box8 = '' WHERE art = 'VG'");
        }

        $scan = $this->till('id=0&kasse=1', ['varenr_ny' => $scanned, 'fokus' => 'varenr_ny']);
        $this->assertSame([], self::sqlErrors($scan), 'the scan runs no broken SQL');
        $this->assertSame([], self::scanWarnings($scan), 'the scan raises no PHP warning in varescan()');
        $form = self::form($scan);
        $this->assertSame('Vaegtvare ' . $item['varenr'], ifset($form['fields'], 'beskrivelse_old'), 'the till read the item: its description');

        $form['fields']['antal_ny'] = '1';
        $confirm = $this->till($form['query'], $form['fields']);
        $this->assertSame([], self::sqlErrors($confirm), 'Enter after the quantity runs no broken SQL');
        $this->assertSame([], self::scanWarnings($confirm), 'Enter after the quantity raises no PHP warning in varescan()');
        $this->assertStringContainsString('er ikke tilknyttet en varegruppe', $confirm['html'],
            'Enter after the quantity says the item has no item group, as opret_ordrelinje() does');
        $this->assertSame([], $this->lines(), 'an item without a group sells no line');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('labels')]
    public function test_a_price_label_of_a_closed_item_says_so_with_its_number_and_description(string $scanned, string $barcode, bool $stockGroup): void
    {
        $item = $this->item($barcode);
        self::rows("UPDATE varer SET lukket = '1' WHERE id = $1", [$item['id']]);
        if (!$stockGroup) {
            self::rows("UPDATE grupper SET box8 = '' WHERE art = 'VG'");
        }

        $scan = $this->till('id=0&kasse=1', ['varenr_ny' => $scanned, 'fokus' => 'varenr_ny']);
        $this->assertSame([], self::sqlErrors($scan), 'the scan runs no broken SQL');
        $this->assertSame([], self::scanWarnings($scan), 'the scan raises no PHP warning in varescan()');
        $this->assertSame(1, preg_match('/<script>alert\(("[^"]*")\);<\/script>/', $scan['html'], $m), 'the till alerts once');
        $this->assertSame($item['varenr'] . ' Vaegtvare ' . $item['varenr'] . ' er udgået!', json_decode($m[1]), 'the alert names the item number and description');
    }

    /**
     * A closed item with Danish letters and quotes in its number and description: what the cashier scans or types,
     * the item's number, its barcode ('' = none) and the installation's charset.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function closedDanishItems(): array
    {
        return [
            'LATIN9: price label'         => ['2345678050001', "QØ'1", '2345678XXXXXX', 'LATIN9'],
            'LATIN9: barcode'             => ['4567890123456', 'BÅ2', '4567890123456', 'LATIN9'],
            'LATIN9: typed item number'   => ['BØ"3', 'BØ"3', '', 'LATIN9'],
            'UTF8: price label'           => ['2345678050001', "QØ'1", '2345678XXXXXX', 'UTF8'],
            'UTF8: typed item number'     => ['BØ"3', 'BØ"3', '', 'UTF8'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('closedDanishItems')]
    public function test_a_closed_item_with_danish_letters_says_so_in_the_ledgers_encoding(string $scanned, string $varenr, string $barcode, string $encode): void
    {
        $description = 'Køb blå "æbler" & Ø\'s';
        $item = self::$fx->item(['varenr' => $varenr, 'beskrivelse' => $description, 'salgspris' => 12.00, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        self::rows("UPDATE varer SET lukket = '1', stregkode = NULLIF($1, '') WHERE id = $2", [$barcode, (int)$item['id']]);

        $scan = $this->till('id=0&kasse=1', ['varenr_ny' => $scanned, 'fokus' => 'varenr_ny'], $encode);
        $this->assertSame([], self::sqlErrors($scan), 'the scan runs no broken SQL');
        $this->assertSame(1, preg_match_all('/<script>alert\(("[^"]*")\);<\/script>/', $scan['html'], $m), 'the till alerts once');
        $this->assertSame("$varenr $description er udgået!", json_decode($m[1][0]), 'the alert names the item number and description as they are');
    }
}
