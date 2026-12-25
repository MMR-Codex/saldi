<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * Kontoudtog as PDF for a range of accounts (includes/formfunk.php kontoprint(), reached from Debitor > Rapporter >
 * Kontokort > Udskriv and from Åbne poster). The account number is a text column, and kontoprint() picked the
 * accounts with kontonr >= 'fra' and kontonr <= 'til' as text: a range of 7710-7720 also printed account 77150 (and
 * 1000-1999 for a range of 100-200), while the report on the screen compares the numbers.
 *
 * Pins: the statement of a range of numeric accounts holds the accounts whose number lies in the range as a number,
 * in the account card's order (by account number as text), and not an account whose number only sorts inside it as text;
 * long account numbers (16 digits and longer than PHP_INT_MAX) are compared exactly; an account number that is not a
 * whole number (a sign, decimals, letters, punctuation) keeps the database's text comparison with the column's collation,
 * as before; a single account is printed as before.
 * The print runs as a child process (support/run_kontoprint_range.php).
 *
 * History:
 * 20261225 CL/MMR SST-1329 Created.
 * 20261225 CL/MMR SST-1329 Long account numbers at both bounds (Codex round 1).
 * 20261225 CL/MMR SST-1329 Signed, decimal and text account numbers beside the bounds (Codex round 2).
 * 20261225 CL/MMR SST-1329 Account numbers with punctuation follow the database's text comparison, also with a Danish ICU collation (Codex round 3).
 */
final class StatementAccountRangeTest extends CharacterizationTestCase
{
	/** A debtor with this account number and one post this year; its name carries the number for the runner. */
	private function debtorWithPost(string $kontonr): void
	{
		$d = self::$fx->debtor(['kontonr' => $kontonr, 'firmanavn' => "Interval konto $kontonr A"]);
		self::$fx->openPost($d, 100.0, 10, "F$kontonr");
	}

	/** @return list<string> the candidate accounts whose statement is in the printed document */
	private function printRange(string $from, string $to, array $candidates): array
	{
		$res = CharacterizationEnv::runChild(
			__DIR__ . '/../support/run_kontoprint_range.php',
			array_merge([CharacterizationEnv::testDb(), $from, $to], $candidates)
		);
		$lines = array_values(array_filter(explode("\n", trim($res['stdout']))));
		$json = $lines !== [] ? json_decode(end($lines), true) : null;
		$this->assertIsArray($json, "the runner must finish (stdout: {$res['stdout']} stderr: {$res['stderr']})");
		$this->assertStringNotContainsString('db_select failed', $res['stderr'], 'no database error');
		return $json['printed'];
	}

	public function test_a_range_prints_the_accounts_whose_number_is_in_it(): void
	{
		foreach (['7712', '7719', '77150', '771', '7730'] as $kontonr) {
			$this->debtorWithPost($kontonr);
		}

		$printed = $this->printRange('7710', '7720', ['7712', '7719', '77150', '771', '7730']);

		$this->assertSame(['7712', '7719'], $printed, 'only 7712 and 7719 lie between 7710 and 7720; 77150 only sorts between them as text');
	}

	public function test_a_range_of_short_numbers_prints_the_accounts_of_the_screen(): void
	{
		foreach (['20', '5', '12', '100'] as $kontonr) {
			$this->debtorWithPost($kontonr);
		}

		$this->assertSame(['12', '20', '5'], $this->printRange('5', '20', ['20', '5', '12', '100']), 'as text, 5, 12 and 20 do not lie between 5 and 20 (and nothing was printed); the order is the account card\'s (by account number as text)');
	}

	/** @return array<string, array{string, string, list<string>, list<string>}> from, to, the accounts made, the accounts expected */
	public static function longNumbers(): array
	{
		return [
			'upper bound, 16 digits' => ['9007199254740991', '9007199254740992', ['9007199254740991', '9007199254740992', '9007199254740993'], ['9007199254740991', '9007199254740992']],
			'lower bound, 16 digits' => ['9007199254740992', '9007199254740993', ['9007199254740991', '9007199254740992', '9007199254740993'], ['9007199254740992', '9007199254740993']],
			'longer than PHP_INT_MAX' => ['92233720368547758071', '92233720368547758072', ['92233720368547758070', '92233720368547758071', '92233720368547758072', '92233720368547758073'], ['92233720368547758071', '92233720368547758072']],
			'signed and decimal numbers beside the bounds' => ['9007199254740991', '9007199254740992', ['9007199254740991', '9007199254740992', '9007199254740993', '+9007199254740993', '9007199254740992.1'], ['9007199254740991', '9007199254740992']],
			'a decimal just above the upper bound' => ['100', '200', ['150', '200', '200.00000000000000001', '0099'], ['150', '200']],
			'a text account number keeps the text comparison' => ['100', '200', ['150', '150abc', '+150'], ['150', '150abc']],
		];
	}

	/**
	 * @param list<string> $made
	 * @param list<string> $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('longNumbers')]
	public function test_a_range_of_whole_account_numbers_is_exact(string $from, string $to, array $made, array $expected): void
	{
		foreach ($made as $kontonr) {
			$this->debtorWithPost($kontonr);
		}

		$this->assertSame($expected, $this->printRange($from, $to, $made), 'whole account numbers are compared exactly, not rounded as floats; other account numbers as text');
	}

	/** @return array<string, array{?string, string}> the collation of adresser.kontonr (the database's default, or a Danish ICU collation that sorts punctuation before digits) and the first digit of the case's range */
	public static function collations(): array
	{
		return ['default collation' => [null, '7'], 'Danish ICU collation' => ['da-DK-x-icu', '5']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('collations')]
	public function test_mixed_account_numbers_follow_the_database_text_comparison(?string $collation, string $d): void
	{
		if ($collation !== null) {
			if (!self::one('SELECT collname FROM pg_collation WHERE collname = $1', [$collation])) {
				$this->markTestSkipped("the collation $collation is not installed");
			}
			self::rows("ALTER TABLE adresser ALTER COLUMN kontonr TYPE varchar(30) COLLATE \"$collation\"");
		}
		try {
			// range d00 to e00 (e = d + 1): byte by byte d_1 lies inside it, while an ICU collation sorts it before d00
			$e = (string)((int)$d + 1);
			$made = ["{$d}00", "{$d}50", "{$e}00", "{$d}_1", "{$d}:1", "{$d}@1", "{$d}=1", "{$d}5x"];
			foreach ($made as $kontonr) {
				$this->debtorWithPost($kontonr);
			}
			// the old range, as the database compares text with the column's collation
			$expected = array_column(self::rows(
				"SELECT kontonr FROM adresser WHERE art = 'D' AND kontonr = ANY($1) AND kontonr >= $2 AND kontonr <= $3 ORDER BY kontonr",
				['{' . implode(',', array_map(static fn(string $k) => '"' . $k . '"', $made)) . '}', "{$d}00", "{$e}00"]
			), 'kontonr');
			$this->assertContains("{$d}50", $expected, 'the database sees the whole numbers in the range');

			$this->assertSame($expected, $this->printRange("{$d}00", "{$e}00", $made), 'an account number that is not a whole number is in the range exactly when the database\'s text comparison says so');
		} finally {
			if ($collation !== null) {
				self::rows('ALTER TABLE adresser ALTER COLUMN kontonr TYPE varchar(30) COLLATE "default"');
			}
		}
	}

	public function test_a_single_account_is_printed_as_before(): void
	{
		$this->debtorWithPost('7741');
		$this->debtorWithPost('77410');

		$this->assertSame(['7741'], $this->printRange('7741', '7741', ['7741', '77410']));
	}
}
