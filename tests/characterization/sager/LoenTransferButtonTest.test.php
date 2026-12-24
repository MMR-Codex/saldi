<?php
// 20261221 CL/SZ SST-975 Created.
//                A saved, open wage slip opened from the list (sager/loen.php?funktion=ret_loen&id=…) shows the Overfør button when it has a case task, a date, Udført, an employee and a sum.
//                The button asked for the task number ($opg_nr), which was only set from a posted form, so it only appeared after Gem.
//                The test opens such a slip through the page (support/run_loen_page.php) and looks for the button.
//
// Requires the docker-compose stack - skips cleanly otherwise.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class LoenTransferButtonTest extends CharacterizationTestCase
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
     * An open slip of type $art on a case task, saved with a date, Udført and one employee at 7,5 hours. The
     * employee has an hourly rate (Timeløn) and a Dyrtid rate, so the page works out a sum.
     *
     * @return int The slip (loen.id).
     */
    private function savedSlip(string $art): int
    {
        $sag = $this->insert('sager', ['sagsnr' => '975001', 'firmanavn' => 'Testsag', 'status' => 'Ordre modtaget']);
        $opg = $this->insert('opgaver', ['assign_id' => $sag, 'assign_to' => 'sager', 'nr' => 3, 'beskrivelse' => 'Opgave', 'status' => 'Aktiv']);
        $ansat = $this->insert('ansatte', ['navn' => 'Medarbejder A', 'nummer' => 975001, 'startdate' => '2020-01-01', 'trainee' => '', 'loen' => 200, 'extraloen' => 30]);
        return $this->insert('loen', [
            'art' => $art, 'nummer' => 975001, 'kategori' => 0, 'loendate' => '2025-12-01',
            'sag_id' => $sag, 'sag_nr' => 975001, 'opg_id' => $opg, 'opg_nr' => 3, 'tekst' => 'Opstilling',
            'ansatte' => (string)$ansat, 'fordeling' => '100', 'timer' => '7.5', 't50pct' => '0', 't100pct' => '0', 'loen' => '200',
            'skur' => '0|0', 'mentor' => '0', 'korsel' => '0', 'datoer' => '2025-12-01',
            'oprettet' => '1764572400', 'oprettet_af' => 'test', 'afsluttet' => '', 'afsluttet_af' => '', 'godkendt' => '',
            'afvist' => '', 'afvist_af' => '', 'master_id' => 0, 'hvem' => '', 'sum' => 1500,
        ]);
    }

    /** The page for the slip, opened as from the list; the error page and fatal errors fail the test. */
    private function open(int $id): string
    {
        $res = CharacterizationEnv::runChild(
            __DIR__ . '/../support/run_loen_page.php',
            [CharacterizationEnv::sessionId(), http_build_query(['funktion' => 'ret_loen', 'id' => $id])]
        );
        $this->assertStringNotContainsString('Noget gik galt', $res['stdout'], 'the error page is not shown');
        $this->assertSame(1, preg_match('/CHARTEST_DIAGNOSTICS (\[.*\])\s*$/', $res['stderr'], $m), "the runner reports its diagnostics:\n" . substr($res['stderr'], -2000));
        $fatal = array_filter(json_decode($m[1], true), static fn($d) => str_contains($d, 'Fatal') || str_contains($d, 'Uncaught'));
        $this->assertSame([], array_values($fatal), 'the page does not stop');
        $this->assertStringContainsString('name="gem"', $res['stdout'], 'the slip form is printed');
        return $res['stdout'];
    }

    /** @return array<string, array{string}> */
    public static function slipTypes(): array
    {
        return [
            'Dyrtid (akktimer)' => ['akktimer'],
            'Timeløn (timer)' => ['timer'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('slipTypes')]
    public function testASavedSlipOpenedFromTheListShowsOverfoer(string $art): void
    {
        $html = $this->open($this->savedSlip($art));
        $this->assertStringContainsString('name="afslut"', $html, 'the Overfør button is shown without pressing Gem first');
    }
}
