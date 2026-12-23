<?php
// tests/characterization/lager/LagerstatusValueColumnsTest.test.php
//
// Regression test for SST-799: Lagerstatus showed "Kostpris" and "Salgspris"
// as 0,00 for an item that was bought and sold again, although the item card
// has both prices.
//
// The two columns are not prices: they are the item card's price times the
// stock on the report's date (the header mouse-over already says "Kostpris af
// lagerbeholdning"), so 0 in stock gives 0,00. Morten chose 21/12 to keep the
// figures, the totals and the CSV as they are, head the columns "Kostværdi"
// and "Salgsværdi", and show the unit price when the mouse is held over an
// amount.
//
// Each case seeds one stock item with made-up purchases and sales, opens the
// report in the classic and the grid layout with the item's Varenr. searched,
// and reads the column titles, the item's cells with their mouse-over, the
// "Samlet lagerværdi" line and the CSV.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261223 CL/MMR SST-799 Created.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class LagerstatusValueColumnsTest extends CharacterizationTestCase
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

    protected function tearDown(): void
    {
        if ($this->itemId) {
            self::rows('DELETE FROM batch_kob WHERE vare_id = $1', [$this->itemId]);
            self::rows('DELETE FROM batch_salg WHERE vare_id = $1', [$this->itemId]);
            self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', [$this->itemId]);
            self::rows('DELETE FROM varer WHERE id = $1', [$this->itemId]);
        }
        $this->itemId = 0;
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

    /** One stock item with made-up card prices, $bought received and $sold sold last month. */
    private function seedItem(float $kostpris, float $salgspris, int $bought, int $sold): void
    {
        $this->varenr = 'lsvc' . bin2hex(random_bytes(4));
        $item = self::$fx->item([
            'varenr' => $this->varenr,
            'beholdning' => $bought - $sold,
            'kostpris' => $kostpris,
            'salgspris' => $salgspris,
        ]);
        $this->itemId = $item['id'];
        $day = date('Y-m-d', strtotime('-1 month'));
        self::rows(
            'INSERT INTO batch_kob (kobsdate, fakturadate, vare_id, pris, antal, rest, lager) VALUES ($1, $1, $2, $3, $4, $5, 1)',
            [$day, $this->itemId, $kostpris, $bought, $bought - $sold]
        );
        if ($sold) {
            self::rows(
                'INSERT INTO batch_salg (salgsdate, fakturadate, vare_id, pris, antal, lager) VALUES ($1, $1, $2, $3, $4, 1)',
                [$day, $this->itemId, $salgspris, $sold]
            );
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

    /** The report after OK in the filter form for today, "0 lager" ticked, the item's Varenr. searched, CSV written. */
    private function report(): string
    {
        $form = [
            'lagervalg' => '0',
            'varegruppe' => '0:Alle',
            'dato' => date('d-m-Y'),
            'dateType' => 'levdate',
            'zStock' => 'on',
            'showClosed' => '',
            'varenr' => $this->varenr,
        ];
        return self::runChild('run_lagerstatus_page.php', [CharacterizationEnv::sessionId(), 'csv=1', http_build_query($form)])['stdout'];
    }

    /**
     * The report's table rows: per row the text of each td/th and its title attribute, or of the
     * span inside it when the cell itself has none (the column titles carry theirs on a span).
     *
     * @return list<list<array{text: string, title: string}>>
     */
    private static function rowsOf(string $html): array
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $rows = [];
        foreach ($doc->getElementsByTagName('tr') as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                    $title = $cell->getAttribute('title');
                    if ($title === '') {
                        $span = $cell->getElementsByTagName('span')->item(0);
                        $title = $span instanceof DOMElement ? $span->getAttribute('title') : '';
                    }
                    $cells[] = [
                        'text' => trim((string)preg_replace('/\s+/u', ' ', $cell->textContent)),
                        'title' => trim($title),
                    ];
                }
            }
            $rows[] = $cells;
        }
        return $rows;
    }

    /** The first row with all nine columns whose first cell reads $first, or starts with it when $prefix is set. */
    private static function rowStarting(string $html, string $first, bool $prefix = false): ?array
    {
        foreach (self::rowsOf($html) as $cells) {
            if (count($cells) === 9 && ($prefix ? str_starts_with($cells[0]['text'], $first) : $cells[0]['text'] === $first)) {
                return $cells;
            }
        }
        return null;
    }

    /** The "Samlet lagerværdi" line's last three cells: Købspris, Kostværdi, Salgsværdi (its first cell spans two columns). */
    private static function totals(string $html): ?array
    {
        foreach (self::rowsOf($html) as $cells) {
            $texts = array_column($cells, 'text');
            foreach ($texts as $text) {
                if (str_starts_with($text, 'Samlet lagerværdi') && count($texts) >= 4) {
                    return array_slice($texts, -3);
                }
            }
        }
        return null;
    }

    /** The CSV's header line and the item's line. */
    private function csv(): array
    {
        $this->assertFileExists(self::csvPath(), 'the report wrote its CSV');
        $lines = preg_split('/\r?\n/', (string)file_get_contents(self::csvPath()));
        $itemLine = null;
        foreach ($lines as $line) {
            if (str_starts_with($line, $this->varenr . ';')) {
                $itemLine = explode(';', $line);
            }
        }
        return [explode(';', $lines[0]), $itemLine];
    }

    /** @return array<string, array{bool, float, float, int, int, string, string}> grid layout, card prices, bought, sold, expected values */
    public static function cases(): array
    {
        return [
            'classic layout, bought and sold again' => [false, 134.0, 200.0, 1, 1, '0,00', '0,00'],
            'grid layout, bought and sold again' => [true, 134.0, 200.0, 1, 1, '0,00', '0,00'],
            'classic layout, 2 in stock' => [false, 10.0, 25.0, 3, 1, '20,00', '50,00'],
            'grid layout, 2 in stock' => [true, 10.0, 25.0, 3, 1, '20,00', '50,00'],
        ];
    }

    #[DataProvider('cases')]
    public function test_the_value_columns_are_named_values_and_show_the_unit_price(
        bool $grid, float $kostpris, float $salgspris, int $bought, int $sold, string $kostvaerdi, string $salgsvaerdi
    ): void {
        $this->seedItem($kostpris, $salgspris, $bought, $sold);
        $this->useLayout($grid ? 'S' : '');
        $html = $this->report();
        $this->assertSame($grid, str_contains($html, "id='lsGridTable'"), $grid ? 'the grid layout is used' : 'the classic layout is used');

        // The page prints the Varenr. title with one more '.', so the title row is matched on its start.
        $head = self::rowStarting($html, 'Varenr', true);
        $this->assertNotNull($head, 'the report has its column titles');
        $this->assertSame('Købspris', $head[6]['text'], 'Købspris keeps its title');
        $this->assertSame('Kostværdi', $head[7]['text'], 'the cost column is headed as a value, not a price');
        $this->assertSame('Salgsværdi', $head[8]['text'], 'the sales column is headed as a value, not a price');
        $this->assertSame('Kostpris af lagerbeholdning (fra varekort)', $head[7]['title'], 'the cost title mouse-over is unchanged');
        $this->assertSame('Salgsværdi af lagerbeholdning (fra varekort)', $head[8]['title'], 'the sales title mouse-over is unchanged');

        $row = self::rowStarting($html, $this->varenr);
        $this->assertNotNull($row, "the report has a row for {$this->varenr}");
        $this->assertSame((string)($bought - $sold), $row[5]['text'], 'Antal is the stock');
        $this->assertSame($kostvaerdi, $row[7]['text'], 'Kostværdi is the card cost price times the stock, as before');
        $this->assertSame($salgsvaerdi, $row[8]['text'], 'Salgsværdi is the card sales price times the stock, as before');
        $this->assertSame('Kostpris pr. stk.: ' . number_format($kostpris, 2, ',', '.'), $row[7]['title'], 'the mouse-over gives the card cost price');
        $this->assertSame('Salgspris pr. stk.: ' . number_format($salgspris, 2, ',', '.'), $row[8]['title'], 'the mouse-over gives the card sales price');

        $totals = self::totals($html);
        $this->assertNotNull($totals, 'the report has its Samlet lagerværdi line');
        $this->assertSame([$kostvaerdi, $salgsvaerdi], array_slice($totals, 1), 'the totals are the same values');

        [$csvHead, $csvLine] = $this->csv();
        $this->assertSame(
            ['Varenr', 'Enhed', 'Beskrivelse', 'Købt', 'Solgt', 'Antal', 'Købspris', 'Kostpris', 'Salgspris'],
            $csvHead,
            'the CSV header is unchanged'
        );
        $this->assertNotNull($csvLine, "the CSV has a line for {$this->varenr}");
        $this->assertSame([$kostvaerdi, $salgsvaerdi], array_slice($csvLine, 7), 'the CSV values are unchanged');
    }
}
