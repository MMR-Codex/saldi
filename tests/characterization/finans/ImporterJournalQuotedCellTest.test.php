<?php
// tests/characterization/finans/ImporterJournalQuotedCellTest.test.php
//
// Kassekladde > Importér (finans/importer.php): a cell in quotes that holds the separator, e.g. «"Husleje, marts"» in
// a comma file or «"1.250,00"» as the amount, stays one cell, also when it follows a cell without quotes, through Vis
// and Flyt as the browser posts them.
//
// Vis's line reader skipped the opening quote after a separator without marking the cell as quoted, so a separator
// inside it split the cell: the line got a column too many, the text was cut and the later cells moved one column
// right (the amount landed in the date column), and the line was not imported or was imported with wrong values,
// without a message. Quoted cells at the start of a line or after another quoted cell were read right.
//
// History:
// 20261225 CL/MMR SST-1310 Created.
// 20261225 CL/MMR SST-1310 Codex round 1: spaces after a closing quote, doubled quotes, a padded line among plain ones.
// 20261225 CL/MMR SST-1310 Codex round 2: text in quotes keeps its quotes, a single quote, an empty quoted cell, spaces before an opening quote, an unclosed quote.
// 20261225 CL/MMR SST-1310 Codex round 3: a lone quote in a quoted cell, an unclosed quote after an empty first cell, the saved column count.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class ImporterJournalQuotedCellTest extends CharacterizationTestCase
{
	private const COLS = ['fakturanr', 'beskrivelse', 'debet(konto)', 'kredit(konto)', 'beløb', 'dato'];

	/**
	 * Vis, then Flyt, with $file as the uploaded file.
	 *
	 * @return array{shown: string, lines: list<array<string, ?string>>, visCols: ?string} the page Vis shows, the journal's lines after Flyt,
	 *         and the last column index Vis found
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
			// the last column index Vis found in the file, which its form posts on to Flyt and saves with the column choice
			$visCols = preg_match('/name="feltantal" value=(\d+)>/', $vis['stderr'], $m) ? $m[1] : null;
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
			'lines' => self::rows('SELECT faktura, beskrivelse, debet, kredit, amount, transdate FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]),
			'visCols' => $visCols,
		];
	}

	/** @return array<string, array{string, string, list<string>}> file line, separator, stored faktura/beskrivelse/debet/kredit/amount/transdate */
	public static function quotedLines(): array
	{
		$y = (int)date('Y');
		return [
			'comma file, quoted text with a comma after a plain cell' =>
				["F-1,\"Husleje, marts\",1010,1020,125,02-03-$y", 'Komma', ['F-1', 'Husleje, marts', '1010', '1020', '125.000', "$y-03-02"]],
			'comma file, quoted amount with a decimal comma after a plain cell' =>
				["F-2,Husleje april,1010,1020,\"1.250,50\",02-04-$y", 'Komma', ['F-2', 'Husleje april', '1010', '1020', '1250.500', "$y-04-02"]],
			'semicolon file, quoted text with a semicolon after a plain cell' =>
				["F-3;\"Varer; diverse\";1010;1020;50;02-03-$y", 'Semikolon', ['F-3', 'Varer; diverse', '1010', '1020', '50.000', "$y-03-02"]],
			'two quoted cells with separators in a row after a plain cell' =>
				["F-4,\"a, b\",\"1010\",1020,\"7,50\",02-03-$y", 'Komma', ['F-4', 'a, b', '1010', '1020', '7.500', "$y-03-02"]],
			'quoted cell with a separator at the start of the line (read right before too)' =>
				["\"F-5, x\",Tekst,1010,1020,10,02-03-$y", 'Komma', ['F-5, x', 'Tekst', '1010', '1020', '10.000', "$y-03-02"]],
			'quoted cell without a separator after a plain cell (read right before too)' =>
				["F-6;\"Tekst\";1010;1020;20;02-03-$y", 'Semikolon', ['F-6', 'Tekst', '1010', '1020', '20.000', "$y-03-02"]],
			'quoted cell with spaces between the closing quote and the separator' =>
				["F-7,\"Tekst\" ,1010,1020,125,02-03-$y", 'Komma', ['F-7', 'Tekst', '1010', '1020', '125.000', "$y-03-02"]],
			'doubled quotes right before a separator inside a quoted cell' =>
				["F-8,\"A \"\"B\"\",1030\",1010,1020,125,02-03-$y", 'Komma', ['F-8', 'A "B",1030', '1010', '1020', '125.000', "$y-03-02"]],
			'doubled quote inside a quoted cell' =>
				["F-9;\"5\"\" rør\";1010;1020;20;02-03-$y", 'Semikolon', ['F-9', '5" rør', '1010', '1020', '20.000', "$y-03-02"]],
			'a quoted first cell that is text in quotes keeps its quotes' =>
				["\"\"\"F,123\"\"\",Tekst,1010,1020,125,02-03-$y", 'Komma', ['"F,123"', 'Tekst', '1010', '1020', '125.000', "$y-03-02"]],
			'a quoted cell after a quoted cell that is text in quotes keeps its quotes' =>
				["\"F\",\"\"\"Husleje, marts\"\"\",1010,1020,125,02-03-$y", 'Komma', ['F', '"Husleje, marts"', '1010', '1020', '125.000', "$y-03-02"]],
			'text in quotes after a plain cell keeps its quotes' =>
				["F-10;\"\"\"Tekst\"\"\";1010;1020;20;02-03-$y", 'Semikolon', ['F-10', '"Tekst"', '1010', '1020', '20.000', "$y-03-02"]],
			'a single quote as the text' =>
				["F-11,\"\"\"\",1010,1020,10,02-03-$y", 'Komma', ['F-11', '"', '1010', '1020', '10.000', "$y-03-02"]],
			'spaces between the separator and the opening quote' =>
				["F-13, \"x, y\",1010,1020,10,02-03-$y", 'Komma', ['F-13', 'x, y', '1010', '1020', '10.000', "$y-03-02"]],
			'a quote after a separator that is never closed is read as before' =>
				["F-14,\"Husleje,1010,1020,125,02-03-$y", 'Komma', ['F-14', 'Husleje', '1010', '1020', '125.000', "$y-03-02"]],
			'a quote after a separator followed by a lone quote in the cell is read as before' =>
				["F-15,\"Husleje,\"1010\",1020,125,02-03-$y", 'Komma', ['F-15', 'Husleje', '1010', '1020', '125.000', "$y-03-02"]],
			'a lone quote before the last cell is read as before' =>
				["F-16,\"Husleje,1010,1020,125,\"02-03-$y\"", 'Komma', ['F-16', 'Husleje', '1010', '1020', '125.000', "$y-03-02"]],
			'an unclosed quote after an empty first cell is skipped as after a plain cell' =>
				[",\"Husleje,1010,1020,125,02-03-$y", 'Komma', ['', 'Husleje', '1010', '1020', '125.000', "$y-03-02"]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('quotedLines')]
	public function testAQuotedCellWithTheSeparatorStaysOneCell(string $line, string $splitter, array $stored): void
	{
		$result = self::import($line . "\n", $splitter);
		self::assertSame([$stored], array_map('array_values', $result['lines']), 'Flyt stores every value in its own column');
		self::assertSame('5', $result['visCols'], 'Vis finds and saves the six columns');
		self::assertStringContainsString('>' . $stored[1] . '&nbsp;</td>', $result['shown'], 'Vis shows the text as one cell');
	}

	public function testAPaddedQuotedCellDoesNotTakeTheLinesAfterIt(): void
	{
		$y = (int)date('Y');
		$result = self::import("H,Test,1010,1020,100,02-03-$y\nF-7,\"Tekst\" ,1010,1020,125,02-03-$y\nG,Sidst,1010,1020,50,02-03-$y\n", 'Komma');
		self::assertSame([
			['H', 'Test', '1010', '1020', '100.000', "$y-03-02"],
			['F-7', 'Tekst', '1010', '1020', '125.000', "$y-03-02"],
			['G', 'Sidst', '1010', '1020', '50.000', "$y-03-02"],
		], array_map('array_values', $result['lines']), 'Flyt stores all three lines, each value in its own column');
	}

	public function testAnEmptyQuotedCellIsEmpty(): void
	{
		$y = (int)date('Y');
		$result = self::import("F-12,\"\",1010,1020,10,02-03-$y\n", 'Komma');
		self::assertSame([['F-12', '', '1010', '1020', '10.000', "$y-03-02"]], array_map('array_values', $result['lines']));
	}

	public function testAnUnclosedQuoteDoesNotTakeTheLinesAfterIt(): void
	{
		$y = (int)date('Y');
		$result = self::import("H,Test,1010,1020,100,02-03-$y\nF-14,\"Husleje,1010,1020,125,02-03-$y\nG,Sidst,1010,1020,50,02-03-$y\n", 'Komma');
		self::assertSame([
			['H', 'Test', '1010', '1020', '100.000', "$y-03-02"],
			['F-14', 'Husleje', '1010', '1020', '125.000', "$y-03-02"],
			['G', 'Sidst', '1010', '1020', '50.000', "$y-03-02"],
		], array_map('array_values', $result['lines']), 'Flyt stores all three lines, as before');
		self::assertSame('5', $result['visCols']);

		$result = self::import("H,Test,1010,1020,100,02-03-$y\nF-15,\"Husleje,\"1010\",1020,125,02-03-$y\nG,Sidst,1010,1020,50,02-03-$y\n", 'Komma');
		self::assertSame([
			['H', 'Test', '1010', '1020', '100.000', "$y-03-02"],
			['F-15', 'Husleje', '1010', '1020', '125.000', "$y-03-02"],
			['G', 'Sidst', '1010', '1020', '50.000', "$y-03-02"],
		], array_map('array_values', $result['lines']), 'a lone quote in the cell: all three lines, as before');
		self::assertSame('5', $result['visCols']);
	}
}
