<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- includes/structure/tenantColumnRepair.php --- ver 5.1.1 --- 2026-12-20 ---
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
// 20261220 CL/ASR New. Columns the update chain adds that a company on the current version can still lack, added where the table exists.
//                 Measured on ssl3 on 20 Dec 2026 (449 companies at 5.1.1), a company made by includes/opretfunc.php starts at the newest version and never runs opdat_5.0.php (pool_files.archived and the vendor and capture columns, adresser's CVR columns, lock_token, pbs_ordrer's columns).
//                 Companies on some installations skipped steps of opdat_4.0.php (brugere.language_id, ordrer.shop_id, the POS report numbers).
//                 The error reports of 9-20 Dec came from these.
//                 Only columns that the update chain alone adds and that the application reads or writes are listed; the ones a page adds itself when it is used (kassekladde.debetvat, varer.volume_lager, the rental module's) are left to it.
//                 Every column is nullable, so adding one changes no row.
//                 Also pool_files' unique index on filename (opdat_5.0.php's pool_files_filename_uidx), which the pool's ON CONFLICT (filename) needs, where no two rows share a filename.
//                 Not mylabel.condition: opdat_3.9.php renamed it to state on purpose (a reserved word in MariaDB), so whether the code or the column changes is SST-1192's decision.
//                 The duplicate upload's own guard on pool_files.archived is SST-1206 (PR #1554, #1555).
//                 Called at the end of includes/betweenUpdates.php.

if (!function_exists('tenant_column_repair_columns')) {
	/**
	 * The columns, per table, in the order they are added. Types as the companies that have them have them.
	 * A column a feature probes for comes last in its table (pool_files.archived_by, captured and vendor_match,
	 * adresser.bank_unconfirmed), so a login that stops part-way never leaves a feature switched on without its other columns.
	 *
	 * @return array<string, array<string, string>> table => column => type
	 */
	function tenant_column_repair_columns() {
		return array(
			'adresser' => array('auto_created' => 'timestamp', 'auto_created_by' => 'integer', 'mysale' => 'varchar(2)', 'udskriv_til' => 'varchar(10)', 'bank_unconfirmed' => 'timestamp'),
			'ansatte' => array('fax' => 'text', 'sag_id' => 'integer'),
			'brugere' => array('language_id' => 'integer'),
			'corrections' => array('report_number' => 'integer DEFAULT 0'),
			'deleted_order' => array('report_number' => 'integer DEFAULT 0'),
			'kassekladde' => array('medarb' => 'integer'),
			'kladdeliste' => array('lock_token' => 'text'),
			'kontoplan' => array('system_account' => 'boolean'),
			'lagerstatus' => array('lok3' => 'text'),
			'loen' => array('mentor' => 'text', 'mentor_rate' => 'numeric(15,3)'),
			'loen_enheder' => array('varenr' => 'text'),
			'openpost' => array('betalings_id' => 'text'),
			'opgaver' => array('opg_tilknyttil' => 'text'),
			'ordrer' => array('consignmentid' => 'varchar(25)', 'due_date' => 'date', 'fedex_label' => 'boolean DEFAULT false', 'gls_label' => 'boolean DEFAULT false', 'lock_token' => 'text', 'scan_id' => 'numeric(15,0)', 'shop_id' => 'integer'),
			'paperflow' => array('document' => 'varchar(40)', 'lines' => 'integer', 'upload_time' => 'varchar(10)', 'voucher_id' => 'integer'),
			'pbs_ordrer' => array('bruger_id' => 'integer', 'brugernavn' => 'text', 'gensendt_fra' => 'integer', 'oprettet' => 'timestamp', 'resultat' => 'varchar(16)', 'resultat_bruger_id' => 'integer', 'resultat_dato' => 'date', 'resultat_ref' => 'text'),
			'pool_files' => array('archived' => 'timestamp', 'capture_raw' => 'text', 'capture_values' => 'text', 'vendor_cvr' => 'varchar(20)', 'vendor_iban' => 'varchar(40)', 'vendor_konto_id' => 'integer', 'vendor_name' => 'text', 'vendor_score' => 'numeric(4,3)', 'archived_by' => 'integer', 'captured' => 'timestamp', 'vendor_match' => 'varchar(10)'),
			'pos_betalinger' => array('payment_id' => 'integer DEFAULT 0', 'receipt_id' => 'varchar(75)', 'valuta' => 'varchar(3)', 'valutakurs' => 'numeric(15,3)'),
			'price_correction' => array('report_number' => 'integer DEFAULT 0'),
			'regulering' => array('logtime' => 'time', 'variant_id' => 'integer'),
			'returnings' => array('report_number' => 'integer DEFAULT 0'),
			'sager' => array('beregn_beskrivelse' => 'text', 'beregn_opret' => 'text', 'beregn_tilbud' => 'text', 'beregner' => 'text'),
			'table_plan' => array('pageid' => 'integer', 'type' => 'varchar(25)'),
			'tjekliste' => array('sagsnr' => 'text'),
			'varer' => array('gavekort' => 'varchar(2)'),
			'varetekster' => array('vare_id' => 'integer'),
		);
	}
}

