<?php
// tests/characterization/finans/KassekladdeDittoApostropheTest.test.php
//
// Finans -> Kassekladde, Gem with "=" in a field: the line takes the value of the line above (finans/kassekladde.php).
// "=>" on one line and "<=" on a later line fill the lines in between, in Beskrivelse and Fakturanr.
//
// The save stages each line in tmpkassekl with its values escaped for SQL, and the escaped values stay in the page's
// arrays. "=" copied the line above from those arrays, and the copy was escaped once more when its own line was
// staged, so a text with an apostrophe was saved doubled: Peter's kaffe became Peter''s kaffe. The same for the line
// with "<=".
//
// Pins: "=" in Beskrivelse and Fakturanr. saves the text of the line above exactly, also across two "=" lines;
// "=>" ... "<=" saves it exactly on every line of the range; a text without an apostrophe is saved as before.
// A line typed with the same text as the line above, without accounts but with its own Fakturanr. and amount,
// is kept, also when saved again (Codex round 1: comparing typed texts unescaped removed it).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1291 Created.
// 20261225 CL/MMR SST-1291 Codex round 1: a typed line with the text of the line above and no accounts is kept.
// 20261225 CL/MMR SST-1291 Codex round 2: a typed line after a copied one is kept, also when its text is the copy's escaped form.
// 20261225 CL/MMR SST-1291 Codex round 3: a line with only Afdeling and Projekt after a copy is kept; a reopened journal saved again keeps its lines.
// 20261225 CL/MMR SST-1291 Codex round 4: a saved line whose text is changed to the line above's keeps an invalid or small amount, a due date and payment id, Fakturanr. 0.
// 20261225 CL/MMR SST-1291 Codex round 5: more invalid amounts; a zero amount in either valid form is no data; initials that match no employee.
// 20261225 CL/MMR SST-1291 Codex round 6: the correction page after an invalid amount raises no warning for the staged lines' balance.

