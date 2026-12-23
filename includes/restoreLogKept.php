<?php
// ---- includes/restoreLogKept.php --- ver 5.1.1 --- 2026.12.22 ---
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
// 20261218 CL/MMR SST-1113 Created: putting the replaced database's activity log rows back after a restore (moved from admin/restore.php restore_log_putback()), and the import of the rows a restore kept in temp/<db>/audit_log_kept_*.json because the restored ledger had no audit_log yet.
//                 The kept rows go into audit_log at the next login, once includes/betweenUpdates.php has made the table (index/login.php).
//                 A row counts as there only with the same content, and each row of audit_log stands for one row of the file, so a file can be read again after a stop half way and equal entries go in once each.
//                 A read file is renamed *.imported, one that is not a list of activity log rows *.unreadable, and two logins at the same time do not both read the same file.
//                 The columns are read through an alias (restore_log_columns()), as MySQL 8 answers information_schema in capitals.
//                 The content is compared column by column, and a kept file must be a JSON list of objects (restore_log_json_rows()).
// 20261220 CL/MMR SST-1113 Review (Saul 19/12): the kept files live in temp/restore_log/<db>, a folder only the restore writes to (restore_log_kept_dir()).
//                 A kept file is written in UTF-8 whatever the connection's encoding (a LATIN9 «Søren» stays «Søren»), and its rows are turned back into the connection's encoding before they go in (restore_log_charset()).
//                 A kept file is written under a .tmp name and renamed .json when it is complete, so a login never reads half a file (restore_log_keep_file()).
//                 The id sequence is set past the rows put in also when an insert fails half way, so the next entry of the activity log gets a free id.
//                 A file imported more than 30 days ago is removed at the next import, and the folder gets a .htaccess that refuses web access (as temp/backup).
//                 MySQL's latin1 is read as Windows-1252 (the euro sign and quotation marks), and a file with text the connection's encoding cannot hold is not imported and stays (restore_log_rows_fit()) (Codex).
// 20261222 CL/SZ SST-1113 Review of PR #1506: the rows go in with db_escape_string(..., false), as their text is in the connection's encoding already.
//                One login imports a ledger's kept files at a time (temp/restore_log/<db>/.import.lock), so two logins never put the same row in twice.

if (!defined('RESTORE_LOG_IMPORTED_TTL')) define('RESTORE_LOG_IMPORTED_TTL', 30 * 86400); // an imported file is kept 30 days, then removed

if (!function_exists('restore_log_kept_dir')) {
	/**
	 * The folder of a ledger's kept activity log files: temp/restore_log/<db>. Only the restore writes there
	 * (restore_log_keep_file()) and only the login's import reads it (restore_log_import_kept()), apart from temp/<db>,
	 * which other pages write and clear.
	 */
	function restore_log_kept_dir($db) {
		return dirname(__DIR__) . '/temp/restore_log/' . basename((string) $db);
	}
}

if (!function_exists('restore_log_charset')) {
	/**
	 * The encoding of the connection's text when it is not UTF-8 (includes/db_query.php: PostgreSQL LATIN9, MySQL latin1),
	 * as mb_convert_encoding() names it; null on a UTF-8 connection. MySQL's latin1 is Windows-1252 (0x80 is the euro sign,
	 * 0x93/0x94 quotation marks), as MySQL itself turns it into utf8mb4; PostgreSQL's LATIN9 is ISO-8859-15.
	 */
	function restore_log_charset() {
		global $db_encode, $db_type;
		if ($db_encode === 'UTF8') return null;
		return in_array($db_type, array('mysql', 'mysqli'), true) ? 'Windows-1252' : 'ISO-8859-15';
	}
}

if (!function_exists('restore_log_rows_recode')) {
	/**
	 * The rows with every text value turned from encoding $from into $to (numbers and NULL as they are).
	 *
	 * @param array<int, array<string, string|int|float|bool|null>> $rows
	 * @return array<int, array<string, string|int|float|bool|null>>
	 */
	function restore_log_rows_recode(array $rows, $from, $to) {
		foreach ($rows as $i => $row) {
			foreach ($row as $col => $value) {
				if (is_string($value)) $rows[$i][$col] = mb_convert_encoding($value, $to, $from);
			}
		}
		return $rows;
	}
}

