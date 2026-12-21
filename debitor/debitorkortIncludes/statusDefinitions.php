<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/debitorkortIncludes/statusDefinitions.php --- ver 5.1.1 --- 2026-12-21 ---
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
// 20261220 CL/MMR SST-1209 Created. The customer card adds or renames a customer status on the statuses as they are stored now.
//                 grupper art 'DebInfo' keeps the status ids in box3 and their names in box4, tab-separated and in the same order.
//                 Without that row nothing is created or written, and only the row that was read is updated (Codex round 3).
// 20261221 CL/MMR SST-1209 Review (PR #1561): every DebInfo row is locked and written, as the old code wrote them all, so the card and the status filters show the same statuses whichever row they read.
//                 The statuses of every row are read and merged first, so no row's status is lost (Codex round 5); an id with two different names writes nothing.

if (!function_exists('debitorkortStatusPairs')) {
	/**
	 * The stored customer statuses as id => name, in their stored order, without blank placeholder ids.
	 *
	 * PHP stores a decimal id such as "1" as the integer key 1, and any other id (such as "01") as a string key.
	 *
	 * @param string|null $ids grupper.box3 (tab-separated ids)
	 * @param string|null $names grupper.box4 (tab-separated names, same order)
	 * @return array<int|string, string>
	 */
	function debitorkortStatusPairs($ids, $names): array
	{
		$idList = ((string) $ids === '') ? array() : explode(chr(9), (string) $ids);
		$nameList = ((string) $names === '') ? array() : explode(chr(9), (string) $names);
		$pairs = array();
		foreach ($idList as $i => $id) {
			$id = trim($id);
			if ($id !== '' && !array_key_exists($id, $pairs)) {
				$pairs[$id] = (string) ifset($nameList, $i, '');
			}
		}
		return $pairs;
	}
}

if (!function_exists('debitorkortSaveStatusName')) {
	/**
	 * Adds a customer status, or renames one, on the statuses as they are stored when the card is saved.
	 *
	 * The company's DebInfo rows (made when a customer card is opened) are locked FOR UPDATE inside their own
	 * transaction, so two cards adding at the same time queue on them and get different ids. The statuses of every
	 * row are merged (in id order) and written to every DebInfo row: two cards opened at once in a new company can
	 * each make a row, and the card and the status filters read whichever row comes first. A status id that has two
	 * different names on two rows is not guessed at: nothing is written. When there is no row nothing is
	 * created or written here: the card asks the user to open it again, and opening it makes the row. An ordinary
	 * save never calls this, so a card opened before another card changed the statuses leaves them alone. The names
	 * are escaped once, where they are written.
	 *
	 * Adding a name that already exists is refused. A rename keeps the existing policy and is not checked for a
	 * duplicate name.
	 *
	 * @param string $name The new status's name, or the new name of the renamed status
	 * @param mixed $renameId The id of the status to rename; NULL or '' adds a status
	 * @return array{result: string, id: string|null} result 'added' or 'renamed' with the status id; 'duplicate'
	 *         (an added name exists), 'unknown' (the status to rename does not exist), 'missing' (no DebInfo row),
	 *         'conflict' (one status id has two different names on two DebInfo rows) or 'empty' (no name), each with
	 *         id NULL
	 */
	function debitorkortSaveStatusName(string $name, $renameId): array
	{
		$name = trim(str_replace(array(chr(9), "\r", "\n"), ' ', $name));
		if ($name === '') {
			return array('result' => 'empty', 'id' => null);
		}
		$rename = ($renameId === null || trim((string) $renameId) === '') ? null : trim((string) $renameId);
		transaktion('begin');
		$q = db_select("select box3, box4 from grupper where art = 'DebInfo' order by id for update", __FILE__ . " linje " . __LINE__);
		$rows = 0;
		$pairs = array();
		while ($row = db_fetch_array($q)) {
			$rows++;
			foreach (debitorkortStatusPairs($row['box3'], $row['box4']) as $id => $rowName) {
				if (!array_key_exists($id, $pairs) || $pairs[$id] === '') {
					$pairs[$id] = $rowName;
				} elseif ($rowName !== '' && $rowName !== $pairs[$id]) {
					transaktion('rollback');
					return array('result' => 'conflict', 'id' => null);
				}
			}
		}
		if (!$rows) {
			transaktion('rollback');
			return array('result' => 'missing', 'id' => null);
		}
		if ($rename !== null) {
			if (!array_key_exists($rename, $pairs)) {
				transaktion('rollback');
				return array('result' => 'unknown', 'id' => null);
			}
			$pairs[$rename] = $name;
			$result = array('result' => 'renamed', 'id' => $rename);
		} else {
			if (in_array($name, $pairs, true)) {
				transaktion('rollback');
				return array('result' => 'duplicate', 'id' => null);
			}
			$x = 1;
			while (array_key_exists((string) $x, $pairs)) {
				$x++;
			}
			$pairs[(string) $x] = $name;
			$result = array('result' => 'added', 'id' => (string) $x);
		}
		$box3 = implode(chr(9), array_map('strval', array_keys($pairs)));
		$box4 = implode(chr(9), array_values($pairs));
		$qtxt = "update grupper set box3 = '" . db_escape_string($box3) . "', box4 = '" . db_escape_string($box4) . "' where art = 'DebInfo'";
		db_modify($qtxt, __FILE__ . " linje " . __LINE__);
		transaktion('commit');
		return $result;
	}
}
