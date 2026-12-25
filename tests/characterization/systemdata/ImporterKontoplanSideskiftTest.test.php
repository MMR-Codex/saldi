<?php
// tests/characterization/systemdata/ImporterKontoplanSideskiftTest.test.php
//
// Indstillinger -> Import & eksport -> Importér kontoplan (systemdata/importer_kontoplan.php), step Importér.
//
// The export of the chart of accounts (systemdata/exporter_kontoplan.php) writes every account with its type, also the
// Sideskift account (kontotype X). The import accepted only H, D, S, Z and R: the Sideskift line was shown red and left
// out, and as the import first deletes the year's chart, a re-import of an exported chart lost its Sideskift account.
//
// Pins: a file with a Sideskift account imports it with type X next to the other accounts; with two Sideskift lines
// only the first one is imported (Kontokort allows one per year), the rest of the file is imported as before; a red
// X line (a bad Moms code, an account number used twice) does not keep a later valid X line out.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1292 Created.
// 20261225 CL/MMR SST-1292 Codex round 1: a rejected X line does not take the place of a valid one; no @ on the cleanup.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class ImporterKontoplanSideskiftTest extends CharacterizationTestCase
{
	/**
	 * Post Importér with $lines as the uploaded file, in the columns the export writes.
	 *
	 * @param list<string> $lines tab-separated lines, without the heading
	 * @return array<int, array{kontonr:string, beskrivelse:string, kontotype:string}> the year's chart after the import, by account number
	 */
	private static function import(array $lines): array
	{
		self::post('import', $lines);
		$year = self::one("SELECT kodenr FROM grupper WHERE art = 'RA' ORDER BY box2 DESC, box1 DESC LIMIT 1");
		$chart = [];
		foreach (self::rows('SELECT kontonr, beskrivelse, kontotype FROM kontoplan WHERE regnskabsaar = $1 ORDER BY kontonr', [(int)$year['kodenr']]) as $row) {
			$chart[(int)$row['kontonr']] = $row;
		}
		return $chart;
	}

	/**
	 * Post Vis with $lines as the uploaded file.
	 *
	 * @param list<string> $lines tab-separated lines, without the heading
	 * @return array<string, string> the colour Vis gives each line's account number ('#e00000' is a red line)
	 */
	private static function preview(array $lines): array
	{
		$page = self::post('vis', $lines);
		preg_match_all('#<span style="color: (\#[0-9a-f]{6});">(\d+)&nbsp;</span>#', $page, $m, PREG_SET_ORDER);
		$colours = [];
		foreach ($m as $hit) {
			$colours[$hit[2]][] = $hit[1];
		}
		return array_map(static fn(array $c): string => implode(',', $c), $colours);
	}

	/**
	 * Post the button $button ('vis' or 'import') with $lines as the uploaded file; returns the page (from stderr, SALDI_CHAR_DEBUG).
	 *
	 * @param list<string> $lines
	 */
	private static function post(string $button, array $lines): string
	{
		// The page reads the file uploaded earlier from temp/<database>_<user>.csv (the test session's user is chartest)
		$path = CharacterizationEnv::repoRoot() . '/temp/' . CharacterizationEnv::testDb() . '_chartest.csv';
		$file = "kontonr\tbeskrivelse\tkontotype\tmomskode\tfra_konto\r\n" . implode("\r\n", $lines) . "\r\n";
		self::assertNotFalse(file_put_contents($path, $file));
		try {
			$post = [$button => $button === 'import' ? 'Importér' : 'Vis', 'file_charset' => 'UTF-8', 'splitter' => 'Tabulator', 'feltantal' => '4',
				'feltnavn' => ['Kontonr', 'Beskrivelse', 'Kontotype', 'Moms', 'Fra_kto']];
			$debug = getenv('SALDI_CHAR_DEBUG');
			putenv('SALDI_CHAR_DEBUG=1'); // the runner writes the page to stderr
			try {
				$res = self::runChild('run_account_delete_page.php', ['systemdata/importer_kontoplan.php', '', http_build_query($post), CharacterizationEnv::sessionId()]);
			} finally {
				putenv($debug === false ? 'SALDI_CHAR_DEBUG' : 'SALDI_CHAR_DEBUG=' . $debug);
			}
			self::assertSame(0, $res['exit'], $res['stderr']);
		} finally {
			if (is_file($path)) {
				self::assertTrue(unlink($path), 'the test file is removed');
			}
		}
		return $res['stderr'];
	}

	public function test_a_sideskift_account_is_imported(): void
	{
		$chart = self::import([
			"1000\tResultatopgørelse\tH\t\t0",
			"1010\tSalg\tD\t\t0",
			"1990\tResultat i alt\tZ\t\t1000",
			"5000\tSideskift\tX\t\t0",
			"5010\tBank\tD\t\t0",
		]);

		self::assertSame([1000, 1010, 1990, 5000, 5010], array_keys($chart), 'every line is imported');
		self::assertSame('X', $chart[5000]['kontotype'], 'the Sideskift account keeps its type');
		self::assertSame('Sideskift', $chart[5000]['beskrivelse']);
		self::assertSame(['H', 'D', 'Z', 'D'], [$chart[1000]['kontotype'], $chart[1010]['kontotype'], $chart[1990]['kontotype'], $chart[5010]['kontotype']]);
	}

	public function test_only_one_sideskift_account_is_imported(): void
	{
		$chart = self::import([
			"1010\tSalg\tD\t\t0",
			"5000\tSideskift\tX\t\t0",
			"5010\tBank\tD\t\t0",
			"6000\tSideskift igen\tX\t\t0",
		]);

		self::assertSame([1010, 5000, 5010], array_keys($chart), 'the second Sideskift line is left out, the rest is imported');
		self::assertSame('X', $chart[5000]['kontotype']);
	}

	public function test_a_rejected_sideskift_line_does_not_keep_a_valid_one_out(): void
	{
		$lines = [
			"1010\tSalg\tD\t\t0",
			"4000\tForkert moms\tX\tS\t0",
			"1010\tSamme nummer\tX\t\t0",
			"6000\tSideskift\tX\t\t0",
		];
		self::assertSame(['1010' => '#000000,#e00000', '4000' => '#e00000', '6000' => '#000000'], array_intersect_key(self::preview($lines), ['1010' => 1, '4000' => 1, '6000' => 1]), 'Vis: the two rejected lines are red, the valid Sideskift line is not');

		$chart = self::import([
			"1010\tSalg\tD\t\t0",
			"4000\tForkert moms\tX\tS\t0",
			"1010\tSamme nummer\tX\t\t0",
			"6000\tSideskift\tX\t\t0",
		]);

		self::assertSame([1010, 6000], array_keys($chart), 'the X line with a bad Moms code and the one with a used account number are left out');
		self::assertSame('X', $chart[6000]['kontotype'], 'the valid Sideskift line is imported');
		self::assertSame('D', $chart[1010]['kontotype']);
	}
}