if (!function_exists('restore_log_rows_fit')) {
	/**
	 * Whether every text of rows read from a kept file (UTF-8) can be written over the connection unchanged: turned into
	 * the connection's encoding and back it is the same text. Always true on a UTF-8 connection.
	 *
	 * @param array<int, array<string, string|int|float|bool|null>> $rows
	 */
	function restore_log_rows_fit(array $rows) {
		$charset = restore_log_charset();
		if ($charset === null) return true;
		return restore_log_rows_recode(restore_log_rows_recode($rows, 'UTF-8', $charset), $charset, 'UTF-8') === $rows;
	}
}

if (!function_exists('restore_log_keep_file')) {
	/**
	 * Keeps activity log rows in $dir/audit_log_kept_<time>_<random>.json until the ledger has audit_log, as a JSON list in
	 * UTF-8 (text in the connection's encoding is turned into UTF-8 first). The file is written under a .tmp name the
	 * import does not read and renamed .json when it is complete. The folder gets a .htaccess that refuses web access.
	 *
	 * @param string $dir the ledger's folder of kept files (restore_log_kept_dir())
	 * @param array<int, array<string, string|int|float|bool|null>> $rows the rows as restore_log_snapshot() read them
	 * @return string|null the file, or null when it could not be written
	 */
	function restore_log_keep_file($dir, array $rows) {
		$dir = rtrim((string) $dir, '/');
		$charset = restore_log_charset();
		if ($charset !== null) $rows = restore_log_rows_recode($rows, $charset, 'UTF-8');
		$json = json_encode(array_values($rows));
		if ($json === false) return null;
		if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) return null;
		// temp is served by the web server: no web access to the rows where the server reads .htaccess (as temp/backup, admin/backup.php)
		if (!file_exists($dir . '/.htaccess') && file_put_contents($dir . '/.htaccess', "Require all denied\n") === false) {
			error_log("restoreLogKept.php: $dir/.htaccess could not be written");
		}
		$name = $dir . '/audit_log_kept_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));   // two restores in the same second keep a file each
		if (file_put_contents($name . '.tmp', $json) !== strlen($json) || !rename($name . '.tmp', $name . '.json')) {
			if (is_file($name . '.tmp')) unlink($name . '.tmp');
			return null;
		}
		return $name . '.json';
	}
}

