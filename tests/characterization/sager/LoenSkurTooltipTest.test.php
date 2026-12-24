<?php
// 20261221 CL/SZ SST-977 Created.
//                The S(L) and S(H) column headers on a wage slip (sager/loenIncludes/retLoen.php) have a tooltip with the shed rate, e.g. «Skur - lav sats (57,50)».
//                The closing parenthesis was missing.
//                The test opens a Timeløn slip through the page (support/run_loen_page.php) and reads both tooltips.
//
// Requires the docker-compose stack - skips cleanly otherwise.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class LoenSkurTooltipTest extends CharacterizationTestCase
{
    /** ids of the rows this test made, per table, removed in tearDown() */
    private array $made = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        CharacterizationEnv::resyncSequences(self::$tenant);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->made) as [$table, $id]) {
            self::rows("DELETE FROM $table WHERE id = $1", [$id]);
        }
        $this->made = [];
    }

    /** Insert a row and remember it for tearDown(); returns its id. */
    private function insert(string $table, array $values): int
    {
        $cols = array_keys($values);
        $marks = array_map(static fn($i) => '$' . ($i + 1), array_keys($cols));
        $row = self::one(
            "INSERT INTO $table (" . implode(',', $cols) . ') VALUES (' . implode(',', $marks) . ') RETURNING id',
            array_values($values)
        );
        $this->made[] = [$table, (int)$row['id']];
        return (int)$row['id'];
    }

    public function testTheShedColumnTooltipsCloseTheirParenthesis(): void
    {
        $sag = $this->insert('sager', ['sagsnr' => '977001', 'firmanavn' => 'Testsag', 'status' => 'Ordre modtaget']);
        $id = $this->insert('loen', [
            'art' => 'timer', 'nummer' => 977001, 'kategori' => 0, 'loendate' => '2025-12-01', 'sag_id' => $sag, 'sag_nr' => 977001,
            'opg_id' => 0, 'opg_nr' => 0, 'tekst' => 'Opstilling', 'ansatte' => '', 'fordeling' => '', 'timer' => '', 't50pct' => '',
            't100pct' => '', 'loen' => '', 'skur' => '', 'mentor' => '', 'korsel' => '', 'datoer' => '', 'oprettet' => '1764572400',
            'oprettet_af' => 'test', 'afsluttet' => '', 'afsluttet_af' => '', 'godkendt' => '', 'afvist' => '', 'afvist_af' => '',
            'master_id' => 0, 'hvem' => '', 'sum' => 0,
        ]);

        $res = CharacterizationEnv::runChild(
            __DIR__ . '/../support/run_loen_page.php',
            [CharacterizationEnv::sessionId(), http_build_query(['funktion' => 'ret_loen', 'id' => $id])]
        );
        $html = $res['stdout'];
        $this->assertStringNotContainsString('Noget gik galt', $html, 'the error page is not shown');
        $this->assertStringContainsString('>S(L)</th>', $html, 'the slip shows the shed columns');

        $this->assertSame(1, preg_match("#<th width='36' title='([^']*)'>S\\(L\\)</th>#", $html, $low), 'the S(L) header has a tooltip');
        $this->assertMatchesRegularExpression('/^Skur - lav sats \([^()]*\)$/', $low[1], 'the S(L) tooltip closes its parenthesis');
        $this->assertSame(1, preg_match("#<th width='36' title='([^']*)'>S\\(H\\)</th>#", $html, $high), 'the S(H) header has a tooltip');
        $this->assertMatchesRegularExpression('/^Skur - høj sats \([^()]*\)$/', $high[1], 'the S(H) tooltip closes its parenthesis');
    }
}