if (!function_exists('tenant_column_repair_missing')) {
	/**
	 * The listed columns that are missing from tables the company has, in the list's order. One look at information_schema.
	 *
	 * @param array<string, array<string, string>> $columns tenant_column_repair_columns()
	 * @param bool $mysql MySQL/MariaDB.
	 * @return array<int, array{0: string, 1: string, 2: string}> table, column, type
	 */
	function tenant_column_repair_missing(array $columns, $mysql) {
		$schema = $mysql ? "table_schema = DATABASE()" : "table_schema = current_schema()";
		$tables = "'" . implode("', '", array_keys($columns)) . "'";
		$present = array();
		// MySQL 8 returns information_schema's labels in capitals unless they are named, so both are named and lower-cased
		$q = db_select("SELECT table_name AS tbl, column_name AS col FROM information_schema.columns WHERE $schema AND table_name IN ($tables)", __FILE__ . " linje " . __LINE__);
		while ($q && $r = db_fetch_array($q)) {
			$r = array_change_key_case($r, CASE_LOWER);
			$present[strtolower((string) $r['tbl'])][strtolower((string) $r['col'])] = true;
		}
		$missing = array();
		foreach ($columns as $table => $wanted) {
			if (!isset($present[$table])) {
				continue; // the company does not have the table: nothing to repair
			}
			foreach ($wanted as $column => $type) {
				if (!isset($present[$table][$column])) {
					$missing[] = array($table, $column, $type);
				}
			}
		}
		return $missing;
	}
}

if (!function_exists('tenant_column_repair_type')) {
	/**
	 * A listed type as MySQL/MariaDB writes it: no timestamp column that updates itself, and booleans as tinyint(1).
	 *
	 * @param string $type
	 * @return string
	 */
	function tenant_column_repair_type($type) {
		$type = preg_replace('/^timestamp$/', 'datetime NULL', $type);
		$type = preg_replace('/^boolean DEFAULT false$/', 'tinyint(1) DEFAULT 0', $type);
		return preg_replace('/^boolean$/', 'tinyint(1)', $type);
	}
}

if (!function_exists('tenant_column_repair_run')) {
	/**
	 * Runs one statement of the repair. A failure (on PostgreSQL also a table another session holds for more than
	 * 3 seconds) is logged and reported as false, without the error box, so the login goes on.
	 *
	 * @param string $sql
	 * @param string $what What the statement adds, for the log.
	 * @param bool $mysql MySQL/MariaDB.
	 * @return bool
	 */
	function tenant_column_repair_run($sql, $what, $mysql) {
		$throwBefore = $GLOBALS['db_throw_errors'] ?? null;
		$GLOBALS['db_throw_errors'] = true;
		try {
			db_modify($sql, __FILE__ . " linje " . __LINE__);
			return true;
		} catch (Throwable $e) {
			$detail = '';
			if (!$mysql && function_exists('db_query_connection') && function_exists('pg_last_error')) {
				$detail = (string) @pg_last_error(db_query_connection(false));
			}
			error_log("tenant_column_repair: $what not added (" . $e->getMessage() . ($detail !== '' ? " $detail" : '') . ')');
			return false;
		} finally {
			if ($throwBefore === null) {
				unset($GLOBALS['db_throw_errors']);
			} else {
				$GLOBALS['db_throw_errors'] = $throwBefore;
			}
		}
	}
}

if (!function_exists('tenant_column_repair_add')) {
	/**
	 * Adds the missing columns one by one. The first one that fails ends the repair; the next login tries again.
	 *
	 * @param array<int, array{0: string, 1: string, 2: string}> $missing tenant_column_repair_missing()
	 * @param bool $mysql MySQL/MariaDB.
	 * @return array<int, string> the columns added, as table.column
	 */
	function tenant_column_repair_add(array $missing, $mysql) {
		$added = array();
		foreach ($missing as $item) {
			list($table, $column, $type) = $item;
			// PostgreSQL: a second login at the same moment makes the ALTER a no-op instead of an error
			$sql = $mysql
				? "ALTER TABLE $table ADD COLUMN `$column` " . tenant_column_repair_type($type)
				: "ALTER TABLE $table ADD COLUMN IF NOT EXISTS \"$column\" $type";
			if (!tenant_column_repair_run($sql, "$table.$column", $mysql)) {
				break;
			}
			$added[] = "$table.$column";
		}
		return $added;
	}
}