if (!function_exists('restore_log_insert_rows')) {
	/**
	 * The columns of the current ledger's audit_log. The name is read through an alias: MySQL 8 answers information_schema's
	 * columns in capitals (COLUMN_NAME), PostgreSQL and MariaDB in lower case.
	 *
	 * @return array<string, true>
	 */
	function restore_log_columns() {
		$cols = array();
		$q = db_select("select column_name as col from information_schema.columns where table_name = 'audit_log' " . saldi_schema_filter(), __FILE__ . " linje " . __LINE__);
		while ($r = db_fetch_array($q)) {
			$cols[strtolower((string) ifset($r, 'col', ''))] = true;
		}
		unset($cols['']);
		return $cols;
	}

	/**
	 * Whether $rows is a list of activity log rows restore_log_insert_rows() can put in: each a map from column name to a
	 * text, number or NULL, with an action (handling). A kept file is checked first with restore_log_json_rows().
	 */
	function restore_log_rows_valid($rows) {
		if (!is_array($rows) || !array_is_list($rows)) return false;
		foreach ($rows as $row) {
			if (!is_array($row) || !isset($row['handling']) || !is_scalar($row['handling']) || (string) $row['handling'] === '') return false;
			foreach ($row as $col => $value) {
				if (!is_string($col) || !preg_match('/^[a-z_][a-z0-9_]*$/', $col) || ($value !== null && !is_scalar($value))) return false;
			}
		}
		return true;
	}

	/**
	 * The rows of a kept file: a JSON list (not an object) of JSON objects, as restore_log_putback() writes it.
	 * Decoded to arrays the difference between a list and an object (also {} and an object with numeric keys) is gone, so
	 * it is read from the objects first.
	 *
	 * @return array<int, array<string, mixed>>|null null when the text is not such a list
	 */
	function restore_log_json_rows($json) {
		$top = json_decode((string) $json);
		if (!is_array($top)) return null;
		foreach ($top as $row) {
			if (!is_object($row)) return null;
		}
		$rows = json_decode((string) $json, true);
		return (is_array($rows) && array_is_list($rows)) ? $rows : null;
	}

	/**
	 * Activity log rows of a replaced database into the current ledger's audit_log, with their own time. Columns the table
	 * lacks are left out. Each row of audit_log stands for at most one row of $rows:
	 * - a row whose id audit_log has with the same content (every column of the row, the id too, compared as text, NULL
	 *   only with NULL) is already there;
	 * - a row whose id is free goes in with it;
	 * - a row whose id another entry has (or without an id) gets a new one, after the rows that keep theirs, unless a row of
	 *   audit_log with the same content but the id is there and not taken by another row of $rows: that is the same entry,
	 *   put in with a new id by an earlier call that stopped half way. Equal rows are counted one for one, so two equal
	 *   entries both go in, and both stay once when the rows are put in again.
	 *
	 * @param array<int, array<string, string|int|float|bool|null>> $rows the rows as restore_log_snapshot() read them
	 * @return int the rows put in
	 * @throws RuntimeException when audit_log has no id or handling column, or a row is not a usable activity log row
	 */
	function restore_log_insert_rows(array $rows) {
		if (!$rows) return 0;
		global $db_type;
		if (!restore_log_rows_valid($rows)) throw new RuntimeException('restore_log_insert_rows: not a list of activity log rows');
		$cols = restore_log_columns();
		if (empty($cols['id']) || empty($cols['handling'])) throw new RuntimeException('restore_log_insert_rows: audit_log has no id or handling column');
		// The row's content, column by column: its columns the table has, the id left out or not, each value a text or NULL.
		// Compared with === as a whole, so no value can run into the next column's.
		$content = function (array $row, array $keys, bool $withId) {
			$parts = array();
			foreach ($keys as $col) {
				if ($col === 'id' && !$withId) continue;
				$value = array_key_exists($col, $row) ? $row[$col] : null;
				$parts[$col] = ($value === null) ? null : (string) $value;
			}
			return $parts;
		};
		$insert = function (array $row, bool $withId) use ($cols) {
			$names = array();
			$values = array();
			foreach ($row as $col => $value) {
				if (!isset($cols[$col]) || ($col === 'id' && !$withId)) continue;
				$names[] = $col;
				// the text is in the connection's encoding already: converting it again would change text that is also valid UTF-8 (review of PR #1506)
				$values[] = ($value === null) ? 'NULL' : "'" . db_escape_string((string) $value, false) . "'";
			}
			db_modify("insert into audit_log (" . implode(', ', $names) . ") values (" . implode(', ', $values) . ")", __FILE__ . " linje " . __LINE__);
			return 1;
		};
		$sequencePastMax = function () use ($db_type) {
			// MySQL/MariaDB's AUTO_INCREMENT moves past the rows put back by itself. PostgreSQL is every other $db_type:
			// includes/online.php sets 'postgres' where connect.php names none.
			if (!in_array($db_type, array('mysql', 'mysqli'), true)) {
				db_modify("select setval(pg_get_serial_sequence('audit_log', 'id'), greatest((select max(id) from audit_log), 1))", __FILE__ . " linje " . __LINE__);
			}
		};
		// The rows of audit_log with an id of $rows, read once, before anything is put in.
		$ids = array();
		foreach ($rows as $row) {
			$id = (int) ifset($row, 'id', 0);
			if ($id > 0) $ids[$id] = $id;
		}
		$there = array();
		foreach (array_chunk(array_values($ids), 500) as $chunk) {
			$q = db_select("select * from audit_log where id in (" . implode(',', $chunk) . ")", __FILE__ . " linje " . __LINE__);
			while ($r = db_fetch_array($q)) $there[(int) $r['id']] = $r;
		}
		// Settle every row before anything is put in: already there, keeps its id, or needs a new one.
		$keepId = array();
		$newId = array();
		$taken = array();   // ids of audit_log that stand for a row of $rows
		foreach ($rows as $row) {
			$keys = array_values(array_filter(array_keys($row), function ($col) use ($cols) {
				return isset($cols[$col]);
			}));
			$id = (int) ifset($row, 'id', 0);
			if ($id > 0 && isset($there[$id]) && !isset($taken[$id]) && $content($there[$id], $keys, true) === $content($row, $keys, true)) {
				$taken[$id] = true;   // already there
				continue;
			}
			if ($id > 0 && !isset($there[$id]) && !isset($taken[$id])) {
				$keepId[] = $row;
				$taken[$id] = true;
				continue;
			}
			$newId[] = array('row' => $row, 'keys' => $keys);
		}
		// A row that needs a new id and was put in with one by an earlier call: a row of audit_log with its time and action,
		// the same content but the id, and not yet standing for another row.
		$put = array();
		foreach ($newId as $item) {
			$row = $item['row'];
			$time = ifset($row, 'tidspunkt', null);
			$where = "handling = '" . db_escape_string((string) $row['handling'], false) . "'";
			if (array_key_exists('tidspunkt', $row) && isset($cols['tidspunkt'])) {
				$where .= ($time === null) ? " and tidspunkt is null" : " and tidspunkt = '" . db_escape_string((string) $time, false) . "'";
			}
			$want = $content($row, $item['keys'], false);
			$found = false;
			$q = db_select("select * from audit_log where $where order by id", __FILE__ . " linje " . __LINE__);
			while ($r = db_fetch_array($q)) {
				$rid = (int) $r['id'];
				if (isset($taken[$rid]) || $content($r, $item['keys'], false) !== $want) continue;
				$taken[$rid] = true;
				$found = true;
				break;
			}
			if (!$found) $put[] = $row;
		}
		// The rows whose id is free go back with it first. A row whose id another row has gets a new one after that, once the
		// sequence is past them all: drawn before, it could take the id of a row still to come.
		// The sequence is set past the rows put in also when an insert fails half way: an explicit id does not move it.
		$n = 0;
		try {
				foreach ($keepId as $row) $n += $insert($row, true);
				if ($put) {
					$sequencePastMax();
					foreach ($put as $row) $n += $insert($row, false);
				}
		} finally {
			$sequencePastMax();
		}
		return $n;
	}
}

