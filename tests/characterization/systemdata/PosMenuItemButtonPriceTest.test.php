<?php
// tests/characterization/systemdata/PosMenuItemButtonPriceTest.test.php
//
// SST-1296: saving an item button in POS-menuer (systemdata/posmenuer.php, Indstillinger > Kasse > POS-menuer) changed
// the item's sales price. The page wrote its Pris field back to the item on every save of a Varenr button, also when the
// field was not on the form (a new button: price 0) and when the button had been given another item (the new item got
// the old item's price), and its Til-/fravalg list cleared a follow-up item. The Pris field shows the price with 25 %
// VAT and is saved without it, as before.
//
// Each case draws the button's form with a GET, fills it in as a browser does and posts it (support/run_posmenu_page.php).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// The button's item is looked up once per save, escaped (an item number with an apostrophe), for both the item's fields
// and the button; an item number no open item has (mistyped, or the item is closed) leaves the buttons and the items as
// they are, with a message, also when Byt med or Kopier fra is filled in. The item list (Vælg) fills Pris with VAT like the field itself.
//
// History:
// 20261225 CL/MMR Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class PosMenuItemButtonPriceTest extends CharacterizationTestCase
{
    private const MENU = 1;

    protected function setUp(): void
    {
        self::rows("DELETE FROM pos_buttons WHERE menu_id = " . self::MENU);
        self::rows("DELETE FROM grupper WHERE art = 'POSBUT'");
        self::rows("INSERT INTO grupper (beskrivelse, art, kode, kodenr, box1, box2, box3, box4, box5, box6, box7, box8, box9, box10, box11, box12)
                    VALUES ('POS menu knapper', 'POSBUT', 'H', '" . self::MENU . "', 'Hovedmenu', '4', '4', '50', '100', '', '', '', '', '14', '0', '')");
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

    private function price(int $id): float
    {
        return (float) self::one('SELECT salgspris FROM varer WHERE id = $1', [$id])['salgspris'];
    }

    public function testNewItemButtonKeepsThePrice(): void
    {
        $item = self::$fx->item(['salgspris' => 100.00]);
        $res = $this->saveButton(1, 1, ['buttxt' => 'Kage', 'butfunc' => '1', 'butvnr' => $item['varenr']]);
        $button = self::one('SELECT funktion, vare_id FROM pos_buttons WHERE menu_id = $1 AND col = 1 AND row = 1', [self::MENU]);
        $this->assertSame((string) $item['id'], (string) ($button['vare_id'] ?? ''), 'the button is saved: ' . json_encode($res['alerts']));
        $this->assertSame(100.00, $this->price($item['id']), 'saving a new item button keeps the item\'s sales price');
    }

    public function testResavingAnItemButtonKeepsThePrice(): void
    {
        $item = self::$fx->item(['salgspris' => 100.00]);
        $this->saveButton(2, 1, ['buttxt' => 'Kage', 'butfunc' => '1', 'butvnr' => $item['varenr']]);
        self::rows('UPDATE varer SET salgspris = 100 WHERE id = $1', [$item['id']]);
        $res = $this->saveButton(2, 1, []); // OK again without touching anything
        $this->assertSame(100.00, $this->price($item['id']), 'OK on an unchanged item button keeps the price: ' . json_encode($res['warnings']));
    }

    public function testChangingTheItemOfAButtonKeepsBothPrices(): void
    {
        $a = self::$fx->item(['salgspris' => 100.00]);
        $b = self::$fx->item(['salgspris' => 40.00]);
        $this->saveButton(3, 1, ['buttxt' => 'A', 'butfunc' => '1', 'butvnr' => $a['varenr']]);
        self::rows('UPDATE varer SET salgspris = 100 WHERE id = $1', [$a['id']]);
        $this->saveButton(3, 1, ['buttxt' => 'B', 'butvnr' => $b['varenr']]);
        $this->assertSame(100.00, $this->price($a['id']));
        $this->assertSame(40.00, $this->price($b['id']), 'the new item keeps its own price');
    }

    public function testChoosingVarenrFirstThenTheItemKeepsThePrice(): void
    {
        // The Funktion list posts the form when it changes: the button is saved as an item button without an item,
        // and the form comes back with the Pris field; then the clerk types the item number and presses OK.
        $item = self::$fx->item(['salgspris' => 100.00]);
        $this->saveButton(4, 1, ['butfunc' => '1', 'butvnr' => '']);
        $res = $this->saveButton(4, 1, ['buttxt' => 'Kage', 'butvnr' => $item['varenr']]);
        $this->assertSame((string) $item['id'], (string) (self::one('SELECT vare_id FROM pos_buttons WHERE menu_id = $1 AND col = 4 AND row = 1', [self::MENU])['vare_id'] ?? ''), json_encode($res['alerts']));
        $this->assertSame(100.00, $this->price($item['id']));
    }

    public function testAPriceTypedOnAnItemButtonIsSavedOnTheItem(): void
    {
        // The Pris field shows the price with 25 % VAT; a price typed there is saved without it, as before.
        $item = self::$fx->item(['salgspris' => 100.00]);
        $this->saveButton(1, 2, ['buttxt' => 'Kage', 'butfunc' => '1', 'butvnr' => $item['varenr']]);
        self::rows('UPDATE varer SET salgspris = 100 WHERE id = $1', [$item['id']]);
        $get = $this->page('menu_id=' . self::MENU . '&ret_col=1&ret_row=2', '');
        $this->assertSame('125,00', PageForm::fields($get['html'], 'posmenuer')['localPrice'] ?? null, 'the field shows the price with VAT');
        $this->saveButton(1, 2, ['localPrice' => '150,00']);
        $this->assertSame(120.00, $this->price($item['id']));
    }

    public function testAFollowUpItemIsKeptAndAFollowUpMenuCanBeChosen(): void
    {
        $item = self::$fx->item(['salgspris' => 100.00]);
        $other = self::$fx->item(['salgspris' => 10.00]);
        $this->saveButton(2, 2, ['buttxt' => 'Kage', 'butfunc' => '1', 'butvnr' => $item['varenr']]);
        // A follow-up item set on the item card (a positive id) is not one of the list's menus.
        self::rows('UPDATE varer SET salgspris = 100, folgevare = $2 WHERE id = $1', [$item['id'], $other['id']]);
        $this->saveButton(2, 2, []);
        $this->assertSame((string) $other['id'], (string) self::one('SELECT folgevare FROM varer WHERE id = $1', [$item['id']])['folgevare'], 'OK keeps the follow-up item');
        // A follow-up menu chosen in the list is saved as before (a negative menu number), and "-- Ingen valgt --" clears it.
        self::rows("INSERT INTO grupper (beskrivelse, art, kode, kodenr, box1, box2, box3, box4, box5, box6) VALUES ('POS menu knapper', 'POSBUT', 'B', '7', 'Tilvalg', '2', '2', '50', '100', '')");
        $this->saveButton(2, 2, ['folgevarer' => '-7']);
        $this->assertSame('-7', (string) self::one('SELECT folgevare FROM varer WHERE id = $1', [$item['id']])['folgevare']);
        $this->saveButton(2, 2, ['folgevarer' => '-']);
        $this->assertSame('0', (string) self::one('SELECT folgevare FROM varer WHERE id = $1', [$item['id']])['folgevare']);
        $this->assertSame(100.00, $this->price($item['id']), 'the price is untouched');
    }

    /** @return array{vare_id:string, funktion:string}|null the button's row */
    private function button(int $col, int $row): ?array
    {
        return self::one('SELECT vare_id, funktion FROM pos_buttons WHERE menu_id = $1 AND col = $2 AND row = $3', [self::MENU, $col, $row]);
    }

    public function testAnItemNumberWithAnApostropheKeepsItsButtonAndTakesATypedPrice(): void
    {
        $item = self::$fx->item(['varenr' => "O'Neil " . uniqid(), 'salgspris' => 100.00]);
        $res = $this->saveButton(3, 2, ['buttxt' => 'Neil', 'butfunc' => '1', 'butvnr' => $item['varenr']]);
        $this->assertSame(['vare_id' => (string) $item['id'], 'funktion' => '1'], $this->button(3, 2), 'the button holds the item: ' . json_encode($res['warnings']));
        $this->assertSame(100.00, $this->price($item['id']));
        $res = $this->saveButton(3, 2, ['localPrice' => '150,00']);
        $this->assertSame(['vare_id' => (string) $item['id'], 'funktion' => '1'], $this->button(3, 2), 'the button still holds the item: ' . json_encode($res['warnings']));
        $this->assertSame(120.00, $this->price($item['id']), 'the typed price is saved on the item');
        $this->assertStringNotContainsString('Uforudset h', $res['html'], 'no database error box');
    }

    public function testAClosedItemIsNotChanged(): void
    {
        $item = self::$fx->item(['salgspris' => 100.00]);
        $this->saveButton(4, 2, ['buttxt' => 'Kage', 'butfunc' => '1', 'butvnr' => $item['varenr']]);
        self::rows("UPDATE varer SET salgspris = 100, folgevare = -7, lukket = 'on' WHERE id = $1", [$item['id']]);
        $res = $this->saveButton(4, 2, ['butvnr' => $item['varenr'], 'localPrice' => '0,00', 'folgevarer' => '-']);
        $row = self::one('SELECT salgspris, folgevare FROM varer WHERE id = $1', [$item['id']]);
        $this->assertSame(['salgspris' => 100.0, 'folgevare' => '-7'], ['salgspris' => (float) $row['salgspris'], 'folgevare' => (string) $row['folgevare']]);
        $this->assertSame(['vare_id' => (string) $item['id'], 'funktion' => '1'], $this->button(4, 2), 'the button keeps its item');
        $this->assertContains("Varenummer {$item['varenr']} findes ikke eller er udgået. Knappen er ikke ændret.", $res['alerts']);
    }

    public function testTheItemListFillsPrisWithVatAndWorksOnANewButton(): void
    {
        $item = self::$fx->item(['salgspris' => 100.00, 'beskrivelse' => 'Listevare ' . uniqid()]);
        $html = $this->page('menu_id=' . self::MENU . '&ret_col=1&ret_row=3', '')['html'];
        $this->assertSame(1, preg_match('/<tr[^>]*onclick=\'([^\']*' . preg_quote($item['varenr'], '/') . '[^\']*)\'/s', $html, $m), 'the list has the item');
        $this->assertStringContainsString('if (document.getElementsByName("localPrice")[0]) document.getElementsByName("localPrice")[0].value="125,00"', $m[1], 'Pris is filled with VAT, and only when the field is there (a new button has none)');
    }

    public function testAMistypedItemNumberLeavesTheButtonAndTheItems(): void
    {
        $item = self::$fx->item(['varenr' => 'AbC' . uniqid(), 'salgspris' => 100.00]);
        $other = self::$fx->item(['varenr' => "O'Neil " . uniqid(), 'salgspris' => 40.00]);
        $this->saveButton(1, 4, ['buttxt' => 'Kage', 'butfunc' => '1', 'butvnr' => $item['varenr']]);
        self::rows('UPDATE varer SET salgspris = 100, folgevare = -7 WHERE id = $1', [$item['id']]);
        $before = self::one('SELECT id, beskrivelse, funktion, vare_id FROM pos_buttons WHERE menu_id = $1 AND col = 1 AND row = 4', [self::MENU]);
        $typo = substr($other['varenr'], 0, -1); // "O'Nei...": no item has it
        $res = $this->saveButton(1, 4, ['butvnr' => $typo]);
        $this->assertSame($before, self::one('SELECT id, beskrivelse, funktion, vare_id FROM pos_buttons WHERE menu_id = $1 AND col = 1 AND row = 4', [self::MENU]), 'the button is unchanged');
        $this->assertContains("Varenummer $typo findes ikke eller er udgået. Knappen er ikke ændret.", $res['alerts'], 'the message names the number as typed');
        $this->assertSame(100.00, $this->price($item['id']));
        $this->assertSame('-7', (string) self::one('SELECT folgevare FROM varer WHERE id = $1', [$item['id']])['folgevare']);
        $this->assertSame(40.00, $this->price($other['id']));
        $this->assertSame([], array_values(array_filter($res['warnings'], static fn(string $w): bool => str_contains($w, 'posmenuer.php') && str_contains($w, 'offset on false'))), 'no read of a missing item');
        $this->assertStringNotContainsString('Uforudset h', $res['html'], 'no database error box');
    }

    /** @return list<array<string, string|null>> every button of the menu, by place */
    private function buttons(): array
    {
        return self::rows('SELECT id, row, col, beskrivelse, funktion, vare_id, color FROM pos_buttons WHERE menu_id = $1 ORDER BY row, col', [self::MENU]);
    }

    /** @return array<int, array{0:float, 1:string}> price and follow-up per item id */
    private function items(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $r = self::one('SELECT salgspris, folgevare FROM varer WHERE id = $1', [$id]);
            $out[$id] = [(float) $r['salgspris'], (string) $r['folgevare']];
        }
        return $out;
    }

    /** @return list<array{0:string, 1:array<string, string>, 2:bool}> */
    public static function rejectedWithOtherActions(): array
    {
        return [
            'apostrophe, Byt med' => ["O'Nei", ['byt' => 'b5'], true],
            'plain, Byt med' => ['Gone', ['byt' => 'b5'], true],
            'apostrophe, Byt med from an empty place' => ["O'Nei", ['byt' => 'b5'], false],
            'plain, Byt med from an empty place' => ['Gone', ['byt' => 'b5'], false],
            'apostrophe, Kopier fra' => ["O'Nei", ['copyFromMenu' => (string) self::MENU, 'copyFromCol' => 'b', 'copyFromRow' => '5'], true],
            'plain, Kopier fra' => ['Gone', ['copyFromMenu' => (string) self::MENU, 'copyFromCol' => 'b', 'copyFromRow' => '5'], true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedWithOtherActions')]
    public function testAnItemNumberNoItemHasWritesNoButtonAlsoWithBytOrKopier(string $number, array $action, bool $occupied): void
    {
        $a = self::$fx->item(['salgspris' => 100.00]);
        $b = self::$fx->item(['salgspris' => 40.00]);
        $this->saveButton(2, 5, ['buttxt' => 'B', 'butfunc' => '1', 'butvnr' => $b['varenr']]);
        if ($occupied) {
            $this->saveButton(1, 5, ['buttxt' => 'A', 'butfunc' => '1', 'butvnr' => $a['varenr']]);
            $fields = ['butvnr' => $number];
        } else {
            $fields = ['buttxt' => 'A', 'butfunc' => '1', 'butvnr' => $number];
        }
        self::rows('UPDATE varer SET salgspris = 100, folgevare = -7 WHERE id = $1', [$a['id']]);
        $buttons = $this->buttons();
        $items = $this->items([$a['id'], $b['id']]);
        $res = $this->saveButton(1, 5, $fields + $action);
        $this->assertSame($buttons, $this->buttons(), 'no button written, swapped or copied');
        $this->assertSame($items, $this->items([$a['id'], $b['id']]));
        $this->assertContains("Varenummer $number findes ikke eller er udgået. Knappen er ikke ændret.", $res['alerts']);
        $this->assertSame([], array_values(array_filter($res['warnings'], static fn(string $w): bool => str_contains($w, 'posmenuer.php')
            && str_contains($w, '$but_id'))), 'no swap attempted (the empty place drawn afterwards has its own legacy warnings)');
        $this->assertStringNotContainsString('Uforudset h', $res['html'], 'no database error box');
    }
}
