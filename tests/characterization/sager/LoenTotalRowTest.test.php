<?php
// 20261221 CL/SZ SST-970 Created.
//                The Sum row under the employee rows of a wage slip (sager/loenIncludes/retLoen.php) shows the total of the hour pay and of the piecework share («Akkord»).
//                The piecework total was never added up, so its cell was empty, and the two totals and the per-category sums of the piecework lines (sager/loenIncludes/visListe.php) raised undefined-variable warnings.
//                The test opens an akkordafregning with one piecework line and two employee rows through the page (support/run_loen_page.php) and reads the Sum row.
//
// Requires the docker-compose stack - skips cleanly otherwise.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class LoenTotalRowTest extends CharacterizationTestCase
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

    /**
     * An open akkordafregning on a case task with one piecework line of 10 x 100,00 and, linked to it, a
     * transferred Dyrtid slip with two employees at 8,4 hours each (the akkordafregning does not pay
     * their hours: that is the Dyrtid slip's own pay).
     *
     * @return int The akkordafregning (loen.id).
     */
    private function akkordafregning(): int
    {
        $sag = $this->insert('sager', ['sagsnr' => '970001', 'firmanavn' => 'Testsag', 'status' => 'Ordre modtaget']);
        $opg = $this->insert('opgaver', ['assign_id' => $sag, 'assign_to' => 'sager', 'nr' => 1, 'beskrivelse' => 'Opgave', 'status' => 'Aktiv']);
        $a = $this->insert('ansatte', ['navn' => 'Medarbejder A', 'nummer' => 970001, 'startdate' => '2020-01-01', 'trainee' => '']);
        $b = $this->insert('ansatte', ['navn' => 'Medarbejder B', 'nummer' => 970002, 'startdate' => '2020-01-01', 'trainee' => '']);
        $slip = [
            'kategori' => 1, 'sag_id' => $sag, 'sag_nr' => 970001, 'opg_id' => $opg, 'opg_nr' => 1, 'tekst' => 'SST-970',
            'oprettet' => '1764834000', 'oprettet_af' => 'test', 'godkendt' => '', 'afvist' => '', 'afvist_af' => '', 'hvem' => '', 'sum' => 0,
        ];
        $akk = $this->insert('loen', $slip + [
            'art' => 'akk_afr', 'nummer' => 970002, 'loendate' => '2025-12-04', 'afsluttet' => '', 'afsluttet_af' => '', 'master_id' => 0,
            'ansatte' => '', 'fordeling' => '', 'timer' => '', 't50pct' => '', 't100pct' => '', 'loen' => '', 'skur' => '', 'mentor' => '', 'korsel' => '', 'datoer' => '',
        ]);
        $this->insert('loen', $slip + [
            'art' => 'akktimer', 'nummer' => 970001, 'loendate' => '2025-12-01', 'afsluttet' => '1764834412', 'afsluttet_af' => 'test', 'master_id' => $akk,
            'ansatte' => "$a\t$b", 'fordeling' => "100\t100", 'timer' => "8.4\t8.4", 't50pct' => "0\t0", 't100pct' => "0\t0", 'loen' => "0\t0",
            'skur' => "0|0\t0|0", 'mentor' => "0\t0", 'korsel' => "0\t0", 'datoer' => '',
        ]);
        // a piecework item: vis_liste() draws only lines with an item, and adds them up per category
        $this->insert('grupper', ['art' => 'VG', 'kodenr' => '1', 'beskrivelse' => 'Facade', 'box10' => 'on']); // a piecework item group (list type 1)
        $vare = $this->insert('varer', ['varenr' => 'sst970', 'beskrivelse' => 'Akkordlinje', 'gruppe' => 1]);
        $this->insert('loen_enheder', ['loen_id' => $akk, 'vare_id' => $vare, 'varenr' => 'sst970', 'tekst' => '1|Akkordlinje', 'op' => 10, 'pris_op' => 100, 'ned' => 0, 'pris_ned' => 0]);
        return $akk;
    }

    /** The line numbers in $file (from the repo root) that contain $needle. */
    private static function linesWith(string $file, string $needle): array
    {
        $out = [];
        foreach (file(CharacterizationEnv::repoRoot() . '/' . $file) as $i => $line) {
            if (str_contains($line, $needle)) {
                $out[] = $i + 1;
            }
        }
        return $out;
    }

    public function testTheSumRowShowsThePieceworkTotalWithoutWarnings(): void
    {
        $akk = $this->akkordafregning();
        $res = CharacterizationEnv::runChild(
            __DIR__ . '/../support/run_loen_page.php',
            [CharacterizationEnv::sessionId(), http_build_query(['funktion' => 'ret_loen', 'id' => $akk])]
        );
        $html = $res['stdout'];
        $this->assertStringNotContainsString('Noget gik galt', $html, 'the error page is not shown');
        $this->assertSame(1, preg_match('/CHARTEST_DIAGNOSTICS (\[.*\])\s*$/', $res['stderr'], $m), "the runner reports its diagnostics:\n" . substr($res['stderr'], -2000));
        $diagnostics = json_decode($m[1], true);
        $this->assertSame([], array_values(array_filter($diagnostics, static fn($d) => str_contains($d, 'Fatal') || str_contains($d, 'Uncaught'))), 'the page does not stop');

        // the Sum row: Sum | hours | (empty) | hour pay | piecework share | total
        $this->assertSame(1, preg_match('#<b>Sum</b></td>(.*?)</tr>#s', $html, $row), 'the page has its Sum row');
        preg_match_all('#<b>([^<]*)</b>#', $row[1], $cells);
        $this->assertSame(['16,8', '0,00', '1.000,00', '1.000,00'], $cells[1], 'hours, hour pay, piecework share (10 x 100,00) and total');

        $own = [];
        $categoryLines = self::linesWith('sager/loenIncludes/visListe.php', '$categorySum[$l_liste[$x]]');
        foreach ($diagnostics as $d) {
            if (str_contains($d, '$aa_sum_total') || str_contains($d, '$t_sum_total')) {
                $own[] = $d;
            }
            if (preg_match('/ at visListe\.php:(\d+)$/', $d, $l) && in_array((int)$l[1], $categoryLines, true)) {
                $own[] = $d;
            }
        }
        $this->assertSame([], $own, 'no warning on the two totals or the per-category sum');
    }
}
