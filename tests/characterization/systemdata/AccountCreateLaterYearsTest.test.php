<?php
// tests/characterization/systemdata/AccountCreateLaterYearsTest.test.php
//
// Gem of a new account on the account card (systemdata/kontokort.php, saveAccountCard() in
// systemdata/chartOfAccountIncludes/accountSave.php) while an earlier fiscal year is selected: the account is created
// in that year and in every later year that lacks it. Run as the browser posts it, in a fresh test installation with a
// second, later fiscal year.
//
// History:
// 20261225 CL/MMR SST-1283 Created: the later year gets the same VAT code and Konto (fra)/(til) as the selected year.
//                 A heading or sum account made from an income account's card (new number, type H or Z, the old VAT code still posted) gets no VAT code in any year (Codex round 1).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class AccountCreateLaterYearsTest extends CharacterizationTestCase
{
	private static int $later;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		$y = self::$regnaar;
		self::$later = $y + 1;
		$ra = self::one("SELECT box1, box2, box3, box4 FROM grupper WHERE art = 'RA' AND kodenr = $1", [(string)$y]);
		self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, kode, box1, box2, box3, box4, box5, box10) VALUES ('chartest later', 'RA', $1, '', $2, $3, $4, $5, 'on', '')",
			[(string)self::$later, $ra['box1'], (string)((int)$ra['box2'] + 1), $ra['box3'], (string)((int)$ra['box4'] + 1)]);
		self::rows("INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, moms, fra_kto, til_kto, lukket, primo, regnskabsaar, genvej, valuta, valutakurs) SELECT kontonr, beskrivelse, kontotype, moms, fra_kto, til_kto, lukket, 0, $1, genvej, valuta, valutakurs FROM kontoplan WHERE regnskabsaar = $2",
			[(string)self::$later, $y]);
	}

	/** Gem on the card of a new account; the session's fiscal year is the earlier one. */
	private static function save(array $fields): void
	{
		$body = http_build_query($fields + ['id' => '', 'gem' => 'Gem', 'lukket' => '', 'genvej' => '', 'map_to' => '0']);
		$res = CharacterizationEnv::runChild(__DIR__ . '/../support/run_account_delete_page.php', ['systemdata/kontokort.php', '', $body, CharacterizationEnv::sessionId()]);
		self::assertSame(0, $res['exit'], $res['stderr']);
	}

	/** @return array<int, array{moms:?string, fra_kto:?string, til_kto:?string}> regnskabsaar => row */
	private static function byYear(int $kontonr): array
	{
		$out = [];
		foreach (self::rows('SELECT regnskabsaar, moms, fra_kto, til_kto FROM kontoplan WHERE kontonr = $1 ORDER BY regnskabsaar', [$kontonr]) as $r) {
			$out[(int)$r['regnskabsaar']] = $r;
		}
		return $out;
	}

	public function testAnIncomeAccountGetsItsVatCodeInTheLaterYear(): void
	{
		$moms = self::one("SELECT moms FROM kontoplan WHERE regnskabsaar = $1 AND kontotype = 'D' AND moms LIKE 'S%' LIMIT 1", [self::$regnaar])['moms'];
		self::save(['kontonr' => '99001', 'beskrivelse' => 'chartest income', 'kontotype' => 'D', 'moms' => $moms]);
		$rows = self::byYear(99001);
		self::assertSame([self::$regnaar, self::$later], array_keys($rows), 'created in both years');
		self::assertSame($moms, $rows[self::$regnaar]['moms']);
		self::assertSame($moms, $rows[self::$later]['moms'], 'the later year has the VAT code too');
	}

	public function testASumAccountGetsItsRangeInTheLaterYear(): void
	{
		self::save(['kontonr' => '99009', 'beskrivelse' => 'chartest sum', 'kontotype' => 'Z', 'fra_kto' => '1000']);
		$rows = self::byYear(99009);
		self::assertSame(['1000', '99009'], [$rows[self::$regnaar]['fra_kto'], $rows[self::$regnaar]['til_kto']]);
		self::assertSame(['1000', '99009'], [$rows[self::$later]['fra_kto'], $rows[self::$later]['til_kto']], 'the later year sums the same range');
	}

	public function testAnAccountThatExistsInTheLaterYearIsLeftAlone(): void
	{
		self::rows("INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, moms, primo, regnskabsaar, genvej, valuta, valutakurs) VALUES (99011, 'chartest kept', 'D', '', 0, $1, '', 0, 100)", [(string)self::$later]);
		$moms = self::one("SELECT moms FROM kontoplan WHERE regnskabsaar = $1 AND kontotype = 'D' AND moms LIKE 'S%' LIMIT 1", [self::$regnaar])['moms'];
		self::save(['kontonr' => '99011', 'beskrivelse' => 'chartest new', 'kontotype' => 'D', 'moms' => $moms]);
		$later = self::one('SELECT beskrivelse, moms FROM kontoplan WHERE kontonr = 99011 AND regnskabsaar = $1', [(string)self::$later]);
		self::assertSame(['chartest kept', ''], [$later['beskrivelse'], $later['moms']], 'the later year\'s own account is not changed');
	}

	public function testAHeadingOrSumMadeFromAnIncomeAccountsCardGetsNoVatCode(): void
	{
		// the card of an income account with a VAT code: the number and the type are changed, the VAT select still posts S..
		$source = self::one("SELECT id, kontonr, moms FROM kontoplan WHERE regnskabsaar = $1 AND kontotype = 'D' AND moms LIKE 'S%' ORDER BY kontonr LIMIT 1", [self::$regnaar]);
		self::save(['id' => $source['id'], 'kontonr' => '99201', 'beskrivelse' => 'chartest heading', 'kontotype' => 'H', 'moms' => $source['moms']]);
		self::save(['id' => $source['id'], 'kontonr' => '99202', 'beskrivelse' => 'chartest sum', 'kontotype' => 'Z', 'moms' => $source['moms'], 'fra_kto' => '1000']);
		foreach ([99201, 99202] as $nr) {
			$rows = self::byYear($nr);
			self::assertSame([self::$regnaar, self::$later], array_keys($rows), "$nr created in both years");
			foreach ($rows as $year => $row) {
				self::assertSame('', (string)$row['moms'], "$nr has no VAT code in year $year");
			}
		}
		$sum = self::byYear(99202);
		self::assertSame(['1000', '99202'], [$sum[self::$later]['fra_kto'], $sum[self::$later]['til_kto']], 'the sum range is kept');
		self::assertSame($source['moms'], self::one('SELECT moms FROM kontoplan WHERE id = $1', [$source['id']])['moms'], 'the income account is unchanged');
	}
}
