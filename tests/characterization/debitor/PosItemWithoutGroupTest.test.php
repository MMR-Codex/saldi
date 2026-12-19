<?php
// tests/characterization/debitor/PosItemWithoutGroupTest.test.php
//
// SST-1203: an item without an item group (varer.gruppe empty, e.g. after an import) typed or scanned in the till,
// debitor/pos_ordre.php. find_pris() (includes/ordrefunc.php) read the item group with kodenr = '': on an integer
// grupper.kodenr that is an SQL error, so the cashier got «Uforudset hændelse» and fejl@ an error mail.
// Without a group there is no group to read: the lookup is skipped, and Enter in the quantity field gets the answer
// opret_ordrelinje() has always given, «Varenr ... er ikke tilknyttet en varegruppe!», with no line.
// Items with a group sell as before. find_pris() raises no PHP warning of its own on the missing group row either.
// (A barcode with the price in the code is PosPriceBarcodeTest.)
//
// Each case is driven as the till's browser drives it, through support/run_pos_ordre_page.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1203 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';
require_once __DIR__ . '/../../../includes/std_func.php'; // ifset()

final class PosItemWithoutGroupTest extends CharacterizationTestCase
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
     * What the cashier scans, the item's barcode, the price the till shows, and the line it sells with a group.
     *
     * @return array<string, array{string, string, string, string}> typed, stregkode, shown price, line price ex VAT
     */
    public static function scans(): array
    {
        return [
            'plain item number'                  => ['GRPLESS3', '', '50,00', '40'],
            'plain barcode'                      => ['1175104', '1175104', '50,00', '40'],
        ];
    }

    /** @return array{id:int, varenr:string} an item at 40,00 kr. ex VAT; $group false empties its item group */
    private function item(string $typed, string $barcode, bool $group): array
    {
        $varenr = 'GRPLESS' . (count($this->items) + 1) . substr($typed, -3);
        if ($barcode === '') {
            $varenr = $typed;
        }
        $item = self::$fx->item(['varenr' => $varenr, 'salgspris' => 40.00, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        if ($barcode !== '') {
            self::rows('UPDATE varer SET stregkode = $1 WHERE id = $2', [$barcode, (int)$item['id']]);
        }
        if (!$group) {
            self::rows('UPDATE varer SET gruppe = NULL WHERE id = $1', [(int)$item['id']]);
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
        // opret_posordre()'s one-second double-click guard (../temp/<db>/<kasse>.tid); tests are faster than a cashier.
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

    /** @return list<string> the warnings raised inside find_pris() (its lines in includes/ordrefunc.php) in the request */
    private static function priceWarnings(array $page): array
    {
        $lines = file(CharacterizationEnv::repoRoot() . '/includes/ordrefunc.php');
        $first = $last = 0;
        foreach ($lines as $i => $line) {
            if ($first === 0 && preg_match('/^function find_pris\(/', $line)) {
                $first = $i + 1;
            } elseif ($first > 0 && preg_match('/^function /', $line)) {
                $last = $i;
                break;
            }
        }
        return array_values(array_filter($page['warnings'], static function (string $w) use ($first, $last): bool {
            return preg_match('/^includes\/ordrefunc\.php:(\d+):/', $w, $m) === 1 && (int)$m[1] >= $first && (int)$m[1] <= $last;
        }));
    }

    /** @return list<array{vare_id:string, antal:string, pris:string}> the item lines of the test's till sales */
    private function lines(): array
    {
        return self::rows(
            'SELECT vare_id, antal::float8 AS antal, pris::float8 AS pris FROM ordrelinjer
              WHERE ordre_id > $1 AND vare_id > 0 ORDER BY id',
            [$this->lastOrderId]
        );
    }

    /** Scan, then Enter with quantity 1: both pages, and the till form after the scan. */
    private function scanAndConfirm(string $typed): array
    {
        $scan = $this->till('id=0&kasse=1', ['varenr_ny' => $typed, 'fokus' => 'varenr_ny']);
        $form = self::form($scan);
        $fields = $form['fields'];
        $form['fields']['antal_ny'] = '1';
        $confirm = $this->till($form['query'], $form['fields']);
        return [$scan, $fields, $confirm];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scans')]
    public function test_an_item_without_a_group_runs_no_broken_sql_and_is_refused_with_the_group_message(string $typed, string $barcode): void
    {
        $this->item($typed, $barcode, false);

        [$scan, $fields, $confirm] = $this->scanAndConfirm($typed);
        $this->assertSame([], self::sqlErrors($scan), 'the scan runs no broken SQL');
        $this->assertSame([], self::priceWarnings($scan), 'find_pris() raises no warning on the scan');
        $this->assertArrayHasKey('antal_ny', $fields, 'the till goes on to the quantity');
        $this->assertSame([], self::sqlErrors($confirm), 'Enter after the quantity runs no broken SQL');
        $this->assertSame([], self::priceWarnings($confirm), 'find_pris() raises no warning after the quantity');
        $this->assertStringContainsString('er ikke tilknyttet en varegruppe', $confirm['html'],
            'Enter after the quantity says the item has no item group, as opret_ordrelinje() does');
        $this->assertSame([], $this->lines(), 'an item without a group sells no line');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scans')]
    public function test_an_item_with_a_group_sells_as_before(string $typed, string $barcode, string $shown, string $linePrice): void
    {
        $item = $this->item($typed, $barcode, true);

        [$scan, $fields, $confirm] = $this->scanAndConfirm($typed);
        $this->assertSame([], self::sqlErrors($scan), 'the scan runs no broken SQL');
        $this->assertSame([], self::priceWarnings($scan), 'find_pris() raises no warning on the scan');
        $this->assertSame($shown, ifset($fields, 'pris_old'), 'the till shows the price with VAT');
        $this->assertSame([], self::sqlErrors($confirm), 'Enter after the quantity runs no broken SQL');
        $this->assertSame([], self::priceWarnings($confirm), 'find_pris() raises no warning after the quantity');
        $this->assertSame([['vare_id' => (string)$item['id'], 'antal' => '1', 'pris' => $linePrice]],
            $this->lines(), 'one line of the item');
    }
}
