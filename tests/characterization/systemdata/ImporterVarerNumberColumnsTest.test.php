<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * Indstillinger » Importér varer with one of the number columns forhold, indhold, campaign_cost, tier_price,
 * open_colli_price, colli, outer_colli or outer_colli_price mapped. systemdata/importer_varer.php wrote those cells
 * into the SQL as typed, so a Danish decimal comma (89,95) or an empty cell stopped the whole import with an SQL error
 * (invalid input syntax for type numeric), and no line of the file was imported.
 *
 * Pins: those cells keep a plain number (also 65.750, .5, +12.50 and 12.), write scientific notation out exactly, and
 * read only unambiguous spreadsheet formats (a decimal comma, thousands points with a decimal comma, thousands spaces
 * in whole groups, English thousands; an empty cell as 0) for new and existing items, up to what numeric(15,3) holds;
 * a text cell or a malformed number (12,3,4, 1.2.3, 1 2 3) skips and lists only its own line, keeps an existing value,
 * and the preview (Vis) shows it red. The page runs as a child process (support/run_importer_varer_page.php) with the
 * form its Importer or Vis button posts, against the class's own tenant.
 *
 * History:
 * 20261225 CL/MMR SST-1274 Created.
 *                 Codex round 1: 12,3,4 and 1.2.3 are refused instead of read as 0 and 123.
 *                 Codex round 2: 65.750 stays 65.750, 1 2 3 is refused, and 1000000000 is still stored.
 *                 Codex round 3: .5, +12.50, 12. and 1.25E+03 are still read, and the limit is checked on the digits.
 *                 Codex round 4: scientific notation is written out exactly, so 9.9999999999999949E11 is stored and 1e-20000 is 0.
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
		$this->assertSame(1234.5, self::numbers('NUM12')['tier_price'] ?? null, 'English thousands with a decimal point are read');
		$this->assertSame(7.5, self::numbers('NUM13')['tier_price'] ?? null, 'the valid line after them is imported');
		$this->assertMatchesRegularExpression('/1 \| NUM10 \| tier_price \| 12,3,4 \|/', $page, 'the refused lines are listed with their column and cell');
		$this->assertMatchesRegularExpression('/2 \| NUM11 \| tier_price \| 1\.2\.3 \|/', $page);
		$this->assertSame('2 varer importeret, 0 varer opdateret', $this->summary);
	}

	public function test_plain_numbers_keep_their_value_and_ambiguous_spacing_is_refused(): void
	{
		$this->import(['NUM20;Eksisterende vare;10,00'], ['varenr', 'beskrivelse', 'tier_price']);
		$page = $this->import(
			['NUM20;Eksisterende vare;65.750;12.000;1.250;0.125', 'NUM21;Tre decimaler;65.75;12;1.25;0.125', 'NUM22;Mellemrum;1 2 3;1;1;1',
				'NUM23;Mellemrum to;12 34;1;1;1', 'NUM24;En milliard;1000000000;1;1;1', 'NUM25;Lige under;999999999.99;1;1;1',
				'NUM26;For stort;1000000000000;1;1;1'],
			['varenr', 'beskrivelse', 'tier_price', 'colli', 'forhold', 'indhold']
		);

		$four = static fn(?array $n): ?array => $n === null ? null : [$n['tier_price'], $n['colli'], $n['forhold'], $n['indhold']];
		$this->assertSame([65.75, 12.0, 1.25, 0.125], $four(self::numbers('NUM20')), 'a dot and three decimals is a decimal, also on an update (it became 65750, 12000, 1250)');
		$this->assertSame([65.75, 12.0, 1.25, 0.125], $four(self::numbers('NUM21')));
		$this->assertNull(self::numbers('NUM22'), '1 2 3 is not a number with thousands spaces (it became 123)');
		$this->assertNull(self::numbers('NUM23'), '12 34 is not a number with thousands spaces (it became 1234)');
		$this->assertSame(1000000000.0, self::numbers('NUM24')['tier_price'] ?? null, 'one billion fits numeric(15,3) and is stored');
		$this->assertSame(999999999.99, self::numbers('NUM25')['tier_price'] ?? null);
		$this->assertNull(self::numbers('NUM26'), 'thirteen digits do not fit numeric(15,3): the line is skipped, not an SQL error');
		$this->assertMatchesRegularExpression('/3 \| NUM22 \| tier_price \| 1 2 3 \|/', $page, 'the refused lines are listed');
		$this->assertMatchesRegularExpression('/4 \| NUM23 \| tier_price \| 12 34 \|/', $page);
		$this->assertMatchesRegularExpression('/7 \| NUM26 \| tier_price \| 1000000000000 \|/', $page);
		$this->assertSame('3 varer importeret, 1 varer opdateret', $this->summary);
	}

	public function test_every_plain_number_the_columns_took_before_is_still_read(): void
	{
		$this->import(['NUM30;Eksisterende vare;1;1'], ['varenr', 'beskrivelse', 'tier_price', 'colli']);
		$lines = ['NUM30;Eksisterende vare;.5;12.', 'NUM31;Plus;+12.50;1', 'NUM32;Videnskabelig;1.25E+03;1', 'NUM33;Lige under grænsen;999999999999.9994999999999999999;1',
			'NUM34;Over grænsen;999999999999.9995;1', 'NUM35;Negativ grænse;-999999999999.9995;1', 'NUM36;God linje;7,5;2'];
		$preview = self::runChild('run_importer_varer_page.php', [self::csv($lines), self::sessionId(), 'varenr,beskrivelse,tier_price,colli', 'all_products', 'UTF-8', '', 'preview']);
		foreach (['NUM30' => '.5', 'NUM31' => '+12.50', 'NUM32' => '1.25E+03', 'NUM33' => '999999999999.9994999999999999999', 'NUM36' => '7,5'] as $varenr => $cell) {
			$this->assertStringContainsString("<span style=\"color: #000000;\">$cell&nbsp;</span>", str_replace('#00e000', '#000000', $this->previewRow($preview['stdout'], $varenr)), "$varenr is shown as a line that will be imported");
		}
		foreach (['NUM34' => '999999999999.9995', 'NUM35' => '-999999999999.9995'] as $varenr => $cell) {
			$this->assertStringContainsString("<span style=\"color: #e00000;\">$cell&nbsp;</span>", $this->previewRow($preview['stdout'], $varenr), "$varenr is shown red");
		}

		$page = $this->import($lines, ['varenr', 'beskrivelse', 'tier_price', 'colli']);

		$two = static fn(?array $n): ?array => $n === null ? null : [$n['tier_price'], $n['colli']];
		$this->assertSame([0.5, 12.0], $two(self::numbers('NUM30')), '.5 and 12. update the existing item');
		$this->assertSame([12.5, 1.0], $two(self::numbers('NUM31')), '+12.50');
		$this->assertSame([1250.0, 1.0], $two(self::numbers('NUM32')), '1.25E+03');
		$this->assertSame('999999999999.999', self::one("SELECT tier_price::text AS t FROM varer WHERE varenr = 'NUM33'")['t'] ?? null, 'just below the limit is stored');
		$this->assertNull(self::numbers('NUM34'), 'a number that rounds to thirteen digits is skipped, not an SQL error');
		$this->assertNull(self::numbers('NUM35'), 'also when negative');
		$this->assertSame([7.5, 2.0], $two(self::numbers('NUM36')), 'the valid line after them is imported');
		$this->assertMatchesRegularExpression('/5 \| NUM34 \| tier_price \| 999999999999\.9995 \|/', $page, 'the refused lines are listed');
		$this->assertMatchesRegularExpression('/6 \| NUM35 \| tier_price \| -999999999999\.9995 \|/', $page);
		$this->assertSame('4 varer importeret, 1 varer opdateret', $this->summary);
	}

	public function test_scientific_notation_is_read_exactly(): void
	{
		$lines = ['NUM40;Ved grænsen;9.9999999999999949E11', 'NUM41;Negativ ved grænsen;-9.9999999999999949E11', 'NUM42;Over grænsen;9.999999999999995E11',
			'NUM43;Meget lille;1e-20000', 'NUM44;God linje;7'];
		$page = $this->import($lines, ['varenr', 'beskrivelse', 'tier_price']);

		$text = static fn(string $varenr): ?string => self::one('SELECT tier_price::text AS t FROM varer WHERE varenr = $1', [$varenr])['t'] ?? null;
		$this->assertSame('999999999999.999', $text('NUM40'), 'the largest value in scientific notation is stored (it was refused)');
		$this->assertSame('-999999999999.999', $text('NUM41'));
		$this->assertNull(self::numbers('NUM42'), 'a value that rounds to thirteen digits is skipped');
		$this->assertSame('0.000', $text('NUM43'), 'a number too small for three decimals is 0, not an SQL error that stops the import');
		$this->assertSame('7.000', $text('NUM44'), 'the valid line after them is imported');
		$this->assertMatchesRegularExpression('/3 \| NUM42 \| tier_price \| 9\.999999999999995E11 \|/', $page, 'the refused line is listed');
		$this->assertSame('4 varer importeret, 0 varer opdateret', $this->summary);
	}
}
