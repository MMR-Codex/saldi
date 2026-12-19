<?php
// tests/characterization/lager/ItemListVatPriceColumnTest.test.php
//
// SST-1182: Lager > Varer (lager/lister/vareliste.php) and Styklister (lager/lister/styklister.php)
// showed the price excl. VAT in a new column setup when «Vis priser med moms på varekort»
// (settings items/vatOnItemCard) was on, and the price incl. VAT (field momspris) when it was off.
// A missing setting counted as on there, while the item card and the settings page count it as off.
//
// Now a new or reset setup shows momspris when the setting is on and salgspris when it is off or
// missing. A stored setup keeps exactly the price columns it has (one, both or none), whatever the
// setting says, and the item list's grid id (varelst1/varelst) is the one it was before, so the
// stored setup and search are found again.
//
// The page is run in a child process (support/run_item_list_page.php); which price columns it shows
// is read from the grid's search row (name='search[<grid>][<field>]').
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261219 CL/MMR SST-1182 Created.
// 20261219 CL/MMR SST-1182 (Codex r1) An unusable stored setup (invalid JSON, blank, empty list) gets the default price.
//                 Removed and legacy price rows are covered, and the child's PHP diagnostics are checked.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class ItemListVatPriceColumnTest extends CharacterizationTestCase
{
    private const PRICE_FIELDS = ['salgspris', 'momspris'];

    /** @var int The tenant user id the page's grid stores its setup under. */
    private static int $userId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // The grid stores a setup under the session user's id (includes/online.php sets $bruger_id).
        // One visit to the bill of materials list stores a setup, and its row tells that id.
        self::rows("DELETE FROM datatables WHERE tabel_id = 'styklister'");
        $res = self::runChild('run_item_list_page.php', [CharacterizationEnv::sessionId(), 'lager/lister/styklister.php', '']);
        self::assertSame(0, $res['exit'], "styklister.php ends normally.\nstderr: {$res['stderr']}");
        $row = self::one("SELECT user_id FROM datatables WHERE tabel_id = 'styklister'");
        self::assertNotNull($row, 'the first visit stored a setup');
        self::$userId = (int)$row['user_id'];
    }

    protected function tearDown(): void
    {
        self::rows("DELETE FROM settings WHERE var_name = 'vatOnItemCard' AND var_grp = 'items'");
        self::rows("DELETE FROM datatables WHERE user_id = $1 AND tabel_id IN ('varelst', 'varelst1', 'styklister')", [self::$userId]);
    }

    /**
     * Stores the setting as the settings page does: 'on' when ticked, '' when not; null = no row.
     *
     * @param string|null $value The value to store; null leaves no row.
     * @return void
     */
    private function setVatOnItemCard(?string $value): void
    {
        self::rows("DELETE FROM settings WHERE var_name = 'vatOnItemCard' AND var_grp = 'items'");
        if ($value !== null) {
            self::rows(
                "INSERT INTO settings (var_grp, var_name, var_value, var_description, user_id)
                 VALUES ('items', 'vatOnItemCard', $1, 'chartest SST-1182', 0)",
                [$value]
            );
        }
    }

    /**
     * The grid id the page uses: the item list's id depends on the setting exactly as before
     * SST-1182 (a missing row counts as on there), the bill of materials list has a fixed id.
     *
     * @param string $page The page, from the repository root.
     * @param string|null $setting The stored vatOnItemCard value; null = no row.
     * @return string The grid id.
     */
    private static function gridId(string $page, ?string $setting): string
    {
        if ($page === 'lager/lister/styklister.php') {
            return 'styklister';
        }
        return ($setting === null || $setting === 'on') ? 'varelst1' : 'varelst';
    }

    /**
     * The PHP diagnostics in a child's stderr, without the known ones these pages already had before
     * SST-1182: includes/grid.php declares optional $searchTerms before required parameters, and on
     * live tbl_exists() in includes/db_query.php reads a row from false for a missing table (master
     * no longer does).
     *
     * @param string $stderr The child's stderr.
     * @return list<string> The remaining «PHP Warning/Notice/Deprecated/...» lines.
     */
    private static function unexpectedDiagnostics(string $stderr): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $stderr) as $line) {
            if (!preg_match('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error|Recoverable fatal error)/', $line)) {
                continue;
            }
            if (preg_match('~PHP Deprecated:  Optional parameter \$searchTerms declared before required parameter \$(offset|sort) .* in \S+/includes/grid\.php on line \d+~', $line)) {
                continue;
            }
            if (preg_match('~PHP Warning:  Trying to access array offset on false in \S+/includes/db_query\.php on line \d+~', $line)) {
                continue;
            }
            $lines[] = $line;
        }
        return $lines;
    }

    /**
     * Opens the page and returns the price fields its grid shows.
     *
     * @param string $page The page, from the repository root.
     * @param string $gridId The grid id the page uses.
     *
     * @return array{0: list<string>, 1: string} [shown price fields, html]
     */
    private function shownPriceFields(string $page, string $gridId): array
    {
        $res = self::runChild('run_item_list_page.php', [CharacterizationEnv::sessionId(), $page, '']);
        $html = $res['stdout'];
        $this->assertSame(0, $res['exit'], "$page ends normally.\nstderr: {$res['stderr']}");
        $this->assertSame([], self::unexpectedDiagnostics($res['stderr']), "$page logs no new PHP diagnostic");
        $this->assertStringContainsString("id=\"datatable-$gridId\"", $html, "$page draws grid $gridId");
        $shown = [];
        foreach (self::PRICE_FIELDS as $field) {
            if (strpos($html, "name='search[$gridId][$field]'") !== false) {
                $shown[] = $field;
            }
        }
        return [$shown, $html];
    }

    /** @return array<string, array{string, string|null, list<string>}> */
    public static function newSetups(): array
    {
        $cases = [];
        foreach (['vareliste' => 'lager/lister/vareliste.php', 'styklister' => 'lager/lister/styklister.php'] as $name => $page) {
            $cases["$name, setting on"] = [$page, 'on', ['momspris']];
            $cases["$name, setting off"] = [$page, '', ['salgspris']];
            $cases["$name, setting missing"] = [$page, null, ['salgspris']];
        }
        return $cases;
    }

    /**
     * A user without a stored setup (new, or reset with clear_grid) gets the price the item card
     * shows, and the setup stored for them holds that price column.
     *
     * @param string $page The page, from the repository root.
     * @param string|null $setting The stored vatOnItemCard value; null = no row.
     * @param list<string> $expected The price columns the page shows.
     * @return void
     */
    #[DataProvider('newSetups')]
    public function test_a_new_setup_shows_the_price_the_item_card_shows(string $page, ?string $setting, array $expected): void
    {
        $this->setVatOnItemCard($setting);
        $gridId = self::gridId($page, $setting);
        self::rows('DELETE FROM datatables WHERE user_id = $1 AND tabel_id = $2', [self::$userId, $gridId]);

        [$shown] = $this->shownPriceFields($page, $gridId);
        $this->assertSame($expected, $shown, 'price columns of a new setup');

        $stored = self::one('SELECT column_setup FROM datatables WHERE user_id = $1 AND tabel_id = $2', [self::$userId, $gridId]);
        $this->assertNotNull($stored, "the grid stored a setup under $gridId");
        $storedFields = array_column(json_decode((string)$stored['column_setup'], true), 'field');
        $this->assertSame($expected, array_values(array_intersect($storedFields, self::PRICE_FIELDS)), 'price columns in the stored setup');

        // The next visit reads the stored setup and shows the same.
        [$again] = $this->shownPriceFields($page, $gridId);
        $this->assertSame($expected, $again, 'price columns on the next visit');
    }

    /** @return array<string, array{string, string|null, list<array{field: string, width: string, align: string, visible?: bool}>, list<string>}> */
    public static function storedSetups(): array
    {
        $cases = [];
        $pages = ['vareliste' => 'lager/lister/vareliste.php', 'styklister' => 'lager/lister/styklister.php'];
        $settings = ['on' => 'on', 'off' => '', 'missing' => null];
        $row = static function (string $field, ?bool $visible): array {
            $r = ['field' => $field, 'width' => '0.5', 'align' => 'right'];
            if ($visible !== null) {
                $r['visible'] = $visible;
            }
            return $r;
        };
        $setups = [
            'only salgspris' => [[$row('salgspris', true)], ['salgspris']],
            'only momspris' => [[$row('momspris', true)], ['momspris']],
            'both' => [[$row('salgspris', true), $row('momspris', true)], ['salgspris', 'momspris']],
            'none' => [[], []],
            'both removed' => [[$row('salgspris', false), $row('momspris', false)], []],
            'legacy only salgspris' => [[$row('salgspris', null)], ['salgspris']],
        ];
        foreach ($pages as $pageName => $page) {
            foreach ($settings as $settingName => $setting) {
                foreach ($setups as $setupName => [$priceRows, $expected]) {
                    $cases["$pageName, setting $settingName, $setupName"] = [$page, $setting, $priceRows, $expected];
                }
            }
        }
        return $cases;
    }

    /**
     * A stored setup shows exactly the price columns it holds, whatever the setting says: a price
     * column missing from it is not added, a removed one (visible false) stays out. Current rows
     * carry a 'visible' flag; a legacy setup (no flags, saved before SD-685) keeps its price too.
     *
     * @param string $page The page, from the repository root.
     * @param string|null $setting The stored vatOnItemCard value; null = no row.
     * @param list<array{field: string, width: string, align: string, visible?: bool}> $priceRows The stored price rows.
     * @param list<string> $expected The price columns the page shows.
     * @return void
     */
    #[DataProvider('storedSetups')]
    public function test_a_stored_setup_keeps_exactly_its_price_columns(string $page, ?string $setting, array $priceRows, array $expected): void
    {
        $this->setVatOnItemCard($setting);
        $gridId = self::gridId($page, $setting);
        $varenr = ['field' => 'varenr', 'width' => '0.5', 'align' => 'left'];
        if ($priceRows === [] || array_key_exists('visible', $priceRows[0])) {
            $varenr['visible'] = true;
        }
        $setup = array_merge([$varenr], $priceRows);
        self::rows('DELETE FROM datatables WHERE user_id = $1 AND tabel_id = $2', [self::$userId, $gridId]);
        self::rows(
            "INSERT INTO datatables (user_id, column_setup, search_setup, filter_setup, tabel_id)
             VALUES ($1, $2, '[]', '{}', $3)",
            [self::$userId, json_encode($setup), $gridId]
        );

        [$shown] = $this->shownPriceFields($page, $gridId);
        $this->assertSame($expected, $shown, 'price columns of the stored setup');
        [$again] = $this->shownPriceFields($page, $gridId);
        $this->assertSame($expected, $again, 'price columns on the next visit');
    }

    /** @return array<string, array{string, string|null, string, list<string>}> */
    public static function unusableSetups(): array
    {
        $cases = [];
        $pages = ['vareliste' => 'lager/lister/vareliste.php', 'styklister' => 'lager/lister/styklister.php'];
        $settings = ['on' => ['on', ['momspris']], 'off' => ['', ['salgspris']], 'missing' => [null, ['salgspris']]];
        $values = ['invalid JSON' => 'invalid', 'blank' => '', 'empty list' => '[]'];
        foreach ($pages as $pageName => $page) {
            foreach ($settings as $settingName => [$setting, $expected]) {
                foreach ($values as $valueName => $value) {
                    $cases["$pageName, setting $settingName, $valueName"] = [$page, $setting, $value, $expected];
                }
            }
        }
        return $cases;
    }

    /**
     * A stored row whose column_setup lists no column (invalid JSON, blank, an empty list) is no
     * usable setup: the grid falls back to the code's visible columns, so the page shows the price
     * a new setup shows, also on the next visit. The grid stores a usable setup in place of invalid
     * JSON or a blank value, and that setup holds the same price.
     *
     * @param string $page The page, from the repository root.
     * @param string|null $setting The stored vatOnItemCard value; null = no row.
     * @param string $columnSetup The stored column_setup text.
     * @param list<string> $expected The price columns the page shows.
     * @return void
     */
    #[DataProvider('unusableSetups')]
    public function test_an_unusable_stored_setup_shows_the_default_price(string $page, ?string $setting, string $columnSetup, array $expected): void
    {
        $this->setVatOnItemCard($setting);
        $gridId = self::gridId($page, $setting);
        self::rows('DELETE FROM datatables WHERE user_id = $1 AND tabel_id = $2', [self::$userId, $gridId]);
        self::rows(
            "INSERT INTO datatables (user_id, column_setup, search_setup, filter_setup, tabel_id)
             VALUES ($1, $2, '[]', '{}', $3)",
            [self::$userId, $columnSetup, $gridId]
        );

        [$shown] = $this->shownPriceFields($page, $gridId);
        $this->assertSame($expected, $shown, 'price columns with an unusable stored setup');
        [$again] = $this->shownPriceFields($page, $gridId);
        $this->assertSame($expected, $again, 'price columns on the next visit');

        $stored = self::one('SELECT column_setup FROM datatables WHERE user_id = $1 AND tabel_id = $2', [self::$userId, $gridId]);
        $this->assertNotNull($stored, 'the row is still there');
        $decoded = json_decode((string)$stored['column_setup'], true);
        if ($columnSetup !== '[]') {
            $this->assertIsArray($decoded, 'the grid stored a usable setup in place of the unusable one');
            $storedPrices = array_values(array_intersect(array_column($decoded, 'field'), self::PRICE_FIELDS));
            $this->assertSame($expected, $storedPrices, 'price columns in the stored setup');
        }
    }
}