if (!function_exists('restore_log_import_kept')) {
	/**
	 * The activity log rows a restore kept in $dir/audit_log_kept_*.json, because the restored ledger had no audit_log, go
	 * into audit_log once the table is there (restore_log_insert_rows(), so a row already there is not put in twice).
	 * A file whose every row is accounted for (put in, or there already) is renamed *.imported. A file that is not a list of
	 * activity log rows (restore_log_rows_valid()) is renamed *.unreadable and written to the server log; nothing of it goes
	 * in and it is not read again. A file whose rows could not all go in, or whose table has no id or handling column, stays
	 * and is read again at the next call.
	 * A file another request is reading (flock) is left to it. A failed statement does not end the request (login).
	 * The file is UTF-8; its text is turned into the connection's encoding before it goes in (restore_log_charset()).
	 * A file renamed *.imported more than 30 days ago is removed.
	 *
	 * @param string $dir the ledger's folder of kept files (restore_log_kept_dir())
	 * @return int the rows put in
	 */
	function restore_log_import_kept($dir) {
		$dir = rtrim((string) $dir, '/');
		foreach (glob($dir . '/audit_log_kept_*.json.imported') ?: array() as $old) {
			clearstatcache(true, $old);
			if (!is_link($old) && is_file($old) && filemtime($old) < time() - RESTORE_LOG_IMPORTED_TTL) unlink($old);   // imported more than 30 days ago (touched at the rename)
		}
		$files = glob($dir . '/audit_log_kept_*.json');
		if (!$files) return 0;
		// the table is looked up as restore_log_putback() does (tbl_exists() warns on PostgreSQL when it is missing)
		if (!db_fetch_array(db_select("select 1 as found from information_schema.tables where table_name = 'audit_log' " . saldi_schema_filter(), __FILE__ . " linje " . __LINE__))) return 0;
		// One login imports a ledger's files at a time: the check for a row put in before reads across files, so two logins
		// importing two files with the same row could both put it in (review of PR #1506). Another login skips the import.
		// Without a lock file (a folder the login cannot write to) the files are imported as before, each under its own lock.
		$lock = fopen($dir . '/.import.lock', 'c');
		if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
			fclose($lock);
			return 0;
		}
		sort($files);
		$n = 0;
		try {
		foreach ($files as $file) {
			if (is_link($file) || !is_file($file) || !is_readable($file)) continue;
			$fh = fopen($file, 'r');
			if (!$fh) {
				error_log("restoreLogKept.php: $file could not be opened; it is read at the next login");
				continue;
			}
			if (!flock($fh, LOCK_EX | LOCK_NB)) {
				fclose($fh);   // another login reads it now
				continue;
			}
			clearstatcache(true, $file);
			if (!is_file($file)) {
				// the request that held the lock has read it and renamed it
				flock($fh, LOCK_UN);
				fclose($fh);
				continue;
			}
			$rows = restore_log_json_rows((string) stream_get_contents($fh));
			if ($rows === null || !restore_log_rows_valid($rows)) {
				if (rename($file, $file . '.unreadable')) {
					error_log("restoreLogKept.php: $file is not a list of activity log rows; renamed .unreadable, nothing imported");
				} else {
					error_log("restoreLogKept.php: $file is not a list of activity log rows, nothing imported, and it could not be renamed .unreadable");
				}
			} elseif (!restore_log_rows_fit($rows)) {
				// text the connection's encoding cannot hold (e.g. an emoji kept from a UTF-8 connection, imported over LATIN9):
				// nothing goes in and the file stays, so the text is not changed to «?»; the rows are not written to the log
				error_log("restoreLogKept.php: $file has text the connection's encoding (" . restore_log_charset() . ") cannot hold; nothing imported, it is read again at the next login");
			} else {
				// A failed statement throws here (caught below) instead of the error box that would end the login.
				$throwBefore = isset($GLOBALS['db_throw_errors']) ? $GLOBALS['db_throw_errors'] : null;
				$GLOBALS['db_throw_errors'] = true;
				try {
					$charset = restore_log_charset();
					if ($charset !== null) $rows = restore_log_rows_recode($rows, 'UTF-8', $charset);
					$put = restore_log_insert_rows(array_values($rows));
					$n += $put;
					if (rename($file, $file . '.imported')) {
						touch($file . '.imported');   // its time is the import's, for the removal after 30 days
						error_log("restoreLogKept.php: $put of " . count($rows) . " kept activity log rows imported from $file, the others were there already; renamed .imported");
					} else {
						error_log("restoreLogKept.php: $put of " . count($rows) . " kept activity log rows imported from $file, but it could not be renamed .imported; it is read again at the next login (nothing twice)");
					}
				} catch (\Throwable $e) {
					error_log("restoreLogKept.php: the kept activity log rows in $file could not all be imported, it is read again at the next login: " . $e->getMessage());
				}
				$GLOBALS['db_throw_errors'] = $throwBefore;
			}
			flock($fh, LOCK_UN);
			fclose($fh);
		}
		} finally {
			if ($lock) {
				flock($lock, LOCK_UN);
				fclose($lock);
			}
		}
		return $n;
	}
}
