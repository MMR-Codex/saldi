<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * Indstillinger » Importér varer with one of the number columns forhold, indhold, campaign_cost, tier_price,
 * open_colli_price, colli, outer_colli or outer_colli_price mapped. systemdata/importer_varer.php wrote those cells
 * into the SQL as typed, so a Danish decimal comma (89,95) or an empty cell stopped the whole import with an SQL error
 * (invalid input syntax for type numeric), and no line of the file was imported.
 *
 * Pins: those cells are read as the import reads the campaign price column (campaignImportAmount(): a decimal comma
 * with thousands points, a dot decimal or English thousands; an empty cell as 0) for new and existing items; a text
 * cell or a malformed number (12,3,4 or 1.2.3) skips and lists only its own line, keeps an existing value, and the
 * preview (Vis) shows it red. The page runs as a child process (support/run_importer_varer_page.php) with the form its
 * Importer or Vis button posts, against the class's own tenant.
 *
 * History:
 * 20261225 CL/MMR SST-1274 Created.
 *                 Codex round 1: 12,3,4 and 1.2.3 are refused instead of read as 0 and 123.
 */
final class ImporterVarerNumberColumnsTest extends CharacterizationTestCase
{
	private const COLUMNS = ['tier_price', 'campaign_cost', 'open_colli_price', 'colli', 'outer_colli', 'outer_colli_price', 'forhold', 'indhold'];

	/** @var list<string> */
	private static array $files = [];

	public static function tearDownAfterClass(): void
	{
		foreach (self::$files as $file) {
			@unlink($file);
		}
		parent::tearDownAfterClass();
	}

	/** The seeded session: CharacterizationEnv::sessionId() on master, the SESSION_ID constant of the live branch's older harness. */
	private static function sessionId(): string
	{
		return method_exists(CharacterizationEnv::class, 'sessionId')
			? CharacterizationEnv::sessionId()
			: (string)constant(CharacterizationEnv::class . '::SESSION_ID');
	}

	/** @param list<string> $lines */
	private static function csv(array $lines): string
	{
		$file = tempnam(sys_get_temp_dir(), 'vareimp');
		file_put_contents($file, implode("\r\n", $lines) . "\r\n");
		chmod($file, 0644);
		self::$files[] = $file;
		return $file;
	}

	/** The summary the import shows when it is done (an alert, or a line above the skipped lines), e.g. "2 varer importeret, 0 varer opdateret". */
	private string $summary = '';

	/**
	 * Imports the lines with Importer and returns the page as text; the summary goes to $summary.
	 *
	 * @param list<string> $lines
	 * @param list<string> $mapping
	 */
	private function import(array $lines, array $mapping): string
	{
		CharacterizationEnv::resyncSequences(self::$tenant); // the fixtures insert explicit ids; the page's own inserts use the sequences
		$res = self::runChild('run_importer_varer_page.php', [self::csv($lines), self::sessionId(), implode(',', $mapping), 'all_products', 'UTF-8', '']);
		$this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page ran to the end\nstderr: {$res['stderr']}");
		$this->assertStringNotContainsString('Query failed', $res['stderr'], 'every statement the import sent succeeded');
		$this->assertStringNotContainsString('itemImport.php', $res['stderr'], 'no warning from the shared import helpers');
		$this->summary = preg_match('/(\d+ varer importeret, \d+ varer opdateret)/', $res['stdout'], $m) ? $m[1] : '';
		$text = str_replace(['</td>', '</th>', '<br>'], [' | ', ' | ', ' '], $res['stdout']);
		return html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
	}

	/** @return array<string, float>|null the number columns of an item, null when it does not exist */
	private static function numbers(string $varenr): ?array
	{
		$row = self::one('SELECT ' . implode(', ', self::COLUMNS) . ' FROM varer WHERE varenr = $1', [$varenr]);
		return $row === null ? null : array_map('floatval', $row);
	}

	public function test_danish_decimals_in_the_number_columns_are_imported(): void
	{
		$this->import(
			['NUM1;Vare med tal;89,95;45,50;1.234,50;12;48;2.469,00;0,5;1,25', 'NUM2;Vare med punktum;89.95;45.5;1234.5;12;48;2469;0.5;1.25'],
			array_merge(['varenr', 'beskrivelse'], self::COLUMNS)
		);

		$expected = ['tier_price' => 89.95, 'campaign_cost' => 45.5, 'open_colli_price' => 1234.5, 'colli' => 12.0, 'outer_colli' => 48.0,
			'outer_colli_price' => 2469.0, 'forhold' => 0.5, 'indhold' => 1.25];
		$this->assertSame($expected, self::numbers('NUM1'), 'a decimal comma with thousands points is read as a number (the import stopped with an SQL error)');
		$this->assertSame($expected, self::numbers('NUM2'), 'a plain number is kept');
		$this->assertSame('2 varer importeret, 0 varer opdateret', $this->summary);
	}

	public function test_empty_number_cells_are_imported_as_zero(): void
	{
		$this->import(['NUM3;Vare uden tal;;;;;;;;'], array_merge(['varenr', 'beskrivelse'], self::COLUMNS));

		$this->assertSame(array_fill_keys(self::COLUMNS, 0.0), self::numbers('NUM3'), 'the item is created with 0 (an empty cell stopped the import)');
		$this->assertSame('1 varer importeret, 0 varer opdateret', $this->summary);
	}

