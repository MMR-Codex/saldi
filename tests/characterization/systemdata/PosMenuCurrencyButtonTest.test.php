<?php
// tests/characterization/systemdata/PosMenuCurrencyButtonTest.test.php
//
// SST-1301: a currency button (Funktion «Valutaknap») with a foreign currency could not be saved in POS-menuer
// (systemdata/posmenuer.php, Indstillinger > Kasse > POS-menuer): the page read the currency's code with
// db_fetch_array() on the query text instead of its result, a fatal error, so the button was not saved. The till's
// currency button posts its text as the currency (includes/posmenufunc.php), so the text must be the code.
//
// Each case draws the button's form with a GET, fills it in as a browser does and posts it (support/run_posmenu_page.php).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class PosMenuCurrencyButtonTest extends CharacterizationTestCase
{
    private const MENU = 1;

    protected function setUp(): void
    {
        self::rows('DELETE FROM pos_buttons WHERE menu_id = ' . self::MENU);
        self::rows("DELETE FROM grupper WHERE art IN ('POSBUT', 'VK')");
        self::rows("INSERT INTO grupper (beskrivelse, art, kode, kodenr, box1, box2, box3, box4, box5, box6, box7, box8, box9, box10, box11, box12)
                    VALUES ('POS menu knapper', 'POSBUT', 'H', '" . self::MENU . "', 'Afslut', '4', '4', '50', '100', 'A', '', '', '', '14', '0', '')");
        self::rows("INSERT INTO grupper (beskrivelse, art, kode, kodenr, box1, box2, box3) VALUES ('Euro', 'VK', '', '1', 'EUR', '', '')");
    }

    /** @return array{html:string, alerts:list<string>, warnings:list<string>} */
    private function page(string $query, string $body): array
    {
        return $this->runChildJson('run_posmenu_page.php', ['systemdata/posmenuer.php', $query, $body, CharacterizationEnv::sessionId()]);
    }

    /** Opens the button (col, row) and saves it with the given fields, as a browser does. */
    private function saveButton(int $col, int $row, array $changes): array
    {
        $get = $this->page('menu_id=' . self::MENU . "&ret_col=$col&ret_row=$row", '');
        $fields = array_merge(PageForm::fields($get['html'], 'posmenuer'), $changes, ['OK' => 'OK']);
        return $this->page('', http_build_query($fields)); // the form posts to posmenuer.php without a query string
    }

    public function testAForeignCurrencyButtonIsSavedWithTheCurrencyCodeAsItsText(): void
    {
        // Funktion «Valutaknap» posts the form; the form then lists DKK and the currencies, and OK saves the choice.
        $this->saveButton(1, 1, ['butfunc' => '8', 'butvnr' => '']);
        $this->saveButton(1, 1, ['butvnr' => '1']);
        $button = self::one('SELECT beskrivelse, funktion, vare_id FROM pos_buttons WHERE menu_id = $1 AND col = 1 AND row = 1', [self::MENU]);
        $this->assertSame(['beskrivelse' => 'EUR', 'funktion' => '8', 'vare_id' => '1'], $button);
    }

    public function testADkkButtonIsSavedAsBefore(): void
    {
        $this->saveButton(2, 1, ['buttxt' => 'DKK', 'butfunc' => '8', 'butvnr' => '0']);
        $button = self::one('SELECT beskrivelse, funktion, vare_id FROM pos_buttons WHERE menu_id = $1 AND col = 2 AND row = 1', [self::MENU]);
        $this->assertSame(['beskrivelse' => 'DKK', 'funktion' => '8', 'vare_id' => '0'], $button);
    }
}
