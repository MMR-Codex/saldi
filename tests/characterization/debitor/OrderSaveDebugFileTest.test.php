<?php
// tests/characterization/debitor/OrderSaveDebugFileTest.test.php
//
// SST-1246: Gem on a sales order (debitor/ordre.php) wrote three kinds of debug lines to the fixed file temp/debug_rabat.txt
// with FILE_APPEND for every line the order already had: the posted discount, the final discount and the whole
// "update ordrelinjer" statement (item number, description, quantity, price, cost, discount). The file was shared by
// all ledgers on the installation and grew without limit. The page now writes no such file, and Gem saves the line
// as before.
//
// Driven as a user drives it, through support/run_debitor_order_page.php.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1246 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class OrderSaveDebugFileTest extends CharacterizationTestCase
{
    /** @var list<int> varer.id of the items a test made */
    private array $items = [];
    /** @var list<int> adresser.id of the customers a test made */
    private array $debtors = [];
    /** ordrer.id before the test: everything above it is the test's own */
    private int $lastOrderId = 0;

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
        if ($this->debtors) {
            self::rows('DELETE FROM adresser WHERE id = ANY($1::int[])', ['{' . implode(',', $this->debtors) . '}']);
        }
        $this->items = $this->debtors = [];
    }

    /** The debug file's path: debitor/ordre.php wrote to ../temp/ from the debitor folder. */
    private static function debugFile(): string
    {
        return dirname(__DIR__, 3) . '/temp/debug_rabat.txt';
    }

    /** @return int the debug file's size in bytes, -1 when it does not exist */
    private static function debugFileSize(): int
    {
        clearstatcache(true, self::debugFile());
        return is_file(self::debugFile()) ? (int)filesize(self::debugFile()) : -1;
    }

    /**
     * debitor/ordre.php: a GET of this query, or a POST of the order form to ordre.php?id=.
     *
     * @param array<string, string> $post the form as the page drew it
     * @return string the page's HTML
     */
    private function page(string $query, array $post = []): string
    {
        $res = $this->runChildJson(
            'run_debitor_order_page.php',
            [$query, CharacterizationEnv::sessionId(), $post === [] ? '' : http_build_query($post), 'debitor/ordre.php']
        );
        $this->assertStringNotContainsString('Fatal error', (string)$res['html'], "ordre.php?$query crashed");
        return (string)$res['html'];
    }

    /** @return list<array{antal:string, rabat:string}> the order's item lines */
    private static function lines(int $orderId): array
    {
        return self::rows('SELECT antal::float8 AS antal, rabat::float8 AS rabat FROM ordrelinjer WHERE ordre_id = $1 AND posnr > 0 ORDER BY id', [$orderId]);
    }

    public function test_gem_on_an_order_with_a_line_writes_no_debug_file_and_saves_the_line(): void
    {
        $item = self::$fx->item(['varenr' => 'DBGFILE1', 'salgspris' => 40.00, 'beholdning' => 10]);
        $this->items[] = (int)$item['id'];
        $debtor = self::$fx->debtor();
        $this->debtors[] = (int)$debtor['id'];
        $orderId = (int)self::$fx->order($debtor, [], ['status' => 0])['id'];
        $before = self::debugFileSize();

        $form = PageForm::fields($this->page("id=$orderId"), 'ordre');
        $form['vare0'] = 'DBGFILE1';
        $form['dkan0'] = '2';
        $form['save'] = 'Gem';
        $added = $this->page("id=$orderId", $form);
        $this->assertSame([['antal' => '2', 'rabat' => '0']], self::lines($orderId), 'Gem adds the item as one line');

        $form = PageForm::fields($added, 'ordre');
        $this->assertArrayHasKey('raba1', $form, 'the line shows its Rabat field');
        $form['dkan1'] = '3';
        $form['raba1'] = '10';
        $form['save'] = 'Gem';
        $this->page("id=$orderId", $form);
        $this->assertSame([['antal' => '3', 'rabat' => '10']], self::lines($orderId), 'Gem saves the changed quantity and discount, as before');

        $this->assertSame($before, self::debugFileSize(), 'Gem writes nothing to temp/debug_rabat.txt (-1 = the file does not exist)');
    }
}
