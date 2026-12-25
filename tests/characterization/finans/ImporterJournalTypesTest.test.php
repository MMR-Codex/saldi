<?php
// tests/characterization/finans/ImporterJournalTypesTest.test.php
//
// Kassekladde > Importér, step Flyt (finans/importer.php flyt_data()): the debit and credit types each journal line
// gets from the chosen columns. The page is posted as the browser does after Vis, with the prepared tab-separated
// file Vis leaves in temp/, in a fresh test installation.
//
// History:
// 20261225 CL/MMR SST-1281 Created: kredit(konto) sets the credit type, and types do not carry over between lines.
//                 A filled debitor or kreditor wins over the account column whatever the column order.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class ImporterJournalTypesTest extends CharacterizationTestCase
{
	/**
	 * Import $rows with the columns $cols into a new journal, the way Flyt does.
	 *
	 * @param list<string>       $cols column names as chosen on the page
	 * @param list<list<string>> $rows the file's lines, already split
	 * @return list<array{beskrivelse:string,d_type:?string,debet:?string,k_type:?string,kredit:?string}>
	 */
	private static function import(array $cols, array $rows): array
	{
		$kladdeId = CharacterizationEnv::nextId(self::$tenant, 'kladdeliste');
		CharacterizationEnv::rows(self::$tenant, "INSERT INTO kladdeliste (id, kladdedate, bogfort, kladdenote, oprettet_af) VALUES ($1, CURRENT_DATE, '', 'chartest', 'chartest')", [$kladdeId]);
		$name = 'chartest_import_' . getmypid() . '_' . $kladdeId . '.csv';
		$path = CharacterizationEnv::repoRoot() . '/temp/' . $name;
		self::assertNotFalse(file_put_contents($path, "uploaded\n"));
		self::assertNotFalse(file_put_contents($path . '2', implode("\n", array_map(static fn(array $r): string => implode("\t", $r), $rows)) . "\n"));
		$post = ['submit' => 'Flyt', 'kladde_id' => $kladdeId, 'filnavn' => '../temp/' . $name, 'splitter' => 'Tabulator',
			'feltantal' => count($cols) - 1, 'bilag' => '1', 'datoformat' => 'dd-mm-yyyy'];
		foreach ($cols as $i => $c) {
			$post["feltnavn[$i]"] = $c;
		}
		$res = CharacterizationEnv::runChild(__DIR__ . '/../support/run_account_delete_page.php', ['finans/importer.php', '', http_build_query($post), CharacterizationEnv::sessionId()]);
		self::assertSame(0, $res['exit'], $res['stderr']);
		foreach ([$path, $path . '2'] as $left) {
			if (is_file($left)) {
				unlink($left);
			}
		}
		return self::rows('SELECT beskrivelse, d_type, debet, k_type, kredit FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]);
	}

	private static function day(int $d): string
	{
		return sprintf('%02d-03-%d', $d, (int)date('Y'));
	}

	public function testADebitorBeforeTheCreditAccountStaysADebitor(): void
	{
		$lines = self::import(['dato', 'beskrivelse', 'debitor', 'kredit(konto)', 'beløb'], [[self::day(1), 'debitor first', '1001', '1010', '100,00']]);
		self::assertCount(1, $lines);
		self::assertSame(['D', '1001', 'F', '1010'], [$lines[0]['d_type'], $lines[0]['debet'], $lines[0]['k_type'], $lines[0]['kredit']]);
	}

	public function testACreditAccountAfterAKreditorLineIsAFinanceAccount(): void
	{
		$lines = self::import(['dato', 'beskrivelse', 'debet(konto)', 'kredit(konto)', 'kreditor', 'beløb'], [
			[self::day(1), 'kreditor line', '1010', '', '2001', '100,00'],
			[self::day(2), 'finance line', '1010', '1020', '', '50,00'],
		]);
		self::assertCount(2, $lines);
		self::assertSame(['F', '1010', 'K', '2001'], [$lines[0]['d_type'], $lines[0]['debet'], $lines[0]['k_type'], $lines[0]['kredit']], 'line 1: kreditor');
		self::assertSame(['F', '1010', 'F', '1020'], [$lines[1]['d_type'], $lines[1]['debet'], $lines[1]['k_type'], $lines[1]['kredit']], 'line 2: finance account, not kreditor 1020');
	}

	public function testAFilledKreditorWinsOverTheCreditAccountWhateverTheOrder(): void
	{
		$lines = self::import(['dato', 'beskrivelse', 'kreditor', 'debitor', 'kredit(konto)', 'debet(konto)', 'beløb'], [
			[self::day(3), 'both filled', '2001', '1001', '1020', '1010', '75,00'],
			[self::day(4), 'accounts only', '', '', '1020', '1010', '25,00'],
		]);
		self::assertSame(['D', '1001', 'K', '2001'], [$lines[0]['d_type'], $lines[0]['debet'], $lines[0]['k_type'], $lines[0]['kredit']], 'debitor and kreditor win');
		self::assertSame(['F', '1010', 'F', '1020'], [$lines[1]['d_type'], $lines[1]['debet'], $lines[1]['k_type'], $lines[1]['kredit']], 'the accounts are the fallback');
	}
}
