<?php
// tests/characterization/lager/LagerstatusItemsWithoutHistoryTest.test.php
//
// Regression test for SST-800: Lagerstatus left out a stock item that has
// never been bought or sold, even with "0 lager" ticked.
//
// The filter form's "0 lager" box says "Medtag varer, hvor beholdningen er 0".
// An item without any batch_kob or batch_salg row has stock 0 (or NULL in
// varer.beholdning), so the query picked it up, but the row gate in the item
// loop only printed items with a purchase, a sale or stock on hand, and the
// fourth term it also tested ($handlet) was never set. The item vanished from
// the screen, the print view and the CSV. Without "0 lager" ticked the query
// leaves such an item out, which is the setting doing its job.
//
// Each case seeds one stock item with no history and opens the report without
// a text search (a Varenr./Beskrivelse search already bypassed the gate, MB-31),
// in the classic and the grid layout, and reads the item's row and CSV line.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261221 CL/MMR SST-800 Created.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class LagerstatusItemsWithoutHistoryTest extends CharacterizationTestCase
{
    /**
     * The user id online.php gives the seeded session (see LagerstatusDateTypeTest).
     */
    private const SESSION_USER = -1;

    private string $varenr = '';
    private int $itemId = 0;
    /** box3 of the session's user setting before the test: null when the test added the row, false when it did not touch it */
    private string|null|false $layoutBefore = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        CharacterizationEnv::resyncSequences(self::$tenant);
        // The report writes its CSV to temp/<db>/, which the login creates; these requests skip the login.
        if (!is_dir(dirname(self::csvPath()))) {
            mkdir(dirname(self::csvPath()), 0770, true);
        }
    }

    /** Where the report writes its CSV (lager/lagerstatus.php: ../temp/$db/lagerstatus.csv). */
    private static function csvPath(): string
    {
        return CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb() . '/lagerstatus.csv';
    }

    protected function setUp(): void
    {
        $this->varenr = 'lsnh' . bin2hex(random_bytes(4));
        $item = self::$fx->item(['varenr' => $this->varenr, 'beholdning' => 0, 'kostpris' => 10.0, 'salgspris' => 25.0]);
        $this->itemId = $item['id'];
    }

    protected function tearDown(): void
    {
        self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', [$this->itemId]);
        self::rows('DELETE FROM varer WHERE id = $1', [$this->itemId]);
        if ($this->layoutBefore === null) {
            self::rows("DELETE FROM grupper WHERE art = 'USET' AND kodenr = $1", [self::SESSION_USER]);
        } elseif ($this->layoutBefore !== false) {
            self::rows("UPDATE grupper SET box3 = $2 WHERE art = 'USET' AND kodenr = $1", [self::SESSION_USER, $this->layoutBefore]);
        }
        $this->layoutBefore = false;
        if (is_file(self::csvPath())) {
            unlink(self::csvPath());
        }
    }

    /** 'S' is the grid layout, anything else but 'T' the classic one (grupper USET, box3). */
    private function useLayout(string $menu): void
    {
        $row = self::one("SELECT box3 FROM grupper WHERE art = 'USET' AND kodenr = $1", [self::SESSION_USER]);
        if ($row === null) {
            self::rows(
                "INSERT INTO grupper (beskrivelse, art, kodenr, box1, box2, box3, box4, box5)
                 VALUES ('Usersettings', 'USET', $1, '', '', $2, '#eeeef0', '')",
                [self::SESSION_USER, $menu]
            );
        } else {
            self::rows("UPDATE grupper SET box3 = $2 WHERE art = 'USET' AND kodenr = $1", [self::SESSION_USER, $menu]);
        }
        $this->layoutBefore = $row === null ? null : (string)$row['box3'];
    }

    /**
     * The report after OK in the filter form with no text search, all on one page, CSV written.
     * $zStock is the "0 lager" box.
     */
    private function report(string $dato, bool $zStock): string
    {
        $form = [
            'lagervalg' => '0',
            'varegruppe' => '0:Alle',
            'dato' => $dato,
            'dateType' => 'levdate',
            'zStock' => $zStock ? 'on' : '',
            'showClosed' => '',
        ];
        $query = 'ls_per_page=100000&csv=1';
        return self::runChild('run_lagerstatus_page.php', [CharacterizationEnv::sessionId(), $query, http_build_query($form)])['stdout'];
    }

    /** The item's row cells, or null when the report has no row for it. */
    private function itemRow(string $html): ?array
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        foreach ($doc->getElementsByTagName('tr') as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                    $cells[] = trim((string)preg_replace('/\s+/u', ' ', $cell->textContent));
                }
            }
            if (($cells[0] ?? '') === $this->varenr && count($cells) === 9) {
                return $cells;
            }
        }
        return null;
    }

    /** The item's CSV line, or null when the CSV has none. */
    private function csvLine(): ?array
    {
        if (!is_file(self::csvPath())) {
            return null;
        }
        foreach (preg_split('/\r?\n/', (string)file_get_contents(self::csvPath())) as $line) {
            if (str_starts_with($line, $this->varenr . ';')) {
                return explode(';', $line);
            }
        }
        return null;
    }

    /** @return array<string, array{bool, bool}> grid layout, beholdning NULL (else 0) */
    public static function layoutsAndStock(): array
    {
        return [
            'classic layout, beholdning NULL' => [false, true],
            'classic layout, beholdning 0' => [false, false],
            'grid layout, beholdning NULL' => [true, true],
            'grid layout, beholdning 0' => [true, false],
        ];
    }

    #[DataProvider('layoutsAndStock')]
    public function test_an_item_without_history_is_listed_when_0_lager_is_ticked(bool $grid, bool $nullStock): void
    {
        if ($nullStock) {
            self::rows('UPDATE varer SET beholdning = NULL WHERE id = $1', [$this->itemId]);
        }
        $this->useLayout($grid ? 'S' : '');
        $html = $this->report(date('d-m-Y'), true);
        $this->assertSame($grid, str_contains($html, "id='lsGridTable'"), $grid ? 'the grid layout is used' : 'the classic layout is used');

        $row = $this->itemRow($html);
        $this->assertNotNull($row, "the report has no row for {$this->varenr}, which was never bought or sold, with 0 lager ticked");
        $this->assertSame(['0', '0', '0', '0,00', '0,00', '0,00'], array_slice($row, 3), 'Tilgang, Afgang, Antal and the three values are 0');

        $line = $this->csvLine();
        $this->assertNotNull($line, "the CSV has no line for {$this->varenr}");
        $this->assertSame(['0', '0', '0', '0,00', '0,00', '0,00'], array_slice($line, 3), 'the CSV line is 0 too');
    }

    #[DataProvider('layoutsAndStock')]
    public function test_an_item_without_history_is_left_out_when_0_lager_is_not_ticked(bool $grid, bool $nullStock): void
    {
        if ($nullStock) {
            self::rows('UPDATE varer SET beholdning = NULL WHERE id = $1', [$this->itemId]);
        }
        $this->useLayout($grid ? 'S' : '');
        $html = $this->report(date('d-m-Y'), false);
        $this->assertStringContainsString('Lagerstatus', $html, 'the report is shown');
        $this->assertNull($this->itemRow($html), 'without 0 lager an item with stock 0 is not listed');
        $this->assertNull($this->csvLine(), 'nor in the CSV');
    }

    /**
     * An earlier date ticks "0 lager" by itself (the current stock says nothing about that day), so the
     * item is listed there as well, with 0 in every column.
     */
    public function test_an_item_without_history_is_listed_on_an_earlier_date(): void
    {
        $this->useLayout('');
        $html = $this->report(date('d-m-Y', strtotime('-1 month')), false);
        $row = $this->itemRow($html);
        $this->assertNotNull($row, "the report for an earlier date has no row for {$this->varenr}");
        $this->assertSame(['0', '0', '0', '0,00', '0,00', '0,00'], array_slice($row, 3), 'every figure is 0');
    }
}
