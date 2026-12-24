<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- includes/opdat_func/poolFilesDuplicateCollapse.php --- ver 5.1.1 --- 2026-12-24 ---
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
// 20261224 CL/MMR SST-1207 Created: the duplicate filename collapse that includes/opdat_5.0.php runs before pool_files_filename_uidx keeps the manually edited row, then the most recently updated, then the highest id.

if (!function_exists('opdatPoolFilesDuplicateCollapseSql')) {
	/**
	 * The DELETE that leaves one row per filename in pool_files before the unique filename index is created
	 * (includes/opdat_5.0.php, the step to 5.1.0).
	 *
	 * The row kept is the one holding the user's work: a manually edited row first (the pool editor sets
	 * manually_edited and updated on whichever row its lookup by filename returns, which can be the lower id),
	 * then the most recently updated row, then the highest id. Rows without a filename are never deleted.
	 *
	 * The step runs before includes/betweenUpdates.php, so manually_edited and updated are only used when this
	 * tenant's pool_files has them (read from information_schema for the current database or schema). A missing
	 * column drops that criterion; with neither the order is the highest id, as before.
	 *
	 * PostgreSQL: DISTINCT ON picks the row to keep, and every other row with that filename is deleted.
	 * MySQL/MariaDB: a self-join deletes every row for which another row with the same filename ranks higher in
	 * the same order.
	 *
	 * @param string $db_type The connection type from connect.php ('postgresql', 'mysql' or 'mysqli').
	 * @return string The DELETE statement.
	 */
	function opdatPoolFilesDuplicateCollapseSql($db_type) {
		$mysql = in_array($db_type, array('mysql', 'mysqli'), true);
		$schema = $mysql ? 'DATABASE()' : 'current_schema()';
		$present = array();
		foreach (array('manually_edited', 'updated') as $column) {
			$qtxt = "SELECT 1 AS present FROM information_schema.columns WHERE table_schema = $schema AND table_name = 'pool_files' AND column_name = '$column'";
			$present[$column] = (bool) db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
		}

		if (!$mysql) {
			$order = 'filename, '
				. ($present['manually_edited'] ? 'manually_edited IS TRUE DESC, ' : '')
				. ($present['updated'] ? 'updated DESC NULLS LAST, ' : '')
				. 'id DESC';
			return "DELETE FROM pool_files a USING (SELECT DISTINCT ON (filename) id, filename FROM pool_files WHERE filename IS NOT NULL ORDER BY $order) k"
				. " WHERE a.filename = k.filename AND a.id <> k.id";
		}

		// b ranks above a: the same order as above, written as a comparison between two rows.
		$ranksHigher = $present['updated']
			? '(b.updated IS NOT NULL AND a.updated IS NULL) OR b.updated > a.updated OR (b.updated <=> a.updated AND b.id > a.id)'
			: 'b.id > a.id';
		if ($present['manually_edited']) {
			$ranksHigher = "(b.manually_edited IS TRUE) > (a.manually_edited IS TRUE)"
				. " OR ((b.manually_edited IS TRUE) = (a.manually_edited IS TRUE) AND ($ranksHigher))";
		}
		return "DELETE a FROM pool_files a JOIN pool_files b ON a.filename = b.filename AND ($ranksHigher)";
	}
}
