<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- includes/opdat_func/costPriceHistoryIndex.php --- ver 5.1.1 --- 2026-12-23 ---
// LICENSE
//
// This program is free software. You can redistribute it and / or
// modify it under the terms of the GNU General Public License (GPL)
// which is published by The Free Software Foundation; either in version 2
// of this license or later version of your choice.
// However, respect the following:
//
// It is forbidden to use this program in competition with Saldi.DK ApS
// or other proprietor of the program without prior written agreement.
//
// The program is published with the hope that it will be beneficial,
// but WITHOUT ANY KIND OF CLAIM OR WARRANTY. See
// GNU General Public License for more details.
//
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261211 CL/MMR SST-1088 Review (PR #1275): kostpriser_vare_id_transdate_idx added once, called from betweenUpdates.php.
// 20261223 CL/MMR SST-1088 Review (PR #1275): PostgreSQL waits at most 30 s for the lock, as MySQL does ('busy'), and 'added' only when the index is there afterwards ('failed' otherwise).
// 20261223 CL/MMR SST-1088 Codex round 19: a CREATE INDEX that throws (mysqli) is logged and gives 'failed', so the login goes on.

require_once __DIR__ . '/databaseDialect.php';

if (!function_exists('addCostPriceHistoryIndex')) {
	/**
	 * Adds kostpriser_vare_id_transdate_idx on kostpriser (vare_id, transdate). The cost price history is read by item
	 * and date (lager/productsIncludes/updateProductPrice.php on every cost change, lager/rapport.php per item).
	 * includes/opdat_5.0.php made the index, but a company created at 5.1.0 or later never runs that file, and
	 * includes/opretfunc.php only creates it for companies made after this change.
	 *
	 * Runs at every login until the index is there (one lookup when it is). Two first logins at once: one creates
	 * it under a per-database lock, the other finds it once it holds the lock. A login waits at most $waitSeconds for
	 * the lock, so it never hangs behind a CREATE INDEX that itself waits on an open transaction.
	 *
	 * @param string $dbType $db_type from includes/connect.php ('postgresql', 'mysql' or 'mysqli').
	 * @param int $waitSeconds How long to wait for the lock (tests use less).
	 * @return string 'present', 'added', 'busy' (the lock was not granted in time) or 'failed' (CREATE INDEX ran, but
	 *                the index is not there; the error is logged). After 'busy' or 'failed' the next login tries again.
	 */
	function addCostPriceHistoryIndex($dbType, $waitSeconds = 30) {
		$dbType = (string) $dbType;
		$waitSeconds = max(0, (int) $waitSeconds);
		$index = 'kostpriser_vare_id_transdate_idx';
		$present = function () use ($dbType, $index) {
			return (bool) db_fetch_array(db_select(opdat_index_query($dbType, 'kostpriser', $index), __FILE__ . " linje " . __LINE__));
		};
		if ($present()) {
			return 'present';
		}
		if (opdat_is_mysql($dbType)) {
			// GET_LOCK is server-wide, so the name carries the database.
			$lockName = "CONCAT('saldi:kostpriser_idx:', MD5(DATABASE()))";
			$locked = db_fetch_array(db_select("SELECT GET_LOCK($lockName, $waitSeconds) AS acquired", __FILE__ . " linje " . __LINE__));
			if ((int) ifset($locked, 'acquired', 0) !== 1) {
				return 'busy';
			}
			$unlock = "SELECT RELEASE_LOCK($lockName)";
		} else {
			// Advisory locks are per database. Two logins creating the same index at once would collide in the catalog.
			// pg_advisory_lock() has no timeout, so the lock is tried until the deadline, as GET_LOCK() waits above.
			$deadline = microtime(true) + $waitSeconds;
			while (true) {
				$locked = db_fetch_array(db_select("SELECT pg_try_advisory_lock(hashtext('saldi_kostpriser_idx')) AS acquired", __FILE__ . " linje " . __LINE__));
				$acquired = ifset($locked, 'acquired', 'f');
				if ($acquired === true || $acquired === 't') {
					break;
				}
				if (microtime(true) >= $deadline) {
					return 'busy';
				}
				usleep(200000);
			}
			$unlock = "SELECT pg_advisory_unlock(hashtext('saldi_kostpriser_idx'))";
		}
		try {
			// Another login may have created it while this one waited for the lock.
			if ($present()) {
				return 'present';
			}
			// MySQL has no CREATE INDEX IF NOT EXISTS; the lock and the lookup above stand in for it.
			// db_modify() logs a failed write from an includes/opdat* file and returns normally on PostgreSQL, but mysqli
			// throws (e.g. "Lock wait timeout exceeded" while a transaction reads kostpriser). Either way the login goes on
			// and the index is looked up again; the next login tries again when it is missing.
			try {
				db_modify("CREATE INDEX $index ON kostpriser (vare_id, transdate)", __FILE__ . " linje " . __LINE__);
			} catch (\Exception $e) {
				error_log("SALDI opdat: CREATE INDEX $index failed (" . __FILE__ . "): " . get_class($e) . ': ' . $e->getMessage());
			}
			return $present() ? 'added' : 'failed';
		} finally {
			db_select($unlock, __FILE__ . " linje " . __LINE__);
		}
	}
}