require_once __DIR__ . '/../support/CharacterizationEnv.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KassekladdeDittoApostropheTest extends TestCase
{
	/** @var resource|\PgSql\Connection */
	private static $tenant;
	/** The installed tenant's fiscal year 1 starts in January of this year. */
	private static string $year = '';
	/** @var array{0:int, 1:int} two finance accounts without a VAT code */
	private static array $accounts = [];
	private static int $voucher = 800;

	public static function setUpBeforeClass(): void
	{
		$reason = CharacterizationEnv::unavailableReason();
		if ($reason !== null) {
			self::markTestSkipped($reason);
		}
		CharacterizationEnv::bootstrapTenant(static::class);
		self::$tenant = CharacterizationEnv::connect(CharacterizationEnv::testDb());
		$ra = CharacterizationEnv::one(self::$tenant, "SELECT box1, box2 FROM grupper WHERE art = 'RA' AND kodenr = '1'");
		self::$year = (string)$ra['box2'];
		$rows = CharacterizationEnv::rows(
			self::$tenant,
			"SELECT kontonr FROM kontoplan
			 WHERE regnskabsaar = 1 AND kontotype = 'D' AND (moms IS NULL OR moms = '')
			 ORDER BY kontonr LIMIT 2"
		);
		self::$accounts = [(int)$rows[0]['kontonr'], (int)$rows[1]['kontonr']];
		// an Afdeling 7 and a Projekt 9 for the lines that carry them
		CharacterizationEnv::rows(self::$tenant, "INSERT INTO grupper (beskrivelse, kode, kodenr, art) VALUES ('chartest afd', '', '7', 'AFD'), ('chartest projekt', '', '9', 'PRJ')");
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$tenant) && self::$tenant) {
			pg_close(self::$tenant);
			self::$tenant = null;
			CharacterizationEnv::teardownTenant();
		}
	}

	/** A new, empty journal; returns its id. */
	private function journal(): int
	{
		$kladdeId = CharacterizationEnv::nextId(self::$tenant, 'kladdeliste');
		CharacterizationEnv::rows(
			self::$tenant,
			"INSERT INTO kladdeliste (id, kladdedate, bogfort, kladdenote, oprettet_af)
			 VALUES ($1, CURRENT_DATE, '-', 'chartest', 'chartest')",
			[$kladdeId]
		);
		return $kladdeId;
	}

	/** Gem with the given new lines, as the journal form posts them. */
	private function save(int $kladdeId, array $lines): void
	{
		$post = ['save' => 'on', 'antal_ny' => (string)count($lines)];
		foreach (array_values($lines) as $i => $line) {
			$n = $i + 1;
			$post += [
				"bila$n" => $line['bilag'] ?? '=',
				"dato$n" => $line['dato'] ?? '=',
				"besk$n" => $line['besk'] ?? '',
				"d_ty$n" => $line['d_ty'] ?? (array_key_exists('accounts', $line) && !$line['accounts'] ? '' : 'F'),
				"debe$n" => array_key_exists('accounts', $line) && !$line['accounts'] ? '' : (string)self::$accounts[0],
				"k_ty$n" => $line['k_ty'] ?? (array_key_exists('accounts', $line) && !$line['accounts'] ? '' : 'F'),
				"kred$n" => array_key_exists('accounts', $line) && !$line['accounts'] ? '' : (string)self::$accounts[1],
				"fakt$n" => $line['fakt'] ?? '',
				"belo$n" => $line['belob'] ?? '',
			];
			if (isset($line['id'])) {
				$post['id'][$n] = $line['id'];
			}
			foreach (['afd' => 'afd_', 'proj' => 'proj', 'forf' => 'forf', 'b_id' => 'b_id'] as $key => $field) {
				if (isset($line[$key])) {
					$post["$field$n"] = $line[$key];
				}
			}
		}
		$result = CharacterizationEnv::runChild(
			__DIR__ . '/../support/run_kassekladde_save.php',
			[CharacterizationEnv::sessionId(), (string)$kladdeId, json_encode($post)]
		);
		$this->assertSame(0, $result['exit'], 'the save page failed: ' . $result['stderr'] . $result['stdout']);
		$this->assertStringNotContainsString('Uforudset h', $result['stdout'] . $result['stderr'], 'no database error');
	}

	/** @return list<array<string, string>> the journal's lines */
	private function lines(int $kladdeId): array
	{
		return CharacterizationEnv::rows(
			self::$tenant,
			'SELECT beskrivelse, faktura, amount FROM kassekladde WHERE kladde_id = $1 ORDER BY id',
			[$kladdeId]
		);
	}

	/** @return array<string, array{string}> */
	public static function texts(): array
	{
		return [
			'apostrophe' => ["Peter's kaffe"],
			'two apostrophes' => ["O'Brien's"],
			'plain text' => ['Kaffe og kage'],
		];
	}

	#[DataProvider('texts')]
	public function test_equals_sign_copies_the_text_of_the_line_above_as_typed(string $text): void
	{
		$kladdeId = $this->journal();
		$this->save($kladdeId, [
			['bilag' => (string)++self::$voucher, 'dato' => '13-06-' . self::$year, 'besk' => $text, 'fakt' => $text, 'belob' => '100,00'],
			['besk' => '=', 'fakt' => '=', 'belob' => '50,00'],
			['besk' => '=', 'fakt' => '=', 'belob' => '25,00'],
		]);

		$lines = $this->lines($kladdeId);
		$this->assertCount(3, $lines, 'all three lines are saved');
		foreach ($lines as $i => $line) {
			$this->assertSame($text, $line['beskrivelse'], "Beskrivelse, line " . ($i + 1));
			$this->assertSame($text, $line['faktura'], "Fakturanr., line " . ($i + 1));
		}
		$this->assertSame(['100.000', '50.000', '25.000'], array_column($lines, 'amount'));
	}

	#[DataProvider('texts')]
	public function test_a_range_copies_the_text_of_the_line_above_as_typed(string $text): void
	{
		$kladdeId = $this->journal();
		$this->save($kladdeId, [
			['bilag' => (string)++self::$voucher, 'dato' => '13-06-' . self::$year, 'besk' => $text, 'fakt' => $text, 'belob' => '100,00'],
			['besk' => '=>', 'fakt' => '=>', 'belob' => '50,00'],
			['besk' => '', 'fakt' => '', 'belob' => '30,00'],
			['besk' => '<=', 'fakt' => '<=', 'belob' => '20,00'],
		]);

		$lines = $this->lines($kladdeId);
		$this->assertCount(4, $lines, 'all four lines are saved');
		foreach ($lines as $i => $line) {
			$this->assertSame($text, $line['beskrivelse'], "Beskrivelse, line " . ($i + 1));
			$this->assertSame($text, $line['faktura'], "Fakturanr., line " . ($i + 1));
		}
	}

	public function test_a_typed_line_with_the_text_above_and_no_accounts_is_kept(): void
	{
		$kladdeId = $this->journal();
		$bilag = (string)++self::$voucher;
		$this->save($kladdeId, [
			['bilag' => $bilag, 'dato' => '13-06-' . self::$year, 'besk' => "O'Brien", 'fakt' => "O'Brien", 'belob' => '50,00'],
			['bilag' => $bilag, 'dato' => '13-06-' . self::$year, 'besk' => "O'Brien", 'fakt' => 'REF', 'belob' => '12,00', 'accounts' => false],
		]);

		$lines = $this->lines($kladdeId);
		$this->assertSame([["O'Brien", "O'Brien", '50.000'], ["O'Brien", 'REF', '12.000']], array_map('array_values', $lines), 'both lines are saved');

		// Gem again: both saved lines are updated and kept
		$ids = array_column(CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]), 'id');
		$this->save($kladdeId, [
			['id' => $ids[0], 'bilag' => $bilag, 'dato' => '13-06-' . self::$year, 'besk' => "O'Brien", 'fakt' => "O'Brien", 'belob' => '50,00'],
			['id' => $ids[1], 'bilag' => $bilag, 'dato' => '13-06-' . self::$year, 'besk' => "O'Brien", 'fakt' => 'REF', 'belob' => '12,00', 'accounts' => false],
		]);
		$this->assertSame([["O'Brien", "O'Brien", '50.000'], ["O'Brien", 'REF', '12.000']], array_map('array_values', $this->lines($kladdeId)), 'both lines are kept on a second save');
	}

	/** The journal's lines as [Beskrivelse, Fakturanr., amount]. */
	private function lineTexts(int $kladdeId): array
	{
		return array_map('array_values', $this->lines($kladdeId));
	}

	public function test_a_typed_line_after_a_copied_one_is_kept(): void
	{
		$y = self::$year;
		$bilag = (string)++self::$voucher;
		$typed = ['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "O''Brien", 'fakt' => 'REF', 'belob' => '12,00', 'accounts' => false];

		// "=" then a typed text that is the copy's escaped form
		$kladdeId = $this->journal();
		$this->save($kladdeId, [
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "O'Brien", 'fakt' => "O'Brien", 'belob' => '50,00'],
			['besk' => '=', 'fakt' => 'other', 'belob' => '50,00'],
			$typed,
		]);
		$this->assertSame([["O'Brien", "O'Brien", '50.000'], ["O'Brien", 'other', '50.000'], ["O''Brien", 'REF', '12.000']], $this->lineTexts($kladdeId), 'after "="');

		// a range, then the typed line
		$kladdeId = $this->journal();
		$this->save($kladdeId, [
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "O'Brien", 'fakt' => 'A', 'belob' => '50,00'],
			['besk' => '=>', 'fakt' => 'B', 'belob' => '20,00'],
			['besk' => '', 'fakt' => 'C', 'belob' => '20,00'],
			['besk' => '<=', 'fakt' => 'D', 'belob' => '10,00'],
			$typed,
		]);
		$this->assertSame(["O''Brien", 'REF', '12.000'], $this->lineTexts($kladdeId)[4] ?? null, 'after "=>" ... "<="');
		$this->assertCount(5, $this->lines($kladdeId));
	}

	/** @return array<string, array{string}> */
	public static function thirdLineTypes(): array
	{
		return ['no account types' => [''], 'debit type F without an account' => ['F']];
	}

	#[DataProvider('thirdLineTypes')]
	public function test_a_saved_line_after_a_line_changed_to_equals_is_kept(string $dType): void
	{
		$y = self::$year;
		$bilag = (string)++self::$voucher;
		$kladdeId = $this->journal();
		$lines = [
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "O'Brien", 'fakt' => "O'Brien", 'belob' => '50,00'],
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => 'other', 'fakt' => 'other', 'belob' => '50,00'],
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "O''Brien", 'fakt' => 'REF', 'belob' => '12,00', 'accounts' => false, 'd_ty' => $dType],
		];
		$this->save($kladdeId, $lines);
		$ids = array_column(CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]), 'id');
		$this->assertCount(3, $ids, 'three lines saved');

		// Gem again with the ids: Beskrivelse of line 2 becomes "=", the amount of line 3 13,00
		foreach ($ids as $i => $id) {
			$lines[$i]['id'] = $id;
		}
		$lines[1]['besk'] = '=';
		$lines[2]['belob'] = '13,00';
		$this->save($kladdeId, $lines);

		$rows = CharacterizationEnv::rows(self::$tenant, 'SELECT id, beskrivelse, faktura, amount FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]);
		$this->assertSame([$ids[0], $ids[1], $ids[2]], array_column($rows, 'id'), 'the three lines are kept');
		$this->assertSame(["O'Brien", "O'Brien", "O''Brien"], array_column($rows, 'beskrivelse'));
		$this->assertSame(['REF', '13.000'], [$rows[2]['faktura'], $rows[2]['amount']], 'line 3 is updated');
	}

	/** The journal's lines as [Beskrivelse, Fakturanr., amount, Afdeling, Projekt]. */
	private function linesWithDimensions(int $kladdeId): array
	{
		return array_map('array_values', CharacterizationEnv::rows(
			self::$tenant,
			'SELECT beskrivelse, faktura, amount, afd, projekt FROM kassekladde WHERE kladde_id = $1 ORDER BY id',
			[$kladdeId]
		));
	}

	public function test_a_line_with_only_afdeling_and_projekt_after_a_copy_is_kept(): void
	{
		$y = self::$year;
		$bilag = (string)++self::$voucher;
		$typed = ['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "O''Brien", 'fakt' => '', 'belob' => '', 'accounts' => false, 'afd' => '7', 'proj' => '9'];

		$kladdeId = $this->journal();
		$this->save($kladdeId, [
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "O'Brien", 'belob' => '50,00'],
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => '=', 'belob' => '50,00'],
			$typed,
		]);
		$lines = $this->linesWithDimensions($kladdeId);
		$this->assertCount(3, $lines, 'after "=": all three lines are saved');
		$this->assertSame(["O''Brien", '7', '9'], [$lines[2][0], $lines[2][3], $lines[2][4]]);

		$kladdeId = $this->journal();
		$this->save($kladdeId, [
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "O'Brien", 'belob' => '50,00'],
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => '=>', 'belob' => '20,00'],
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => '', 'belob' => '20,00'],
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => '<=', 'belob' => '10,00'],
			$typed,
		]);
		$this->assertCount(5, $this->linesWithDimensions($kladdeId), 'after "=>" ... "<=": all five lines are saved');

		// saved first with another text on line 2, then saved again with "=" there
		$kladdeId = $this->journal();
		$lines = [
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "O'Brien", 'belob' => '50,00'],
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => 'other', 'belob' => '50,00'],
			$typed,
		];
		$this->save($kladdeId, $lines);
		$ids = array_column(CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]), 'id');
		$this->assertCount(3, $ids);
		foreach ($ids as $i => $id) {
			$lines[$i]['id'] = $id;
		}
		$lines[1]['besk'] = '=';
		$this->save($kladdeId, $lines);
		$this->assertSame($ids, array_column(CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]), 'id'), 'the saved line is kept');
	}

	public function test_a_reopened_journal_saved_again_keeps_its_lines(): void
	{
		$y = self::$year;
		$bilag = (string)++self::$voucher;
		$kladdeId = $this->journal();
		$lines = [
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "'Coffee", 'fakt' => 'other', 'belob' => '50,00'],
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => '=', 'fakt' => 'other', 'belob' => '50,00'],
			['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "''Coffee", 'fakt' => 'REF', 'belob' => '12,00', 'accounts' => false, 'afd' => '7', 'proj' => '9'],
		];
		$this->save($kladdeId, $lines);
		$ids = array_column(CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]), 'id');
		$this->assertSame([["'Coffee", 'other', '50.000', '', ''], ["'Coffee", 'other', '50.000', '', ''], ["''Coffee", 'REF', '12.000', '7', '9']],
			array_map(static fn(array $l): array => [$l[0], $l[1], $l[2], (string)$l[3] === '0' ? '' : (string)$l[3], (string)$l[4]], $this->linesWithDimensions($kladdeId)));

		// Gem again as the reopened form posts it: the saved texts, line 3 with the types F and no accounts, amount 13,00
		foreach ($ids as $i => $id) {
			$lines[$i]['id'] = $id;
		}
		$lines[1]['besk'] = "'Coffee";
		$lines[2] += ['d_ty' => 'F', 'k_ty' => 'F'];
		$lines[2]['belob'] = '13,00';
		$this->save($kladdeId, $lines);
		$rows = CharacterizationEnv::rows(self::$tenant, 'SELECT id, beskrivelse, faktura, amount, afd, projekt FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]);
		$this->assertSame($ids, array_column($rows, 'id'), 'the three lines are kept');
		$this->assertSame(["''Coffee", 'REF', '13.000', '7', '9'], [$rows[2]['beskrivelse'], $rows[2]['faktura'], $rows[2]['amount'], (string)$rows[2]['afd'], (string)$rows[2]['projekt']]);
	}

	/** @return array<string, array{array<string, string>, array<string, string>, string}> line 2's first save, its second save (Beskrivelse becomes O'Brien), the expected stored amount */
	public static function ownDataLines(): array
	{
		$blank = ['accounts' => false];
		$typedF = ['accounts' => false, 'd_ty' => 'F', 'k_ty' => 'F'];
		$cases = [
			'an amount that is not valid yet' => [$blank + ['belob' => '17,00'], $typedF + ['belob' => 'abc'], '17.000'],
			'a small amount' => [$blank + ['belob' => '0,004'], $blank + ['belob' => '0,004'], '0.004'],
			'a due date and payment id' => [$blank + ['belob' => '', 'forf' => '26-06-2026', 'b_id' => 'REF99'], $blank + ['belob' => '', 'forf' => '26-06-2026', 'b_id' => 'REF99'], ''],
			'Fakturanr. 0' => [$blank + ['belob' => '', 'fakt' => '0'], $blank + ['belob' => '', 'fakt' => '0'], ''],
		];
		// amounts the validation rejects, with and without the types
		foreach (['-', '+', ',', '.', '0.00', '0,', ',00'] as $bad) {
			$cases["invalid amount '$bad', no types"] = [$blank + ['belob' => '17,00'], $blank + ['belob' => $bad], '17.000'];
			$cases["invalid amount '$bad', types F"] = [$blank + ['belob' => '17,00'], $typedF + ['belob' => $bad], '17.000'];
		}
		return $cases;
	}

	#[DataProvider('ownDataLines')]
	public function test_a_saved_line_with_data_of_its_own_is_kept_when_its_text_becomes_the_line_above(array $first, array $second, string $amount): void
	{
		$y = self::$year;
		$bilag = (string)++self::$voucher;
		$kladdeId = $this->journal();
		$line1 = ['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => "O'Brien", 'fakt' => 'A', 'belob' => '50,00'];
		$line2 = ['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => 'Other'];
		$this->save($kladdeId, [$line1, $line2 + $first]);
		$ids = array_column(CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]), 'id');
		$this->assertCount(2, $ids, 'both lines are saved');

		$this->save($kladdeId, [$line1 + ['id' => $ids[0]], ['besk' => "O'Brien", 'id' => $ids[1]] + $line2 + $second]);
		$rows = CharacterizationEnv::rows(self::$tenant, 'SELECT id, faktura, amount, forfaldsdate, betal_id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]);
		$this->assertSame($ids, array_column($rows, 'id'), 'line 2 is kept');
		if ($amount !== '') {
			$this->assertSame($amount, $rows[1]['amount']);
		}
		if (isset($second['b_id'])) {
			$this->assertSame(['2026-06-26', 'REF99'], [$rows[1]['forfaldsdate'], $rows[1]['betal_id']]);
		}
		if (isset($second['fakt'])) {
			$this->assertSame('0', $rows[1]['faktura']);
		}
	}

	/** @return array<string, array{string}> */
	public static function zeroAmounts(): array
	{
		return ['0,00' => ['0,00'], '0.000,00' => ['0.000,00']];
	}

	#[DataProvider('zeroAmounts')]
	public function test_a_repeated_line_with_a_zero_amount_is_dropped_as_before(string $zero): void
	{
		$y = self::$year;
		$bilag = (string)++self::$voucher;
		$kladdeId = $this->journal();
		$line1 = ['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => 'Coffee', 'fakt' => 'A', 'belob' => '50,00'];
		$line2 = ['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => 'Other', 'belob' => '0,00', 'accounts' => false];
		$this->save($kladdeId, [$line1, $line2]);
		$ids = array_column(CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]), 'id');

		$this->save($kladdeId, [$line1 + ['id' => $ids[0]], ['besk' => 'Coffee', 'belob' => $zero, 'd_ty' => 'F', 'k_ty' => 'F', 'id' => $ids[1] ?? '0'] + $line2]);
		$this->assertSame([$ids[0]], array_column(CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]), 'id'), 'the empty repeat is dropped, as before');
	}

	public function test_a_line_with_initials_that_match_no_employee_is_kept(): void
	{
		$y = self::$year;
		$bilag = (string)++self::$voucher;
		$kladdeId = $this->journal();
		$line1 = ['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => 'Coffee', 'fakt' => 'A', 'belob' => '50,00'];
		$line2 = ['bilag' => $bilag, 'dato' => "13-06-$y", 'besk' => 'Other', 'belob' => '0,00', 'accounts' => false];
		$this->save($kladdeId, [$line1, $line2]);
		$ids = array_column(CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]), 'id');

		$post = ['save' => 'on', 'antal_ny' => '2', 'id' => [1 => $ids[0], 2 => $ids[1] ?? '0'],
			'bila1' => $bilag, 'dato1' => "13-06-$y", 'besk1' => 'Coffee', 'd_ty1' => 'F', 'debe1' => (string)self::$accounts[0], 'k_ty1' => 'F', 'kred1' => (string)self::$accounts[1], 'fakt1' => 'A', 'belo1' => '50,00',
			'bila2' => $bilag, 'dato2' => "13-06-$y", 'besk2' => 'Coffee', 'd_ty2' => 'F', 'k_ty2' => 'F', 'belo2' => '0,00', 'meda2' => 'XX'];
		$result = CharacterizationEnv::runChild(__DIR__ . '/../support/run_kassekladde_save.php', [CharacterizationEnv::sessionId(), (string)$kladdeId, json_encode($post)]);
		$this->assertSame(0, $result['exit'], $result['stderr']);
		$this->assertStringNotContainsString('Uforudset h', $result['stdout'] . $result['stderr']);
		$this->assertCount(2, CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1', [$kladdeId]), 'the line with Medarbejder is kept');
	}

	/** @return array<string, array{string, string}> line 2's Beskrivelse and invalid amount on the second save */
	public static function invalidRepeats(): array
	{
		return [
			"repeated text, amount '-'" => ['Coffee', '-'],
			"repeated text, amount 'abc'" => ['Coffee', 'abc'],
			"other text, amount 'abc'" => ['Tea', 'abc'],
		];
	}

	#[DataProvider('invalidRepeats')]
	public function test_the_correction_page_after_an_invalid_amount_raises_no_balance_warning(string $text, string $bad): void
	{
		$y = self::$year;
		$bilag = (string)++self::$voucher;
		$kladdeId = $this->journal();
		$post = ['save' => 'on', 'antal_ny' => '2',
			'bila1' => $bilag, 'dato1' => "13-06-$y", 'besk1' => 'Coffee', 'd_ty1' => 'F', 'debe1' => (string)self::$accounts[0], 'k_ty1' => 'F', 'kred1' => (string)self::$accounts[1], 'fakt1' => 'A', 'belo1' => '50,00',
			'bila2' => $bilag, 'dato2' => "13-06-$y", 'besk2' => 'Other', 'belo2' => '0,00'];
		$run = static function (array $post) use ($kladdeId): array {
			putenv('CHARTEST_ALL_WARNINGS=1');
			try {
				return CharacterizationEnv::runChild(__DIR__ . '/../support/run_kassekladde_save.php', [CharacterizationEnv::sessionId(), (string)$kladdeId, json_encode($post)]);
			} finally {
				putenv('CHARTEST_ALL_WARNINGS');
			}
		};
		$run($post);
		$ids = array_column(CharacterizationEnv::rows(self::$tenant, 'SELECT id FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]), 'id');
		$this->assertCount(2, $ids);

		// Gem again with line 2 repeating or not, types F without accounts and an amount the validation rejects
		$post['id'] = [1 => $ids[0], 2 => $ids[1]];
		$post += ['d_ty2' => 'F', 'k_ty2' => 'F'];
		$post['besk2'] = $text;
		$post['belo2'] = $bad;
		$result = $run($post);
		$this->assertSame(0, $result['exit'], $result['stderr']);
		$this->assertStringNotContainsString('Undefined array key "saldo"', $result['stderr'] . $result['stdout'], 'no warning for the staged lines');
		$rows = CharacterizationEnv::rows(self::$tenant, 'SELECT id, amount FROM kassekladde WHERE kladde_id = $1 ORDER BY id', [$kladdeId]);
		$this->assertSame($ids, array_column($rows, 'id'), 'both lines are kept');
		$this->assertSame('0.000', $rows[1]['amount'], 'the rejected amount is not saved');
	}
}
