<?php
// tests/characterization/systemdata/PosMenuItemButtonVatTest.test.php
//
// POS-menuer, an item button (Funktion «Varenr»): the Pris field shows the item's price with the item's own VAT rate,
// and a price typed there is saved without that rate. Before the fix the field always added 25 % (x1.25) and the save
// always took it off again (x0.8), also for a VAT-free item or an item with another rate: a VAT-free item at 100 kr.
// showed 125,00, and 120,00 typed in Pris was saved as 96.
//
// Draws and saves systemdata/posmenuer.php through support/run_posmenu_page.php, as a browser does.
//
// History:
// 20261225 CL/MMR SST-1304 Created.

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
}
