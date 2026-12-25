<?php
// tests/characterization/systemdata/PosMenuExportImportTest.test.php
//
// Eksportér and Importér POS-menuer (Indstillinger > Kasse > POS-menuer): a menu set exported with
// systemdata/exporter_posmenu.php and imported again with the import that systemdata/importer_posmenu.php
// runs (includes/posmenu_import.php) is the menu set that was exported: the menus' placement (kode H/B,
// which the till uses to find its main menu and payment menu), their project (box9) and the buttons' texts.
//
// The export page runs through support/run_posmenu_page.php; the import through support/run_posmenu_import.php,
// as the page's upload cannot be made from a CLI process.
//
// SST-1298: the export wrote the place as the number 0, and the import dropped the project, put a backslash before an
// apostrophe and imported the buttons' column heading as a button of menu 0.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR Created.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class PosMenuExportImportTest extends CharacterizationTestCase
{
    private const MENU_COLUMNS = 'kode, kodenr, box1, box2, box3, box4, box5, box6, box7, box8, box9, box10, box11, box12';
    private const BUTTON_COLUMNS = 'menu_id, row, col, beskrivelse, color, funktion, vare_id, colspan, rowspan';

    protected function setUp(): void
    {
        self::rows('DELETE FROM pos_buttons');
        self::rows("DELETE FROM grupper WHERE art = 'POSBUT'");
        // As posmenuer.php saves them: the main menu (kode H, menutype H), the payment menu shown at Afslut (kode H,
        // menutype A) and the bottom menu (kode B, menutype H), which debitor/pos_ordre.php finds by kode and menutype;
        // the main menu with a project (box9) the till puts on its sales.
        self::rows("INSERT INTO grupper (beskrivelse, art, kode, kodenr, box1, box2, box3, box4, box5, box6, box7, box8, box9, box10, box11, box12) VALUES
            ('POS menu knapper', 'POSBUT', 'H', '1', 'Hovedmenu', '5', '4', '50', '100', 'H', '', '', 'P1', '14', '5', ''),
            ('POS menu knapper', 'POSBUT', 'H', '2', 'Afslut', '3', '2', '50', '100', 'A', '', '', '', '14', '5', ''),
            ('POS menu knapper', 'POSBUT', 'B', '3', 'Bundmenu', '2', '2', '50', '100', 'H', '', '', '', '14', '5', '')");
        self::rows("INSERT INTO pos_buttons (menu_id, row, col, beskrivelse, color, funktion, vare_id, colspan, rowspan) VALUES
            (1, 1, 1, 'Mor''s kage', 'ff0000', 1, 7, 1, 1),
            (1, 1, 2, 'Kager', '00ff00', 2, 3, 1, 1),
            (2, 1, 1, 'Kontant', '0000ff', 6, 1, 1, 1)");
    }

    /** @return list<array<string, string|null>> */
    private static function menus(): array
    {
        return self::rows('SELECT ' . self::MENU_COLUMNS . " FROM grupper WHERE art = 'POSBUT' ORDER BY kodenr");
    }

    /** @return list<array<string, string|null>> */
    private static function buttons(): array
    {
        return self::rows('SELECT ' . self::BUTTON_COLUMNS . ' FROM pos_buttons ORDER BY menu_id, row, col');
    }

    /** Exports with the page and returns the path of the file it wrote. */
    private function export(): string
    {
        $temp = CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb();
        if (!is_dir($temp)) {
            mkdir($temp, 0770, true);
        }
        $res = $this->runChildJson('run_posmenu_page.php', ['systemdata/exporter_posmenu.php', '', '', CharacterizationEnv::sessionId()]);
        $files = glob($temp . '/saldi_posmenus_*.csv') ?: [];
        $this->assertCount(1, $files, 'the export wrote its file: ' . json_encode($res['warnings']));
        return $files[0];
    }

    public function testAnExportedMenuSetComesBackAsItWas(): void
    {
        $menus = self::menus();
        $buttons = self::buttons();
        $file = $this->export();
        try {
            $res = $this->runChildJson('run_posmenu_import.php', [CharacterizationEnv::testDb(), $file]);
            $this->assertTrue($res['done']);
        } finally {
            unlink($file);
        }
        $this->assertSame(
            ['menus' => $menus, 'buttons' => $buttons],
            ['menus' => self::menus(), 'buttons' => self::buttons()],
            'the menus keep their placement (H/B), project and settings, and the buttons their texts, with no other buttons'
        );
    }

    public function testTheMenuSizesAreExportedAsNumbersAndThePlaceAsItIs(): void
    {
        // The export writes columns, rows, height and width (box2-box5) as whole numbers, as before; the place stays H/B.
        self::rows("UPDATE grupper SET box2 = '05', box3 = '04', box4 = '', box5 = '0100' WHERE art = 'POSBUT' AND kodenr = '1'");
        $file = $this->export();
        try {
            $menuLines = array_values(array_filter(
                explode("\r\n", (string) file_get_contents($file)),
                static fn(string $line): bool => str_starts_with($line, "POS menu knapper\tPOSBUT\t")
            ));
            $res = $this->runChildJson('run_posmenu_import.php', [CharacterizationEnv::testDb(), $file]);
            $this->assertTrue($res['done']);
        } finally {
            unlink($file);
        }
        $this->assertSame(['H', '1', 'Hovedmenu', '5', '4', '0', '100'], array_slice(explode("\t", $menuLines[0] ?? ''), 2, 7), 'the exported line of the main menu');
        $this->assertSame(
            ['kode' => 'H', 'box2' => '5', 'box3' => '4', 'box4' => '0', 'box5' => '100'],
            self::one("SELECT kode, box2, box3, box4, box5 FROM grupper WHERE art = 'POSBUT' AND kodenr = '1'")
        );
    }
}
