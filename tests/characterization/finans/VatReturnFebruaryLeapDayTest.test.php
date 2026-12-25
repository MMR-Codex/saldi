<?php
// tests/characterization/finans/VatReturnFebruaryLeapDayTest.test.php
//
// Finans > Rapporter > Momsangivelse (finans/rapport_includes/momsangivelse.php) for February in a fiscal year from
// February to January, run through finans/rapport.php as the report form posts it, in a fresh test installation.
// February lies in the year before the fiscal year's last year, so its last day must be found in that year.
//
// History:
// 20261225 CL/MMR SST-1282 Created: February ends on the 28th in a year without a leap day and on the 29th in a leap year.
//                 The report helper documents its returned array shape (Codex round 1).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class VatReturnFebruaryLeapDayTest extends CharacterizationTestCase
{
	/** A fiscal year from February $startYear to January $startYear + 1 with a copy of the chart of accounts. */
	private static function februaryYear(int $kodenr, int $startYear): void
	{
		$endYear = $startYear + 1;
		self::rows("INSERT INTO grupper (beskrivelse, art, kodenr, kode, box1, box2, box3, box4, box5, box10) VALUES ('chartest feb-jan', 'RA', $1, '', '02', $2, '01', $3, 'on', '')", [(string)$kodenr, (string)$startYear, (string)$endYear]);
		self::rows("INSERT INTO kontoplan (kontonr, beskrivelse, kontotype, moms, fra_kto, til_kto, lukket, primo, regnskabsaar, genvej, valuta, valutakurs) SELECT kontonr, beskrivelse, kontotype, moms, fra_kto, til_kto, lukket, 0, $1, genvej, valuta, valutakurs FROM kontoplan WHERE regnskabsaar = $2", [(string)$kodenr, self::$regnaar]);
	}

	/**
	 * The VAT report for February $year of fiscal year $kodenr, days 1 to 31 as the form offers them.
	 *
	 * @return array{exit:int, stdout:string, stderr:string} the child run of finans/rapport.php (CharacterizationTestCase::runChild())
	 */
	private static function februaryReport(int $kodenr, int $year): array
	{
		$form = ['regnaar' => (string)$kodenr, 'rapportart' => 'momsangivelse', 'maaned_fra' => "$year|2", 'dato_fra' => '1',
			'maaned_til' => "$year|2", 'dato_til' => '31', 'submit' => ' OK '];
		return self::runChild('run_finans_rapport_page.php', [CharacterizationEnv::sessionId(), '', http_build_query($form)]);
	}

	/** dato_til of the report's Tilbage link: the last day of the period the report used. */
	private static function lastDay(string $html): ?int
	{
		return preg_match('/dato_til=(\d+)(?:&|&amp;)maaned_til=/', $html, $m) ? (int)$m[1] : null;
	}

	public function testFebruaryBeforeALeapYearEndsOnThe28th(): void
	{
		self::februaryYear(90, 2023);
		$res = self::februaryReport(90, 2023);
		self::assertStringNotContainsString('Uforudset', $res['stdout'], 'no failed query for 29 February 2023');
		self::assertSame(28, self::lastDay($res['stdout']));
	}

	public function testFebruaryOfALeapYearEndsOnThe29th(): void
	{
		self::februaryYear(91, 2024);
		$range = self::one("SELECT box1 FROM grupper WHERE art = 'MR' ORDER BY id LIMIT 1");
		$konto = self::one("SELECT kontonr FROM kontoplan WHERE regnskabsaar = 91 AND kontonr >= $1 AND kontotype IN ('D', 'S') ORDER BY kontonr LIMIT 1", [(int)$range['box1']]);
		self::rows("INSERT INTO transaktioner (kontonr, bilag, transdate, beskrivelse, debet, kredit, faktura, kladde_id, logdate, logtime, projekt, ansat, ordre_id) VALUES ($1, 1, '2024-02-29', 'chartest leap day', 0, 4321, '', 0, CURRENT_DATE, '00:00', '', 0, 0)", [$konto['kontonr']]);
		$res = self::februaryReport(91, 2024);
		self::assertStringNotContainsString('Uforudset', $res['stdout']);
		self::assertSame(29, self::lastDay($res['stdout']));
		self::assertStringContainsString('4.321,00', $res['stdout'], 'the posting of 29 February is in the report (shown in whole kroner)');
	}
}