	public function test_an_existing_item_gets_the_new_price(): void
	{
		$this->import(['NUM4;Eksisterende vare;10,00'], ['varenr', 'beskrivelse', 'tier_price']);
		$this->import(['NUM4;Eksisterende vare;49,95'], ['varenr', 'beskrivelse', 'tier_price']);

		$this->assertSame(49.95, self::numbers('NUM4')['tier_price'] ?? null, 'the update writes the number');
		$this->assertSame('0 varer importeret, 1 varer opdateret', $this->summary);
	}

	public function test_a_text_cell_skips_and_lists_only_its_line(): void
	{
		$page = $this->import(['NUM5;God linje;5', 'NUM6;Tekst i colli;fem', 'NUM7;God linje;7'], ['varenr', 'beskrivelse', 'colli']);

		$this->assertSame(5.0, self::numbers('NUM5')['colli'] ?? null, 'the line before is imported');
		$this->assertNull(self::numbers('NUM6'), 'the line with text in a number column is skipped');
		$this->assertSame(7.0, self::numbers('NUM7')['colli'] ?? null, 'the line after is imported');
		$this->assertMatchesRegularExpression('/2 \| NUM6 \| colli \| fem \|/', $page, 'the skipped line is listed with its column and cell');
		$this->assertSame('2 varer importeret, 0 varer opdateret', $this->summary);
	}

	/** The row of the preview (the Vis button) that holds this item number. */
	private function previewRow(string $html, string $varenr): string
	{
		$at = strpos($html, ">$varenr&nbsp;</span>");
		$this->assertNotFalse($at, "the preview shows line $varenr");
		$start = (int)strrpos(substr($html, 0, $at), '<tr>');
		return substr($html, $start, (int)strpos($html, '</tr>', $at) - $start);
	}

	public function test_the_preview_shows_a_text_cell_in_a_number_column_as_rejected(): void
	{
		CharacterizationEnv::resyncSequences(self::$tenant);
		$res = self::runChild('run_importer_varer_page.php', [self::csv(['NUM8;God linje;5', 'NUM9;Tekst i colli;fem']), self::sessionId(), 'varenr,beskrivelse,colli', 'all_products', 'UTF-8', '', 'preview']);
		$this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page ran to the end\nstderr: {$res['stderr']}");
		$this->assertStringNotContainsString('itemImport.php', $res['stderr'], 'no warning from the shared import helpers');

		$this->assertStringContainsString('<span style="color: #000000;">5&nbsp;</span>', $this->previewRow($res['stdout'], 'NUM8'), 'a number is shown black, as a line that will be imported');
		$this->assertStringContainsString('<span style="color: #e00000;">fem&nbsp;</span>', $this->previewRow($res['stdout'], 'NUM9'), 'text in colli is shown red, as a line that will be skipped (it was black)');
	}

	public function test_a_malformed_number_is_refused_and_keeps_the_existing_value(): void
	{
		$this->import(['NUM10;Eksisterende vare;65,75'], ['varenr', 'beskrivelse', 'tier_price']);
		$lines = ['NUM10;Eksisterende vare;12,3,4', 'NUM11;To punktummer;1.2.3', 'NUM12;Engelske tusinder;1,234.50', 'NUM13;God linje;7,5'];
		$preview = self::runChild('run_importer_varer_page.php', [self::csv($lines), self::sessionId(), 'varenr,beskrivelse,tier_price', 'all_products', 'UTF-8', '', 'preview']);
		$this->assertStringContainsString('<span style="color: #e00000;">12,3,4&nbsp;</span>', $this->previewRow($preview['stdout'], 'NUM10'), 'two commas are shown red');
		$this->assertStringContainsString('<span style="color: #e00000;">1.2.3&nbsp;</span>', $this->previewRow($preview['stdout'], 'NUM11'), 'two points are shown red');
		$this->assertStringContainsString('<span style="color: #000000;">7,5&nbsp;</span>', $this->previewRow($preview['stdout'], 'NUM13'), 'a decimal comma is shown black');

		$page = $this->import($lines, ['varenr', 'beskrivelse', 'tier_price']);

		$this->assertSame(65.75, self::numbers('NUM10')['tier_price'] ?? null, 'the existing price is kept (it became 0)');
		$this->assertNull(self::numbers('NUM11'), 'the line with 1.2.3 is skipped (it became 123)');
		$this->assertSame(1234.5, self::numbers('NUM12')['tier_price'] ?? null, 'English thousands are read as the campaign price column reads them');
		$this->assertSame(7.5, self::numbers('NUM13')['tier_price'] ?? null, 'the valid line after them is imported');
		$this->assertMatchesRegularExpression('/1 \| NUM10 \| tier_price \| 12,3,4 \|/', $page, 'the refused lines are listed with their column and cell');
		$this->assertMatchesRegularExpression('/2 \| NUM11 \| tier_price \| 1\.2\.3 \|/', $page);
		$this->assertSame('2 varer importeret, 0 varer opdateret', $this->summary);
	}
}
