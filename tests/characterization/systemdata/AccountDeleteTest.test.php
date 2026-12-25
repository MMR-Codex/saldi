<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Characterization of the account card's delete check and «Slet» action
 * (systemdata/chartOfAccountIncludes/accountDelete.php, used by systemdata/kontokort.php).
 *
 * The database layer is a double: grupper RA gives the fiscal year, transaktioner holds postings by account
 * and date, kontoplan holds id => account number for the year. The double evaluates the date bounds of the
 * transaktioner query itself, so the test pins that the first and last day of the year count (SST-1012).
 *
 * History:
 * 20261112 CL/MMR Created (SST-1012).
 * 20261112 CL/MMR A missing or invalid fiscal year refuses the delete (Codex round 2).
 * 20261112 CL/MMR An account of another fiscal year than the selected one is refused (Codex round 3).
 * 20261225 CL/MMR SST-1280 The double returns kontoplan.primo; an account with an opening balance is refused.
 *                           A primo saved between the read and the delete keeps the account, and the double's delete counts its rows (Codex round 1).
 */
#[RunTestsInSeparateProcesses]
final class AccountDeleteTest extends TestCase
{
	/**
	 * @param array<int, int>               $accounts kontoplan id => kontonr
	 * @param array<int, list<string>>      $postings kontonr => transdates (Y-m-d)
	 * @param array{0:int,1:int,2:int,3:int}|null $year start month, start year, end month, end year; null = no RA row
	 * @param array<int, int>               $accountYears kontoplan id => regnskabsaar (default 1)
	 * @param array<int, string>            $primo kontoplan id => primo (default '0.000')
	 */
	private static function boot(array $accounts, array $postings, ?array $year = [1, 2026, 12, 2026], array $accountYears = [], array $primo = []): void
	{
		$GLOBALS['__accounts'] = $accounts;
		$GLOBALS['__primo'] = $primo;
		$GLOBALS['__primoBeforeDelete'] = [];
		$GLOBALS['__goneBeforeDelete'] = [];
		$GLOBALS['__accountYears'] = $accountYears;
		$GLOBALS['__postings'] = $postings;
		$GLOBALS['__year'] = $year;
		$GLOBALS['__modify'] = [];
		$GLOBALS['__failPostings'] = $GLOBALS['__failPostings'] ?? false;
		eval('
			function db_select($q, $where = "") {
				if (strpos($q, "art=\'RA\'") !== false) {
					if ($GLOBALS["__year"] === null) return (object) ["rows" => []];
					[$sm, $sy, $em, $ey] = $GLOBALS["__year"];
					return (object) ["rows" => [["box1" => $sm, "box2" => $sy, "box3" => $em, "box4" => $ey]]];
				}
				if (preg_match("/from transaktioner where transdate(>=?)\'([0-9-]+)\' and transdate(<=?)\'([0-9-]+)\' and kontonr=\'(-?[0-9]+)\'/", $q, $m)) {
					if ($GLOBALS["__failPostings"]) return false;
					$from = strtotime($m[2]); $to = strtotime($m[4]);
					foreach ($GLOBALS["__postings"][(int) $m[5]] ?? [] as $d) {
						$t = strtotime($d);
						$okFrom = $m[1] === ">=" ? $t >= $from : $t > $from;
						$okTo = $m[3] === "<=" ? $t <= $to : $t < $to;
						if ($okFrom && $okTo) return (object) ["rows" => [["id" => 1]]];
					}
					return (object) ["rows" => []];
				}
				if (preg_match("/select primo from kontoplan where id = (-?[0-9]+)/", $q, $m)) {
					$id = (int) $m[1];
					return (object) ["rows" => isset($GLOBALS["__accounts"][$id]) ? [["primo" => $GLOBALS["__primo"][$id] ?? "0.000"]] : []];
				}
				if (preg_match("/select kontonr, regnskabsaar(?:, primo)? from kontoplan where id = (-?[0-9]+)/", $q, $m)) {
					$id = (int) $m[1];
					$year = $GLOBALS["__accountYears"][$id] ?? 1;
					$primo = $GLOBALS["__primo"][$id] ?? "0.000";
					return (object) ["rows" => isset($GLOBALS["__accounts"][$id]) ? [["kontonr" => $GLOBALS["__accounts"][$id], "regnskabsaar" => $year, "primo" => $primo]] : []];
				}
				if (preg_match("/select id from kontoplan where kontonr >= (-?[0-9]+)/", $q, $m)) {
					$rows = [];
					$left = $GLOBALS["__accounts"];
					asort($left);
					foreach ($left as $id => $nr) if ($nr >= (int) $m[1]) $rows[] = ["id" => $id];
					return (object) ["rows" => $rows];
				}
				return (object) ["rows" => []];
			}
			function db_fetch_array($r) { return is_object($r) ? (array_shift($r->rows) ?? false) : false; }
			function db_modify($q, $where = "", $global = false, $params = null, $returnAffectedRows = false) {
				$GLOBALS["__modify"][] = $q;
				$n = 0;
				if (preg_match("/delete from kontoplan where id = (-?[0-9]+) and regnskabsaar = \'([0-9]+)\'/", $q, $m)) {
					$id = (int) $m[1];
					// a primo saved on the fiscal year card between the read and the delete
					if (isset($GLOBALS["__primoBeforeDelete"][$id])) $GLOBALS["__primo"][$id] = $GLOBALS["__primoBeforeDelete"][$id];
					if (isset($GLOBALS["__goneBeforeDelete"][$id])) unset($GLOBALS["__accounts"][$id]);
					$primoOk = strpos($q, "abs(primo) < 0.005") === false || abs((float) ($GLOBALS["__primo"][$id] ?? 0)) < 0.005;
					if (isset($GLOBALS["__accounts"][$id]) && ($GLOBALS["__accountYears"][$id] ?? 1) === (int) $m[2] && $primoOk) {
						unset($GLOBALS["__accounts"][$id]);
						$n = 1;
					}
				}
				return $returnAffectedRows ? $n : true;
			}
		');
		require dirname(__DIR__, 3) . '/systemdata/chartOfAccountIncludes/accountDelete.php';
	}

	public function testPostingsOnTheFirstAndLastDayOfTheYearCount(): void
	{
		self::boot([10 => 9001, 11 => 9002, 12 => 9003], [9001 => ['2026-01-01'], 9002 => ['2026-12-31'], 9003 => ['2025-12-31', '2027-01-01']]);
		self::assertTrue(accountHasPostingsInYear(9001, 1), 'first day of the year');
		self::assertTrue(accountHasPostingsInYear(9002, 1), 'last day of the year');
		self::assertFalse(accountHasPostingsInYear(9003, 1), 'postings outside the year');
	}

	public function testFiscalYearAcrossNewYearIncludesTheLastDayOfItsEndMonth(): void
	{
		self::boot([10 => 9001, 11 => 9002], [9001 => ['2026-06-30'], 9002 => ['2025-07-01']], [7, 2025, 6, 2026]);
		self::assertTrue(accountHasPostingsInYear(9001, 1), 'last day: 30 June');
		self::assertTrue(accountHasPostingsInYear(9002, 1), 'first day: 1 July');
	}

	public function testFiscalYearAcrossNewYearEndsBeforeTheNextYear(): void
	{
		self::boot([10 => 9001], [9001 => ['2026-07-01', '2025-06-30']], [7, 2025, 6, 2026]);
		self::assertFalse(accountHasPostingsInYear(9001, 1));
	}

	public function testDeleteIsRefusedWhenTheAccountHasPostings(): void
	{
		self::boot([10 => 9001, 11 => 9002], [9001 => ['2026-01-01']]);
		$result = deleteAccountAction(10, 9001, 1);
		self::assertSame(['deleted' => false, 'refusedKontonr' => 9001, 'refusedReason' => 'postings', 'nextId' => 10], $result);
		self::assertSame([], $GLOBALS['__modify'], 'nothing written');
	}

	public function testDeleteRemovesAnAccountWithoutPostingsAndOpensTheNextAccount(): void
	{
		self::boot([10 => 9001, 11 => 9002], []);
		$result = deleteAccountAction(10, 9001, 1);
		self::assertSame(['deleted' => true, 'refusedKontonr' => 0, 'refusedReason' => '', 'nextId' => 11], $result);
		self::assertSame(["delete from kontoplan where id = 10 and regnskabsaar = '1' and (primo is null or abs(primo) < 0.005)"], $GLOBALS['__modify']);
	}

	public function testDeletingTheLastAccountOpensNoAccount(): void
	{
		self::boot([12 => 9003], []);
		$result = deleteAccountAction(12, 9003, 1);
		self::assertSame(['deleted' => true, 'refusedKontonr' => 0, 'refusedReason' => '', 'nextId' => 0], $result);
	}

	public function testTheCheckUsesTheStoredAccountNumberNotThePostedOne(): void
	{
		self::boot([10 => 9001, 11 => 9002], [9001 => ['2026-05-05']]);
		$result = deleteAccountAction(10, 9002, 1);
		self::assertFalse($result['deleted'], 'a hand-made form with another number cannot delete an account with postings');
		self::assertSame(9001, $result['refusedKontonr']);
	}

	public function testAFailedPostingQueryRefusesTheDelete(): void
	{
		// db_select() only alerts on a first error and returns false; that must not read as "no postings"
		$GLOBALS['__failPostings'] = true;
		self::boot([10 => 9001, 11 => 9002], []);
		self::assertNull(accountHasPostingsInYear(9001, 1), 'unknown, not "no postings"');
		$result = deleteAccountAction(10, 9001, 1);
		self::assertFalse($result['deleted']);
		self::assertSame([], $GLOBALS['__modify'], 'nothing written');
	}

	public function testAMissingFiscalYearRefusesTheDelete(): void
	{
		self::boot([10 => 9001, 11 => 9002], [9001 => ['2026-01-01']], null);
		self::assertNull(accountHasPostingsInYear(9001, 1), 'unknown, not "no postings"');
		$result = deleteAccountAction(10, 9001, 1);
		self::assertSame(['deleted' => false, 'refusedKontonr' => 9001, 'refusedReason' => 'year', 'nextId' => 10], $result);
		self::assertSame([], $GLOBALS['__modify'], 'nothing written');
	}

	public function testAnInvalidFiscalYearRefusesTheDelete(): void
	{
		self::boot([10 => 9001], [], [13, 2026, 0, 2026]);
		self::assertNull(accountHasPostingsInYear(9001, 1));
		$result = deleteAccountAction(10, 9001, 1);
		self::assertFalse($result['deleted']);
		self::assertSame('year', $result['refusedReason']);
		self::assertSame([], $GLOBALS['__modify']);
	}

	public function testAFiscalYearEndingBeforeItStartsRefusesTheDelete(): void
	{
		self::boot([10 => 9001], [], [7, 2026, 6, 2026]);
		self::assertNull(accountHasPostingsInYear(9001, 1));
		self::assertSame('year', deleteAccountAction(10, 9001, 1)['refusedReason']);
	}

	public function testAnUnknownAccountIdDeletesNothing(): void
	{
		self::boot([11 => 9002], []);
		$result = deleteAccountAction(99, 9001, 1);
		self::assertSame(['deleted' => false, 'refusedKontonr' => 0, 'refusedReason' => '', 'nextId' => 11], $result);
		self::assertSame([], $GLOBALS['__modify']);
	}

	public function testAnAccountOfAnotherFiscalYearIsRefusedEvenIfTheSelectedYearHasNoPostings(): void
	{
		// account id 10 belongs to year 1 and has a posting on its first day; the session has selected year 2
		self::boot([10 => 9001, 20 => 9001], [9001 => ['2026-01-01']], [1, 2027, 12, 2027], [10 => 1, 20 => 2]);
		$result = deleteAccountAction(10, 9001, 2);
		self::assertFalse($result['deleted']);
		self::assertSame('otheryear', $result['refusedReason']);
		self::assertSame(9001, $result['refusedKontonr']);
		self::assertSame([], $GLOBALS['__modify'], 'nothing written');
		self::assertArrayHasKey(10, $GLOBALS['__accounts'], 'the year-1 account is kept');
	}

	public function testAnAccountOfTheSelectedYearIsDeletedOnlyInThatYear(): void
	{
		self::boot([20 => 9001], [9001 => ['2026-01-01']], [1, 2027, 12, 2027], [20 => 2]);
		$result = deleteAccountAction(20, 9001, 2);
		self::assertTrue($result['deleted']);
		self::assertSame(["delete from kontoplan where id = 20 and regnskabsaar = '2' and (primo is null or abs(primo) < 0.005)"], $GLOBALS['__modify']);
	}

	public function testDeleteIsRefusedWhenTheAccountHasAnOpeningBalance(): void
	{
		// no postings in the year, but primo 500: deleting it would leave the year's opening balances at -500
		self::boot([10 => 9001, 11 => 9002], [], [1, 2026, 12, 2026], [], [10 => '500.000']);
		$result = deleteAccountAction(10, 9001, 1);
		self::assertSame(['deleted' => false, 'refusedKontonr' => 9001, 'refusedReason' => 'primo', 'nextId' => 10], $result);
		self::assertSame([], $GLOBALS['__modify'], 'nothing written');
		self::assertArrayHasKey(10, $GLOBALS['__accounts'], 'the account is kept');
	}

	public function testANegativeOpeningBalanceRefusesTheDeleteToo(): void
	{
		self::boot([10 => 9001], [], [1, 2026, 12, 2026], [], [10 => '-0.010']);
		self::assertSame('primo', deleteAccountAction(10, 9001, 1)['refusedReason']);
		self::assertSame([], $GLOBALS['__modify']);
	}

	public function testOpeningBalanceCheck(): void
	{
		self::boot([], []);
		self::assertTrue(accountHasOpeningBalance('500.000'));
		self::assertTrue(accountHasOpeningBalance('-0.010'));
		self::assertFalse(accountHasOpeningBalance('0.000'));
		self::assertFalse(accountHasOpeningBalance(null), 'no primo stored');
		self::assertFalse(accountHasOpeningBalance('0.001'), 'less than half an øre is no balance');
	}

	public function testAnOpeningBalanceSavedBeforeTheDeleteRunsKeepsTheAccount(): void
	{
		// primo was 0 when the account was read; the fiscal year card commits 500 before the delete gets the row
		self::boot([10 => 9001, 11 => 9002], [], [1, 2026, 12, 2026], [], [10 => '0.000']);
		$GLOBALS['__primoBeforeDelete'] = [10 => '500.000'];
		$result = deleteAccountAction(10, 9001, 1);
		self::assertSame(['deleted' => false, 'refusedKontonr' => 9001, 'refusedReason' => 'primo', 'nextId' => 10], $result);
		self::assertArrayHasKey(10, $GLOBALS['__accounts'], 'the account is kept');
	}

	public function testAnAccountDeletedMeanwhileIsNotReportedAsDeletedHere(): void
	{
		// another request deletes the account after the read: this delete finds no row
		self::boot([10 => 9001, 11 => 9002], []);
		$GLOBALS['__goneBeforeDelete'] = [10 => true];
		$result = deleteAccountAction(10, 9001, 1);
		self::assertSame(['deleted' => false, 'refusedKontonr' => 0, 'refusedReason' => '', 'nextId' => 11], $result);
	}
}