if (!function_exists('tenant_column_repair_filename_index_missing')) {
	/**
	 * Whether pool_files exists without a unique index on filename alone. opdat_5.0.php adds it (pool_files_filename_uidx),
	 * so a company made by includes/opretfunc.php lacks it, and the pool's INSERT ... ON CONFLICT (filename) fails there:
	 * on 20 Dec 2026 17 companies at 5.1.1 (saldi_1102-1119, rotary_1063) could not add a document to the pool.
	 * Any single-column unique index on filename counts, whatever its name (docPool.php's own CREATE TABLE makes pool_files_filename_key).
	 *
	 * @param bool $mysql MySQL/MariaDB.
	 * @return bool
	 */
	function tenant_column_repair_filename_index_missing($mysql) {
		if ($mysql) {
			if (!db_fetch_array(db_select("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'pool_files'", __FILE__ . " linje " . __LINE__))) {
				return false;
			}
			$qtxt = "SELECT index_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'pool_files' AND non_unique = 0 "
				. "GROUP BY index_name HAVING COUNT(*) = 1 AND MAX(column_name) = 'filename'";
			return !db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
		}
		$table = db_fetch_array(db_select("SELECT t.oid FROM pg_class t JOIN pg_namespace n ON n.oid = t.relnamespace AND n.nspname = current_schema() "
			. "WHERE t.relname = 'pool_files' AND t.relkind = 'r'", __FILE__ . " linje " . __LINE__));
		if (!$table) {
			return false;
		}
		$oid = (int) $table['oid'];
		$qtxt = "SELECT i.indexrelid FROM pg_index i WHERE i.indrelid = $oid AND i.indisunique AND i.indnatts = 1 "
			. "AND i.indkey[0] = (SELECT attnum FROM pg_attribute WHERE attrelid = $oid AND attname = 'filename')";
		return !db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
	}
}

if (!function_exists('tenant_column_repair_filename_index')) {
	/**
	 * Adds the unique index on pool_files.filename. Rows are never deleted here: when two rows share a filename the index
	 * is left out and that is logged (opdat_5.0.php keeps the newest of them, which is a decision for a person, not a login).
	 *
	 * @param bool $mysql MySQL/MariaDB.
	 * @return bool whether it was added
	 */
	function tenant_column_repair_filename_index($mysql) {
		if (db_fetch_array(db_select("SELECT filename FROM pool_files GROUP BY filename HAVING COUNT(*) > 1", __FILE__ . " linje " . __LINE__))) {
			error_log('tenant_column_repair: pool_files(filename) unique index not added: two rows share a filename');
			return false;
		}
		$sql = $mysql
			? "CREATE UNIQUE INDEX pool_files_filename_uidx ON pool_files (filename)"
			: "CREATE UNIQUE INDEX IF NOT EXISTS pool_files_filename_uidx ON pool_files (filename)";
		return tenant_column_repair_run($sql, 'pool_files(filename) unique index', $mysql);
	}
}

if (!function_exists('tenant_column_repair_apply')) {
	/**
	 * The columns, then the index once every column is there.
	 *
	 * @param array<string, array<string, string>> $columns tenant_column_repair_columns()
	 * @param bool $mysql MySQL/MariaDB.
	 * @return array<int, string> what was added: table.column, and 'pool_files(filename)' for the index
	 */
	function tenant_column_repair_apply(array $columns, $mysql) {
		$missing = tenant_column_repair_missing($columns, $mysql);
		$added = tenant_column_repair_add($missing, $mysql);
		if (count($added) === count($missing) && tenant_column_repair_filename_index_missing($mysql) && tenant_column_repair_filename_index($mysql)) {
			$added[] = 'pool_files(filename)';
		}
		return $added;
	}
}

if (!function_exists('tenant_column_repair')) {
	/**
	 * Adds the columns of tenant_column_repair_columns() that the company's tables lack, and pool_files' unique index on
	 * filename. A company that has them all gets two queries and no lock. On PostgreSQL it only runs outside a transaction,
	 * as a failed statement would end it, and waits at most 3 seconds for a table lock (the connection is not persistent,
	 * and lock_timeout is reset afterwards). MySQL/MariaDB has no ADD COLUMN IF NOT EXISTS, so two logins at once are
	 * serialised with GET_LOCK() and everything is read again under the lock.
	 *
	 * @return array<int, string> what was added
	 */
	function tenant_column_repair() {
		global $db_type;
		$mysql = ($db_type == 'mysql' || $db_type == 'mysqli');
		$columns = tenant_column_repair_columns();
		if (!tenant_column_repair_missing($columns, $mysql) && !tenant_column_repair_filename_index_missing($mysql)) {
			return array();
		}
		if ($mysql) {
			$lock = "CONCAT('saldi:tenant_column_repair:', MD5(DATABASE()))";
			$got = db_fetch_array(db_select("SELECT GET_LOCK($lock, 10) AS acquired", __FILE__ . " linje " . __LINE__));
			if ((int) ($got['acquired'] ?? 0) !== 1) {
				return array(); // the next login tries again
			}
			try {
				return tenant_column_repair_apply($columns, true);
			} finally {
				db_select("SELECT RELEASE_LOCK($lock)", __FILE__ . " linje " . __LINE__);
			}
		}
		$connection = function_exists('db_query_connection') ? db_query_connection(false) : null;
		if ($connection && function_exists('pg_transaction_status') && pg_transaction_status($connection) !== PGSQL_TRANSACTION_IDLE) {
			return array(); // inside a transaction: left to the next login
		}
		db_modify("SET lock_timeout = '3s'", __FILE__ . " linje " . __LINE__);
		try {
			return tenant_column_repair_apply($columns, false);
		} finally {
			db_modify("RESET lock_timeout", __FILE__ . " linje " . __LINE__);
		}
	}
}
