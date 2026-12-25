<?php
// tests/characterization/systemdata/AccountDeletePrimoPageTest.test.php
//
// «Slet» on the account card (systemdata/kontokort.php) for an account with an opening balance (kontoplan.primo)
// but no postings in the fiscal year, run as the browser posts it in a fresh test installation.
//
// History:
// 20261225 CL/MMR SST-1280 Created: the account and its opening balance are kept, so the year's primo still adds up to 0.
//                 A primo committed by another connection while Slet waits for the row keeps the account too (Codex round 1).
//                 The wait is observed from the test's autocommit connection (fresh activity on every poll), and the child's output is reported on failure (Codex round 2).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class AccountDeletePrimoPageTest extends CharacterizationTestCase
{
	/** Two status accounts of the year without postings, with primo 500 and -500. */
	private static function accountsWithPrimo(): array
	{
		$y = self::$regnaar;
		$acc = self::rows("SELECT k.id, k.kontonr FROM kontoplan k WHERE k.regnskabsaar = $y AND k.kontotype = 'S' AND NOT EXISTS (SELECT 1 FROM transaktioner t WHERE t.kontonr = k.kontonr) ORDER BY k.kontonr DESC LIMIT 2");
		self::assertCount(2, $acc, 'two status accounts without postings');
		CharacterizationEnv::rows(self::$tenant, 'UPDATE kontoplan SET primo = 500 WHERE id = $1', [$acc[0]['id']]);
		CharacterizationEnv::rows(self::$tenant, 'UPDATE kontoplan SET primo = -500 WHERE id = $1', [$acc[1]['id']]);
		return $acc;
	}

	private static function primoSum(): float
	{
		return (float)self::one('SELECT coalesce(sum(primo), 0) AS s FROM kontoplan WHERE regnskabsaar = $1', [self::$regnaar])['s'];
	}

	private static function post(string $page, string $query, array $body): array
	{
		$res = CharacterizationEnv::runChild(__DIR__ . '/../support/run_account_delete_page.php', [$page, $query, http_build_query($body), CharacterizationEnv::sessionId()]);
		self::assertSame(0, $res['exit'], $res['stderr']);
		return $res;
	}

	public function testSletKeepsAnAccountWithAnOpeningBalance(): void
	{
		$acc = self::accountsWithPrimo();
		self::assertEqualsWithDelta(0.0, self::primoSum(), 0.001, 'primo adds up to 0 before');
		self::post('systemdata/kontokort.php', 'id=' . $acc[0]['id'], ['id' => $acc[0]['id'], 'kontonr' => $acc[0]['kontonr'], 'slet' => 'Slet']);
		$row = self::one('SELECT primo FROM kontoplan WHERE id = $1', [$acc[0]['id']]);
		self::assertNotNull($row, 'the account is kept');
		self::assertEqualsWithDelta(500.0, (float)$row['primo'], 0.001, 'with its opening balance');
		self::assertEqualsWithDelta(0.0, self::primoSum(), 0.001, 'primo still adds up to 0');
		CharacterizationEnv::rows(self::$tenant, 'UPDATE kontoplan SET primo = 0 WHERE id IN ($1, $2)', [$acc[0]['id'], $acc[1]['id']]);
	}

	public function testSletStillDeletesAnAccountWithoutOpeningBalanceOrPostings(): void
	{
		$y = self::$regnaar;
		$acc = self::rows("SELECT k.id, k.kontonr FROM kontoplan k WHERE k.regnskabsaar = $y AND k.kontotype = 'S' AND (k.primo IS NULL OR k.primo = 0) AND NOT EXISTS (SELECT 1 FROM transaktioner t WHERE t.kontonr = k.kontonr) ORDER BY k.kontonr DESC LIMIT 1");
		self::post('systemdata/kontokort.php', 'id=' . $acc[0]['id'], ['id' => $acc[0]['id'], 'kontonr' => $acc[0]['kontonr'], 'slet' => 'Slet']);
		self::assertNull(self::one('SELECT id FROM kontoplan WHERE id = $1', [$acc[0]['id']]), 'deleted as before');
	}

	public function testAPrimoCommittedWhileSletWaitsKeepsTheAccount(): void
	{
		$y = self::$regnaar;
		$acc = self::rows("SELECT k.id, k.kontonr FROM kontoplan k WHERE k.regnskabsaar = $y AND k.kontotype = 'S' AND (k.primo IS NULL OR k.primo = 0) AND NOT EXISTS (SELECT 1 FROM transaktioner t WHERE t.kontonr = k.kontonr) ORDER BY k.kontonr DESC LIMIT 2");
		self::assertCount(2, $acc);
		// open the card once first, so the session's first-request writes (user settings) are done before the race
		self::post('systemdata/kontokort.php', 'id=' . $acc[0]['id'], []);
		// connection A: the fiscal year card saves +500/-500 in one transaction and holds the rows
		$a = CharacterizationEnv::connect(CharacterizationEnv::testDb());
		$aPid = (int)pg_fetch_assoc(pg_query($a, 'SELECT pg_backend_pid() AS pid'))['pid'];
		pg_query($a, 'BEGIN');
		pg_query_params($a, 'UPDATE kontoplan SET primo = 500 WHERE id = $1', [$acc[0]['id']]);
		pg_query_params($a, 'UPDATE kontoplan SET primo = -500 WHERE id = $1', [$acc[1]['id']]);
		$aOpen = true;
		$errFile = tmpfile();
		$proc = null;
		$stdout = '';
		$waiting = '';
		try {
			// request B: Slet, which reads primo 0 and then waits for the row in its delete
			$body = http_build_query(['id' => $acc[0]['id'], 'kontonr' => $acc[0]['kontonr'], 'slet' => 'Slet']);
			$cmd = [PHP_BINARY, __DIR__ . '/../support/run_account_delete_page.php', 'systemdata/kontokort.php', 'id=' . $acc[0]['id'], $body, CharacterizationEnv::sessionId()];
			$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errFile], $pipes);
			self::assertIsResource($proc);
			fclose($pipes[0]);
			// observe from the test's own autocommit connection: each query sees fresh activity, unlike a query inside A's transaction
			for ($i = 0; $i < 1800 && $waiting === ''; $i++) {
				usleep(100000);
				$r = CharacterizationEnv::one(self::$tenant, "SELECT string_agg(query, ' | ') AS q FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND $1 = ANY (pg_blocking_pids(pid)) AND query ILIKE '%kontoplan%'", [$aPid]);
				$waiting = (string)($r['q'] ?? '');
				if ($waiting === '' && !proc_get_status($proc)['running']) {
					break; // the child ended without waiting for A
				}
			}
			pg_query($a, 'COMMIT');
			$aOpen = false;
			$stdout = (string)stream_get_contents($pipes[1]);
			fclose($pipes[1]);
			$exit = proc_close($proc);
			$proc = null;
		} finally {
			if ($aOpen) {
				pg_query($a, 'ROLLBACK');
			}
			pg_close($a);
			if (is_resource($proc)) {
				proc_terminate($proc);
				proc_close($proc);
			}
			rewind($errFile);
			$stderr = (string)stream_get_contents($errFile);
			fclose($errFile);
		}
		$diag = "child stdout: $stdout\nchild stderr: " . substr($stderr, -2000);
		self::assertSame(0, $exit, $diag);
		self::assertNotSame('', $waiting, "Slet never waited for the account row held by the fiscal year card\n$diag");
		$row = self::one('SELECT primo FROM kontoplan WHERE id = $1', [$acc[0]['id']]);
		self::assertNotNull($row, "the account is kept\n$diag");
		self::assertEqualsWithDelta(500.0, (float)$row['primo'], 0.001);
		self::assertEqualsWithDelta(0.0, self::primoSum(), 0.001, 'primo still adds up to 0');
		CharacterizationEnv::rows(self::$tenant, 'UPDATE kontoplan SET primo = 0 WHERE id IN ($1, $2)', [$acc[0]['id'], $acc[1]['id']]);
	}
}
