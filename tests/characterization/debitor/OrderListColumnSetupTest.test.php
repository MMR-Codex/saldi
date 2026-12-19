<?php
// tests/characterization/debitor/OrderListColumnSetupTest.test.php
//
// Regression test for SST-1200: a stored column setup whose rows carry no usable
// 'field' (e.g. [1], [{"width":2}] or [{"field":["x"]}]) must not empty the
// customer order list. debitor/ordreliste.php reads datatables.column_setup itself
// to decide which columns are active before the grid (grid_order.php) merges it, so
// the page is opened as a whole: every view (ordrer, tilbud, faktura) shows the same
// columns as a user without a stored setup, the page ends normally, and the stored
// setup is not rewritten. Broken rows next to usable ones change nothing.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1200 Created.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class OrderListColumnSetupTest extends CharacterizationTestCase
{
    /** The user id the page runs as; the harness session may not be chartest's own id, so it is read from the page. */
    private int $userId = 0;

    /** @var list<array{id: string, box4: ?string}> The fast-invoicing rows switched off for the test. */
    private array $fastInvoicing = array();

    protected function setUp(): void
    {
        // With fast invoicing (Hurtigfakturering) on, the page turns the tilbud view into ordrer.
        $this->fastInvoicing = self::rows("SELECT id, box4 FROM grupper WHERE art = 'DIV' AND kodenr = '3' AND box4 = 'on'");
        self::rows("UPDATE grupper SET box4 = '' WHERE art = 'DIV' AND kodenr = '3' AND box4 = 'on'");
        // A first view stores the page's default setup for its user, which tells which user that is.
        self::rows("DELETE FROM datatables WHERE tabel_id LIKE 'ordrelst_%'");
        $this->openListColumns('ordrer');
        $row = self::one("SELECT user_id FROM datatables WHERE tabel_id = 'ordrelst_ordrer'");
        $this->assertNotNull($row, 'the first view stores a setup');
        $this->userId = (int)$row['user_id'];
        self::rows("DELETE FROM datatables WHERE tabel_id LIKE 'ordrelst_%'");
    }

    protected function tearDown(): void
    {
        self::rows("DELETE FROM datatables WHERE tabel_id LIKE 'ordrelst_%'");
        foreach ($this->fastInvoicing as $row) {
            self::rows('UPDATE grupper SET box4 = $1 WHERE id = $2', [$row['box4'], $row['id']]);
        }
    }

    /**
     * Every view of the order list, with the default columns the page declares for it.
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function views(): array
    {
        return array(
            'ordrer' => array('ordrer', array('ordrenr', 'ordredate', 'levdate', 'kontonr', 'firmanavn', 'ref', 'sum')),
            'tilbud' => array('tilbud', array('ordrenr', 'ordredate', 'kontonr', 'firmanavn', 'ref', 'sum')),
            'faktura' => array('faktura', array('ordrenr', 'ordredate', 'fakturanr', 'fakturadate', 'nextfakt', 'kontonr', 'firmanavn', 'ref', 'sum')),
        );
    }

    /**
     * Stored setups whose rows carry no usable field name.
     *
     * @return array<string, array{0: string}>
     */
    public static function brokenSetups(): array
    {
        return array(
            'a bare number' => array('[1]'),
            'a row with only a width' => array('[{"width":2}]'),
            'an array field' => array('[{"field":["x"]}]'),
            'a hidden array field' => array('[{"field":["x"],"visible":false}]'),
        );
    }

    /**
     * Every view combined with every broken setup.
     *
     * @return array<string, array{0: string, 1: list<string>, 2: string}>
     */
    public static function viewsAndBrokenSetups(): array
    {
        $cases = array();
        foreach (self::views() as $viewName => $view) {
            foreach (self::brokenSetups() as $setupName => $setup) {
                $cases[$viewName . ', ' . $setupName] = array($view[0], $view[1], $setup[0]);
            }
        }
        return $cases;
    }

    /**
     * Opens the order list and returns the data columns of its header row, in order.
     *
     * @param string $valg The view (ordrer, tilbud, faktura).
     * @return list<string>
     */
    private function openListColumns(string $valg): array
    {
        // runChild() fails the test on a crash, with the child's stderr (the fatal error's message).
        $res = self::runChild('run_debitor_list_page.php', [CharacterizationEnv::sessionId(), 'debitor/ordreliste.php', "valg=$valg"]);
        $this->assertSame(0, $res['exit'], "the order list ends normally.\nstderr: {$res['stderr']}");
        $this->assertStringContainsString('id="datatable-ordrelst_' . $valg . '"', $res['stdout'], 'the order grid is drawn');

        // The header row's cells carry a style; the search row below it repeats the classes without one.
        preg_match_all("/<th\\s+class='([a-z_]+)(?: sortable-td)?'\\s+style=/", $res['stdout'], $matches);
        return array_values(array_diff($matches[1], array('checkbox')));
    }

    /**
     * @param string $tabelId The grid id.
     * @return string|null The stored column setup, or null without a row.
     */
    private function storedSetup(string $tabelId): ?string
    {
        $row = self::one('SELECT column_setup FROM datatables WHERE user_id = $1 AND tabel_id = $2', [$this->userId, $tabelId]);
        return $row === null ? null : $row['column_setup'];
    }

    /**
     * @param string $valg The view.
     * @param string $setup The stored column setup.
     * @return void
     */
    private function storeSetup(string $valg, string $setup): void
    {
        self::rows(
            "INSERT INTO datatables (user_id, tabel_id, column_setup, search_setup, filter_setup) VALUES ($1, $2, $3, '{}', '{}')",
            [$this->userId, "ordrelst_$valg", $setup]
        );
    }

    #[DataProvider('views')]
    public function test_a_user_without_a_stored_setup_sees_the_default_columns(string $valg, array $defaults): void
    {
        $this->assertSame($defaults, array_values(array_intersect($this->openListColumns($valg), $defaults)));
    }

    #[DataProvider('viewsAndBrokenSetups')]
    public function test_a_setup_without_field_names_shows_the_same_columns_as_no_setup(string $valg, array $defaults, string $setup): void
    {
        $control = $this->openListColumns($valg);
        self::rows("DELETE FROM datatables WHERE user_id = $1 AND tabel_id = $2", [$this->userId, "ordrelst_$valg"]);
        $this->storeSetup($valg, $setup);

        $this->assertSame($control, $this->openListColumns($valg), 'the first view shows the defaults');
        $this->assertSame($setup, $this->storedSetup("ordrelst_$valg"), 'the load does not store an all-hidden setup');
        $this->assertSame($control, $this->openListColumns($valg), 'the next view shows them too');
        $this->assertSame($defaults, array_values(array_intersect($control, $defaults)));
    }

    #[DataProvider('views')]
    public function test_broken_rows_next_to_usable_ones_change_nothing(string $valg, array $defaults): void
    {
        $usable = array(
            array('field' => 'firmanavn', 'visible' => true),
            array('field' => 'ordrenr', 'visible' => true),
            array('field' => 'kontonr', 'visible' => false),
        );
        $this->storeSetup($valg, json_encode($usable));
        $control = $this->openListColumns($valg);
        self::rows("DELETE FROM datatables WHERE user_id = $1 AND tabel_id = $2", [$this->userId, "ordrelst_$valg"]);

        $mixed = json_encode(array_merge(array(array('field' => array('x')), 1), $usable));
        $this->storeSetup($valg, $mixed);

        $this->assertSame($control, $this->openListColumns($valg), 'the broken rows are ignored');
        $this->assertSame($mixed, $this->storedSetup("ordrelst_$valg"), 'the load does not rewrite the setup');
    }
}
