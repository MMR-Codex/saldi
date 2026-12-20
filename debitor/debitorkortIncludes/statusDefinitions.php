<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/debitorkortIncludes/statusDefinitions.php --- ver 5.1.1 --- 2026-12-20 ---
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

if (!function_exists('debitorkortStatusPairs')) {
	/**
	 * The stored customer statuses as id => name, in their stored order, without blank placeholder ids.
	 *
	 * @param string|null $ids grupper.box3 (tab-separated ids)
	 * @param string|null $names grupper.box4 (tab-separated names, same order)
	 * @return array<string, string>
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
	 * The stored row is read FOR UPDATE inside its own transaction, so two cards saved at the same time cannot write
	 * over each other's change. An ordinary save never calls this, so a card opened before another card changed the
	 * statuses leaves them alone. The names are escaped once, where they are written.
	 *
	 * @param string $name The new status's name, or the new name of the renamed status
	 * @param mixed $renameId The id of the status to rename; NULL or '' adds a status
	 * @return string|null The added or renamed status's id; NULL when a status with that name already exists, or the status to rename does not
	 */
	function debitorkortSaveStatusName(string $name, $renameId): ?string
	{
		$name = trim(str_replace(array(chr(9), "\r", "\n"), ' ', $name));
		if ($name === '') {
			return null;
		}
		$rename = ($renameId === null || trim((string) $renameId) === '') ? null : trim((string) $renameId);
		transaktion('begin');
		$row = db_fetch_array(db_select("select box3, box4 from grupper where art = 'DebInfo' order by id limit 1 for update", __FILE__ . " linje " . __LINE__));
		if (!$row) {
			db_modify("insert into grupper (beskrivelse, art) values ('Div DebitorInfo', 'DebInfo')", __FILE__ . " linje " . __LINE__);
			$row = array('box3' => '', 'box4' => '');
		}
		$pairs = debitorkortStatusPairs($row['box3'], $row['box4']);
		if ($rename !== null) {
			if (!array_key_exists($rename, $pairs)) {
				transaktion('rollback');
				return null;
			}
			$pairs[$rename] = $name;
			$result = $rename;
		} else {
			if (in_array($name, $pairs, true)) {
				transaktion('rollback');
				return null;
			}
			$x = 1;
			while (array_key_exists((string) $x, $pairs)) {
				$x++;
			}
			$pairs[(string) $x] = $name;
			$result = (string) $x;
		}
		$box3 = implode(chr(9), array_map('strval', array_keys($pairs)));
		$box4 = implode(chr(9), array_values($pairs));
		$qtxt = "update grupper set box3 = '" . db_escape_string($box3) . "', box4 = '" . db_escape_string($box4) . "' where art = 'DebInfo'";
		db_modify($qtxt, __FILE__ . " linje " . __LINE__);
		transaktion('commit');
		return $result;
	}
}
