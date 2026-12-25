<?php
// tests/characterization/finans/ImporterJournalEmptyFirstCellTest.test.php
//
// Kassekladde > Importér (finans/importer.php): a file whose line starts with an empty cell, through Vis and Flyt, as
// the browser posts them. Vis reads the uploaded file and writes it tab-separated to temp/ (the file Flyt reads).
//
// A line that started with a separator lost that empty first cell in Vis: the next cell became the first column, so
// the line moved one column left, its amount landed in no amount column, and Vis did not show it and Flyt did not
// import it, without a message. With a tab file the empty first cell was also trimmed away. Vis and Flyt trimmed the
// prepared tab-separated line too, which took a tab that starts it.
//
// Pins: with a semicolon file and a tab file, a line with an empty first cell is shown by Vis and imported by Flyt
// with every cell in its own column; a quoted cell right after the empty one loses its quotes, as further on in a line; lines with a
// filled first cell are imported as before.
//
// History:
// 20261225 CL/MMR SST-1293 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class ImporterJournalEmptyFirstCellTest extends CharacterizationTestCase
{
	private const COLS = ['fakturanr', 'dato', 'beskrivelse', 'debet(konto)', 'kredit(konto)', 'beløb'];

	/**
	 * Vis, then Flyt, with $file as the uploaded file.
	 *
	 * @return array{shown: string, lines: list<array<string, ?string>>} the page Vis shows, and the journal's lines after Flyt
	 */
	private static function import(string $file, string $splitter): array
	{
		$kladdeId = CharacterizationEnv::nextId(self::$tenant, 'kladdeliste');
		CharacterizationEnv::rows(self::$tenant, "INSERT INTO kladdeliste (id, kladdedate, bogfort, kladdenote, oprettet_af) VALUES ($1, CURRENT_DATE, '', 'chartest', 'chartest')", [$kladdeId]);
		$name = 'chartest_import_' . getmypid() . '_' . $kladdeId . '.csv';
		$path = CharacterizationEnv::repoRoot() . '/temp/' . $name;
		self::assertNotFalse(file_put_contents($path, $file));
		$post = ['submit' => 'Vis', 'kladde_id' => $kladdeId, 'filnavn' => '../temp/' . $name, 'splitter' => $splitter,
			'feltantal' => count(self::COLS) - 1, 'bilag' => '1', 'datoformat' => 'dd-mm-yyyy', 'fileCharSet' => 'UTF-8', 'feltnavn' => self::COLS];
		$debug = getenv('SALDI_CHAR_DEBUG');
		try {
			putenv('SALDI_CHAR_DEBUG=1'); // the runner writes the page to stderr: what Vis shows
			try {
				$vis = self::runChild('run_account_delete_page.php', ['finans/importer.php', '', http_build_query($post), CharacterizationEnv::sessionId()]);
			} finally {
				putenv($debug === false ? 'SALDI_CHAR_DEBUG' : 'SALDI_CHAR_DEBUG=' . $debug);
			}
			self::assertSame(0, $vis['exit'], $vis['stderr']);
			$post['submit'] = 'Flyt';
			$flyt = self::runChild('run_account_delete_page.php', ['finans/importer.php', '', http_build_query($post), CharacterizationEnv::sessionId()]);
			self::assertSame(0, $flyt['exit'], $flyt['stderr']);
		} finally {
			foreach ([$path, $path . '2'] as $left) {
				if (is_file($left)) {
					unlink($left);
				}
			}
		}
		return [
			'shown' => $vis['stderr'],
			'lines' => self::rows('SELECT faktura, beskrivelse, debet, kredit, amount FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]),
		];
	}

	private static function day(int $d): string
	{
		return sprintf('%02d-03-%d', $d, (int)date('Y'));
	}

	/** @param array{shown: string, lines: list<array<string, ?string>>} $result */
	private function assertBothLines(array $result, string $second): void
	{
		// Flyt first: what the journal gets
		self::assertSame(['F-1', 'med fakturanr', '1010', '1020', '100.000'], array_values($result['lines'][0] ?? []), 'Flyt imports the first line');
		self::assertSame(['', $second, '1010', '1020', '50.000'], array_values($result['lines'][1] ?? []), 'Flyt imports the line with the empty first cell, every cell in its own column');
		self::assertCount(2, $result['lines']);
		// Vis: the line is shown with its own cells (before, it was shown a column to the left, the text as a date)
		self::assertStringContainsString('med fakturanr', $result['shown'], 'Vis shows the first line');
		self::assertStringContainsString($second, $result['shown'], 'Vis shows the text of the line with the empty first cell');
	}

	public function testASemicolonLineWithAnEmptyFirstCellIsImported(): void
	{
		$file = "F-1;" . self::day(1) . ";med fakturanr;1010;1020;100,00\n"
			. ";" . self::day(2) . ";uden fakturanr;1010;1020;50,00\n";
		$this->assertBothLines(self::import($file, 'Semikolon'), 'uden fakturanr');
	}

	public function testATabLineWithAnEmptyFirstCellIsImported(): void
	{
		$file = "F-1\t" . self::day(1) . "\tmed fakturanr\t1010\t1020\t100,00\r\n"
			. "\t" . self::day(2) . "\tuden fakturanr\t1010\t1020\t50,00\r\n";
		$this->assertBothLines(self::import($file, 'Tabulator'), 'uden fakturanr');
	}

	public function testAQuotedCellAfterTheEmptyFirstCellLosesItsQuotes(): void
	{
		$file = "F-1;" . self::day(1) . ";med fakturanr;1010;1020;100,00\n"
			. ";\"" . self::day(2) . "\";\"uden fakturanr\";1010;1020;50,00\n";
		$this->assertBothLines(self::import($file, 'Semikolon'), 'uden fakturanr');
	}
}
