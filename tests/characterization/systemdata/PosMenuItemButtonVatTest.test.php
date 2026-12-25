<?php
// tests/characterization/systemdata/PosMenuItemButtonVatTest.test.php
//
// POS-menuer, an item button (Funktion «Varenr»): the Pris field shows the item's price with the item's own VAT rate,
// and a price typed there is saved without that rate. Before the fix the field always added 25 % (x1.25) and the save
// always took it off again (x0.8), also for a VAT-free item or an item with another rate: a VAT-free item at 100 kr.
// showed 125,00, and 120,00 typed in Pris was saved as 96.
//
// The form carries the fiscal year it showed Pris in (localPriceYear), and the save uses that year's rate, so a year
// switch in another tab between drawing and saving does not change the price (Codex review round 1).
//
// Draws and saves systemdata/posmenuer.php through support/run_posmenu_page.php, as a browser does.
//
// History:
// 20261225 CL/MMR SST-1304 Created.
// 20261225 CL/MMR SST-1304 A year switch between drawing and saving the form (review round 1).
// 20261225 CL/MMR SST-1304 A form drawn before the update (no localPriceYear, Pris always with 25 %) saved after it (review round 2).

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class PosMenuItemButtonVatTest extends CharacterizationTestCase
{
    private const MENU = 1;
    /** @var list<int> grupper ids the test added */
    private array $groupIds = [];

    protected function setUp(): void
    {
        self::rows("DELETE FROM pos_buttons WHERE menu_id = " . self::MENU);
        self::rows("DELETE FROM grupper WHERE art = 'POSBUT'");
        self::rows("INSERT INTO grupper (beskrivelse, art, kode, kodenr, box1, box2, box3, box4, box5, box6, box7, box8, box9, box10, box11, box12)
                    VALUES ('POS menu knapper', 'POSBUT', 'H', '" . self::MENU . "', 'Hovedmenu', '4', '4', '50', '100', '', '', '', '', '14', '0', '')");
    }

    protected function tearDown(): void
    {
        foreach ($this->groupIds as $id) {
            self::rows('DELETE FROM grupper WHERE id = $1', [$id]);
        }
    }

    /** @return array{html:string, alerts:list<string>, warnings:list<string>} */
    private function page(string $query, string $body): array
    {
        return $this->runChildJson('run_posmenu_page.php', ['systemdata/posmenuer.php', $query, $body, CharacterizationEnv::sessionId()]);
    }

    /** Opens the empty or existing button (col, row) and saves it with the given fields, as a browser does. */
    private function saveButton(int $col, int $row, array $changes): array
    {
        $get = $this->page('menu_id=' . self::MENU . "&ret_col=$col&ret_row=$row", '');
        $fields = PageForm::fields($get['html'], 'posmenuer');
        $fields = array_merge($fields, $changes, ['OK' => 'OK']);
        return $this->page('', http_build_query($fields)); // the form posts to posmenuer.php without a query string
    }

    /** The Pris field of the button (col, row). */
    private function shownPrice(int $col, int $row): ?string
    {
        $get = $this->page('menu_id=' . self::MENU . "&ret_col=$col&ret_row=$row", '');
        return PageForm::fields($get['html'], 'posmenuer')['localPrice'] ?? null;
    }

    private function price(int $id): float
    {
        return (float) self::one('SELECT salgspris FROM varer WHERE id = $1', [$id])['salgspris'];
    }

    /**
     * A new item group on the given sales account, VAT-free or not, and an item at 100 kr. without VAT in it.
     *
     * @return array{id:int, varenr:string}
     */
    private function itemInGroup(int $salesAccount, bool $vatFree): array
    {
        $year = self::$fx->regnaar();
        $kodenr = (int) self::one("SELECT coalesce(max(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'VG'")['k'];
        $row = self::one("INSERT INTO grupper (beskrivelse, art, kodenr, fiscal_year, box4, box7) VALUES ('PosMenuItemButtonVatTest', 'VG', $1, $2, $3, $4) RETURNING id",
            [(string) $kodenr, $year, (string) $salesAccount, $vatFree ? 'on' : '']);
        $this->groupIds[] = (int) $row['id'];
        $item = self::$fx->item(['salgspris' => 100.00]);
        self::rows('UPDATE varer SET gruppe = $2 WHERE id = $1', [$item['id'], $kodenr]);
        return $item;
    }

    /** An item button for $item on (col, row), with the item's price set back to 100 kr. after the button is made. */
    private function button(int $col, int $row, array $item): void
    {
        $this->saveButton($col, $row, ['buttxt' => 'Vare', 'butfunc' => '1', 'butvnr' => $item['varenr']]);
        self::rows('UPDATE varer SET salgspris = 100 WHERE id = $1', [$item['id']]);
    }

    public function testAVatFreeItemShowsItsPriceWithoutVat(): void
    {
        [$salesAccount] = self::$fx->vatSalesAccountAt(25);
        $item = $this->itemInGroup($salesAccount, true);
        $this->button(1, 1, $item);
        $this->assertSame('100,00', $this->shownPrice(1, 1), 'a VAT-free item has no VAT to add');
    }

    public function testAPriceTypedForAVatFreeItemIsSavedAsTyped(): void
    {
        [$salesAccount] = self::$fx->vatSalesAccountAt(25);
        $item = $this->itemInGroup($salesAccount, true);
        $this->button(2, 1, $item);
        $this->saveButton(2, 1, ['localPrice' => '120,00']);
        $this->assertSame(120.00, $this->price($item['id']), 'a price typed for a VAT-free item is saved as typed');
    }

    public function testAnItemWithAnotherRateShowsItsPriceWithThatRate(): void
    {
        [$salesAccount] = self::$fx->vatSalesAccountAt(12);
        $item = $this->itemInGroup($salesAccount, false);
        $this->button(3, 1, $item);
        $this->assertSame('112,00', $this->shownPrice(3, 1), 'the item\'s own 12 % is added');
    }

    public function testAPriceTypedForAnItemWithAnotherRateIsSavedWithoutThatRate(): void
    {
        [$salesAccount] = self::$fx->vatSalesAccountAt(12);
        $item = $this->itemInGroup($salesAccount, false);
        $this->button(4, 1, $item);
        $this->saveButton(4, 1, ['localPrice' => '134,40']);
        $this->assertSame(120.00, $this->price($item['id']), 'the item\'s own 12 % is taken off');
    }

    public function testTheItemListFillsPrisWithTheItemsOwnRate(): void
    {
        [$salesAccount] = self::$fx->vatSalesAccountAt(25);
        $item = $this->itemInGroup($salesAccount, true);
        $html = $this->page('menu_id=' . self::MENU . '&ret_col=2&ret_row=2', '')['html'];
        $this->assertSame(1, preg_match('/<tr[^>]*onclick=\'([^\']*' . preg_quote($item['varenr'], '/') . '[^\']*)\'/s', $html, $m), 'the list has the item');
        $this->assertMatchesRegularExpression('/localPrice"\)\[0\]\.value="100,00"/', $m[1], 'the list fills Pris for a VAT-free item without VAT');
    }

    public function testAnItemWith25PercentShowsAndSavesAsBefore(): void
    {
        [$salesAccount] = self::$fx->vatSalesAccountAt(25);
        $item = $this->itemInGroup($salesAccount, false);
        $this->button(1, 2, $item);
        $this->assertSame('125,00', $this->shownPrice(1, 2));
        $this->saveButton(1, 2, ['localPrice' => '150,00']);
        $this->assertSame(120.00, $this->price($item['id']));
    }

    /**
     * A second fiscal year after the one in use, and an item group on a 25 % sales account that is VAT-free in that
     * year; an item at 100 kr. in it on button (col, row).
     *
     * @return array{0:int, 1:array{id:int, varenr:string}} the other year and the item
     */
    private function itemWhoseRateChangesWithTheYear(int $col, int $row): array
    {
        $year = self::$fx->regnaar();
        $other = $year + 1;
        $ra = self::one(
            "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, box4, box5, fiscal_year)
             SELECT beskrivelse, kode, $1, art, box1, (cast(box2 AS integer) + 1)::text, box3, (cast(box4 AS integer) + 1)::text, box5, fiscal_year
             FROM grupper WHERE art = 'RA' AND kodenr = $2 RETURNING id",
            [(string) $other, (string) $year]
        );
        $this->groupIds[] = (int) $ra['id'];
        [$salesAccount] = self::$fx->vatSalesAccountAt(25);
        $kodenr = (int) self::one("SELECT coalesce(max(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'VG'")['k'];
        foreach ([$year => '', $other => 'on'] as $fiscalYear => $vatFree) {
            $g = self::one("INSERT INTO grupper (beskrivelse, art, kodenr, fiscal_year, box4, box7) VALUES ('PosMenuItemButtonVatTest', 'VG', $1, $2, $3, $4) RETURNING id",
                [(string) $kodenr, $fiscalYear, (string) $salesAccount, $vatFree]);
            $this->groupIds[] = (int) $g['id'];
        }
        $item = self::$fx->item(['salgspris' => 100.00]);
        self::rows('UPDATE varer SET gruppe = $2 WHERE id = $1', [$item['id'], $kodenr]);
        $this->button($col, $row, $item);
        return [$other, $item];
    }

    /** Runs $step with the session switched to $year, as Regnskabsår in another tab does, and switches back. */
    private function inYear(int $year, callable $step): void
    {
        $master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
        $session = [CharacterizationEnv::sessionId(), CharacterizationEnv::testDb()];
        $before = CharacterizationEnv::one($master, 'SELECT regnskabsaar FROM online WHERE session_id = $1 AND db = $2', $session)['regnskabsaar'];
        CharacterizationEnv::rows($master, 'UPDATE online SET regnskabsaar = $1 WHERE session_id = $2 AND db = $3', array_merge([(string) $year], $session));
        try {
            $step();
        } finally {
            CharacterizationEnv::rows($master, 'UPDATE online SET regnskabsaar = $1 WHERE session_id = $2 AND db = $3', array_merge([$before], $session));
            pg_close($master);
        }
    }

    /** The form of button (col, row), as the browser would post it back with OK. */
    private function form(int $col, int $row): array
    {
        $get = $this->page('menu_id=' . self::MENU . "&ret_col=$col&ret_row=$row", '');
        return PageForm::fields($get['html'], 'posmenuer') + ['OK' => 'OK'];
    }

    public function testOkWithoutAnEditAfterAYearSwitchKeepsThePrice(): void
    {
        [$other, $item] = $this->itemWhoseRateChangesWithTheYear(3, 2);
        $fields = $this->form(3, 2);
        $this->assertSame('125,00', $fields['localPrice'] ?? null, 'drawn in the year in use: 25 %');
        $this->assertSame((string) self::$fx->regnaar(), $fields['localPriceYear'] ?? null, 'the form carries the year it showed Pris in');
        $this->inYear($other, fn() => $this->page('', http_build_query($fields)));
        $this->assertSame(100.00, $this->price($item['id']), 'OK after a switch to the VAT-free year keeps the price');
    }

    public function testOkWithoutAnEditAfterASwitchBackKeepsThePrice(): void
    {
        [$other, $item] = $this->itemWhoseRateChangesWithTheYear(4, 2);
        $fields = [];
        $this->inYear($other, function () use (&$fields): void {
            $fields = $this->form(4, 2);
        });
        $this->assertSame('100,00', $fields['localPrice'] ?? null, 'drawn in the VAT-free year');
        $this->page('', http_build_query($fields));
        $this->assertSame(100.00, $this->price($item['id']), 'OK back in the year in use keeps the price');
    }

    public function testAPriceTypedBeforeAYearSwitchIsSavedWithTheShownYearsRate(): void
    {
        [$other, $item] = $this->itemWhoseRateChangesWithTheYear(1, 3);
        $fields = $this->form(1, 3);
        $fields['localPrice'] = '150,00';
        $this->inYear($other, fn() => $this->page('', http_build_query($fields)));
        $this->assertSame(120.00, $this->price($item['id']), '150,00 typed with the 25 % the form showed');
    }

    /**
     * A form drawn before the update has no localPriceYear and showed Pris with 25 % for every item; saved unchanged
     * after the update it keeps the price, also for a VAT-free item or one with 12 %.
     *
     * @return array<string, array{0: bool, 1: float}>
     */
    public static function itemsOfEachRate(): array
    {
        return ['VAT-free' => [true, 25.0], '12 %' => [false, 12.0], '25 %' => [false, 25.0]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('itemsOfEachRate')]
    public function testAnUnchangedFormDrawnBeforeTheUpdateKeepsThePrice(bool $vatFree, float $rate): void
    {
        [$salesAccount] = self::$fx->vatSalesAccountAt($rate);
        $item = $this->itemInGroup($salesAccount, $vatFree);
        $this->button(2, 3, $item);
        $fields = $this->form(2, 3);
        unset($fields['localPriceYear']); // the form as the page drew it before the update
        $fields['localPrice'] = '125,00';  // and with 25 % for every item
        $this->page('', http_build_query($fields));
        $this->assertSame(100.00, $this->price($item['id']), 'OK on the old form keeps the price');
    }

    public function testAPriceTypedInAFormDrawnBeforeTheUpdateIsSavedWithTheOld25Percent(): void
    {
        [$salesAccount] = self::$fx->vatSalesAccountAt(25);
        $item = $this->itemInGroup($salesAccount, true);
        $this->button(3, 3, $item);
        $fields = $this->form(3, 3);
        unset($fields['localPriceYear']);
        $fields['localPrice'] = '150,00';
        $this->page('', http_build_query($fields));
        $this->assertSame(120.00, $this->price($item['id']), 'the old form showed 25 %, so 150,00 typed there is saved as before');
    }
}
