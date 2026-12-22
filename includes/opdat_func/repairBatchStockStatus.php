<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- includes/opdat_func/repairBatchStockStatus.php --- ver 5.1.1 --- 2026-12-22 ---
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
// 20261217 CL/MMR SST-1029 One-time repair of lagerstatus for items with batch control, called from betweenUpdates.php.
//                 Before SST-960 a sale of such an item was taken off lagerstatus twice, so lagerstatus is too low.
//                 lagerstatus per warehouse and variant becomes the rest of the item's batches there, only where the batches' rest equals varer.beholdning.
//                 Other items are left alone and listed.
//                 Codex round 1: everything is read in one snapshot (REPEATABLE READ), so a stock transfer committed while the repair reads cannot mix two states.
//                 A row changed since the snapshot rolls the whole repair back, and the next login tries again.
//                 Review (PR #1413): the flag's description also names the repaired items with their figures before and after, per warehouse.
// 20261220 CL/MMR SST-1029 Review (PR #1413): batch_salg rows get their batch's warehouse in the same transaction, old credit notes the warehouse of the batch they went back on.
//                 Opening the item card recounts lagerstatus from batch_kob and batch_salg per warehouse, and would otherwise undo the repair.
//                 Only where bought minus sold then equals the batches' rest in every warehouse and variant; other items' rows are left alone and listed.
//                 Codex: the sales and purchases are read as sums per item, warehouse and variant, and the rows to move in pages of 500, so a long history fits in memory.
//                 A quantity that is not a number (NaN) leaves the item's sales alone.
//                 Codex: the items are read and repaired 1.000 at a time in the same snapshot, with counters and capped texts only, so 40.000 items fit in memory.
// 20261222 CL/SZ SST-1029 Review (PR #1413): bought minus sold is checked against the batches' rest for every item, not only one with sales to move.
//                An item that fails it keeps its lagerstatus too and is listed: the item card would count it back from the sales, and the flag would call it repaired.

if (!function_exists('batchStockStatusKey')) {
	/**
	 * The warehouse and variant a lagerstatus row or a batch counts under. No warehouse (NULL, 0 or below) counts as
	 * warehouse 1, as the stock count (lager/optalling.php) does; no variant counts as variant 0.
	 *
	 * @param mixed $variantId lagerstatus.variant_id or batch_kob.variant_id.
	 * @param mixed $warehouse lagerstatus.lager or batch_kob.lager.
	 * @return string "<variant>:<warehouse>"
	 */
	function batchStockStatusKey($variantId, $warehouse) {
		$warehouse = (int) $warehouse;
		return (int) $variantId . ':' . ($warehouse < 1 ? 1 : $warehouse);
	}
}

if (!function_exists('batchStockStatusNumber')) {
	/**
	 * A quantity read from the database as a plain decimal string that can go into SQL unquoted, or null when it is
	 * not one. NULL counts as 0.
	 *
	 * @param mixed $value
	 * @return string|null
	 */
	function batchStockStatusNumber($value) {
		if ($value === null || $value === '') {
			return '0';
		}
		$value = trim((string) $value);
		return preg_match('/^-?\d+(\.\d+)?$/', $value) ? $value : null;
	}
}

if (!function_exists('batchStockStatusPlan')) {
	/**
	 * Decides the new lagerstatus rows of the items with batch control.
	 *
	 * batch_kob.rest was right all along, so the rest of an item's batches in a warehouse and variant is what
	 * lagerstatus should say there. An item is only repaired when its batches' rest in all warehouses equals
	 * varer.beholdning; then the one lagerstatus row of each warehouse and variant gets the rest there, and a row in a
	 * warehouse and variant without any rest gets 0. An item is left alone and listed when its rest does not equal
	 * varer.beholdning, when a warehouse and variant with rest has no lagerstatus row, or when it has more than one.
	 * Rows that already hold the right figure are not changed, so a second run changes nothing.
	 *
	 * @param array<int, array{varenr: string, beholdning: mixed}> $items The items with batch control by vare_id.
	 * @param array<int, array<string, mixed>> $rests The batches' rest by vare_id and batchStockStatusKey().
	 * @param array<int, list<array{id: mixed, variant_id: mixed, lager: mixed, beholdning: mixed}>> $rows The
	 *        lagerstatus rows by vare_id.
	 * @return array{
	 *   changes: array<int, array<int, array{old: string|null, new: string}>>,  The new beholdning by vare_id and lagerstatus id, with the old one (null where it is NULL).
	 *   listed: array<int, string>,  Why an item was left alone, by vare_id.
	 * }
	 */
	function batchStockStatusPlan($items, $rests, $rows) {
		$changes = array();
		$listed = array();
		foreach ($items as $vareId => $item) {
			$cardStock = batchStockStatusNumber($item['beholdning']);
			$itemRests = if_array($rests, $vareId);
			$itemRows = if_array($rows, $vareId);
			$restTotal = 0.0;
			$unreadable = $cardStock === null;
			foreach ($itemRests as $rest) {
				$rest = batchStockStatusNumber($rest);
				if ($rest === null) {
					$unreadable = true;
				} else {
					$restTotal += (float) $rest;
				}
			}
			$statusTotal = 0.0;
			$byKey = array();
			foreach ($itemRows as $row) {
				$byKey[batchStockStatusKey($row['variant_id'], $row['lager'])][] = $row;
				$statusTotal += (float) batchStockStatusNumber($row['beholdning']);
			}
			if ($unreadable) {
				$listed[$vareId] = 'a quantity is not a number';
				continue;
			}
			if (abs($restTotal - (float) $cardStock) >= 0.0005) {
				$listed[$vareId] = "the batches' rest $restTotal is not the item card's $cardStock (lagerstatus $statusTotal)";
				continue;
			}
			$itemChanges = array();
			$problem = '';
			$keys = array_unique(array_merge(array_keys($itemRests), array_keys($byKey)));
			sort($keys);
			foreach ($keys as $key) {
				$target = isset($itemRests[$key]) ? batchStockStatusNumber($itemRests[$key]) : '0';
				$keyRows = if_array($byKey, $key);
				list($variant, $warehouse) = explode(':', $key);
				$where = "warehouse $warehouse" . ($variant !== '0' ? " variant $variant" : '');
				$hasStock = abs((float) $target) >= 0.0005;
				if (!$keyRows) {
					if ($hasStock) {
						$problem = "$where has rest $target but no lagerstatus row";
						break;
					}
					continue;
				}
				if (count($keyRows) > 1 && $hasStock) {
					$problem = "$where has rest $target and " . count($keyRows) . ' lagerstatus rows';
					break;
				}
				foreach ($keyRows as $row) {
					$old = batchStockStatusNumber($row['beholdning']);
					if ($old === null) {
						$problem = "$where has a lagerstatus figure that is not a number";
						break 2;
					}
					if (abs((float) $old - (float) $target) >= 0.0005) {
						$itemChanges[(int) $row['id']] = array('old' => $row['beholdning'] === null ? null : $old, 'new' => $target);
					}
				}
			}
			if ($problem !== '') {
				$listed[$vareId] = $problem;
			} elseif ($itemChanges) {
				$changes[$vareId] = $itemChanges;
			}
		}
		return array('changes' => $changes, 'listed' => $listed);
	}
}

if (!function_exists('batchSaleWarehouseSql')) {
	/**
	 * SQL pieces for the batch_salg rows of the items with batch control (review of PR #1413), over
	 * `batch_salg bs LEFT JOIN ordrelinjer ol ON ol.id = bs.linje_id LEFT JOIN batch_kob tb ON ...` (the 'from' piece).
	 *
	 * The item card (lager/productCardIncludes/showLocations.php) and lager/lagerstatus.php recount lagerstatus per
	 * warehouse as batch_kob.antal - batch_salg.antal, with a missing warehouse counted as 1. Before SST-1004,
	 * batch_salg_lev() saved a sale without a warehouse, and krediter() saved a return on the line's warehouse, or,
	 * before SST-960, without a batch and without a warehouse. So a row belongs in the warehouse of the batch it came
	 * from (tb): its own batch_kob_id, or for an old credit note without one, the batch krediter() put the units back on
	 * then, the batch of the credited line's (ordrelinjer.kred_linje_id) last batch_salg row with a batch. A row without
	 * such a batch stays where it is. 'now' is where the card counts the row today, 'new' where it belongs.
	 *
	 * @return array{from: string, now: string, new: string}
	 */
	function batchSaleWarehouseSql() {
		$creditBatch = "(SELECT bs3.batch_kob_id FROM batch_salg bs3 WHERE bs3.id = (SELECT max(bs4.id) FROM batch_salg bs4 ";
		$creditBatch.= "WHERE bs4.linje_id = ol.kred_linje_id AND bs4.batch_kob_id > 0))";
		$batch = "CASE WHEN bs.batch_kob_id > 0 THEN bs.batch_kob_id WHEN bs.antal < 0 AND ol.kred_linje_id > 0 THEN $creditBatch END";
		$now = "CASE WHEN coalesce(bs.lager, 0) < 1 THEN 1 ELSE bs.lager END";
		return array(
			'from' => "batch_salg bs LEFT JOIN ordrelinjer ol ON ol.id = bs.linje_id LEFT JOIN batch_kob tb ON tb.id = $batch AND tb.vare_id = bs.vare_id",
			'now' => $now,
			'new' => "CASE WHEN tb.id IS NULL THEN $now WHEN coalesce(tb.lager, 0) < 1 THEN 1 ELSE tb.lager END",
		);
	}
}

if (!function_exists('batchSaleWarehousePlan')) {
	/**
	 * Decides for which items with batch control the batch_salg rows get the warehouse batchSaleWarehouseSql() gives
	 * them, so the item card's recount agrees with the batches (review of PR #1413).
	 *
	 * Only for an item whose batches' rest equals varer.beholdning, and only when afterwards bought minus sold equals
	 * the batches' rest in every warehouse and variant; otherwise the item is listed, and repairBatchStockStatus()
	 * leaves both its batch_salg rows and its lagerstatus alone. That check runs for every such item, also one with no
	 * rows to move (review of PR #1413). A quantity that is not a number (PostgreSQL numeric accepts NaN, and a sum with one is NaN)
	 * leaves the item's rows alone too. A row already counted in its batch's warehouse (0 and NULL count as 1) does not
	 * move, so a second run moves nothing.
	 *
	 * @param array<int, array{varenr: string, beholdning: mixed}> $items The items with batch control by vare_id.
	 * @param array<int, array<string, mixed>> $rests The batches' rest by vare_id and batchStockStatusKey() (rest not NULL).
	 * @param array<int, array<string, mixed>> $bought sum(batch_kob.antal) by vare_id and batchStockStatusKey().
	 * @param array<int, array<string, array{antal: mixed, moving: mixed}>> $sold sum(batch_salg.antal) by vare_id and
	 *        batchStockStatusKey() of the warehouse each row belongs in, with the number of rows that move.
	 * @return array{
	 *   moves: array<int, int>,  The number of rows to move by vare_id.
	 *   listed: array<int, string>,  Why an item's rows were left alone, by vare_id.
	 * }
	 */
	function batchSaleWarehousePlan($items, $rests, $bought, $sold) {
		$moves = array();
		$listed = array();
		foreach ($items as $vareId => $item) {
			$moving = 0;
			foreach (if_array($sold, $vareId) as $group) {
				$moving += (int) $group['moving'];
			}
			// Review of PR #1413: checked for every item, not only those with rows to move. The item card recounts
			// lagerstatus as bought minus sold, so a figure set from the rests where those disagree would not last.
			$cardStock = batchStockStatusNumber($item['beholdning']);
			$restTotal = 0.0;
			$unreadable = $cardStock === null;
			foreach (if_array($rests, $vareId) as $rest) {
				$rest = batchStockStatusNumber($rest);
				$unreadable = $unreadable || $rest === null;
				$restTotal += (float) $rest;
			}
			if (!$unreadable && abs($restTotal - (float) $cardStock) >= 0.0005) {
				continue; // batchStockStatusPlan() lists it already
			}
			$balance = array(); // bought - sold - rest by batchStockStatusKey()
			$parts = array(
				array(if_array($bought, $vareId), 1, false),
				array(if_array($rests, $vareId), -1, false),
				array(if_array($sold, $vareId), -1, true),
			);
			foreach ($parts as list($byKey, $sign, $isSold)) {
				foreach ($byKey as $key => $value) {
					$number = batchStockStatusNumber($isSold ? $value['antal'] : $value);
					if ($number === null) {
						$unreadable = true;
						continue;
					}
					$balance[$key] = (isset($balance[$key]) ? $balance[$key] : 0.0) + $sign * (float) $number;
				}
			}
			if ($unreadable) {
				$listed[$vareId] = 'a quantity is not a number, so its sales keep their warehouse';
				continue;
			}
			ksort($balance);
			foreach ($balance as $key => $diff) {
				if (abs($diff) >= 0.0005) {
					list($variant, $warehouse) = explode(':', $key);
					$where = "warehouse $warehouse" . ($variant !== '0' ? " variant $variant" : '');
					$listed[$vareId] = "bought minus sold is not the batches' rest in $where, so its sales keep their warehouse";
					continue 2;
				}
			}
			if ($moving) {
				$moves[$vareId] = $moving;
			}
		}
		return array('moves' => $moves, 'listed' => $listed);
	}
}

if (!function_exists('repairBatchStockStatus')) {
	/**
	 * Repairs lagerstatus of the items with batch control once (SST-1029).
	 *
	 * Before SST-960 (PR #1102) includes/ordrefunc.php took a delivery of an item with batch control off lagerstatus
	 * twice, in linjeopdat() and again in batch_salg_lev(), and krediter() put a return back again too. varer.beholdning
	 * and batch_kob.rest were right, so lagerstatus per warehouse and variant became too low. Must only run on code that
	 * has SST-960, or new sales skew it again.
	 *
	 * The items are those in an item group (grupper art 'VG') with batch control (box9 'on') in any fiscal year. What
	 * changes is decided by batchStockStatusPlan(); which batch_salg rows get their batch's warehouse, so the item card's
	 * recount agrees, by batchSaleWarehousePlan(). The items, the batches, the sales and lagerstatus are read 1.000 items
	 * at a time, all in one snapshot (REPEATABLE READ), so a sale, receipt or stock transfer committed while the repair reads is either wholly in what
	 * it reads or not at all. Each item is written by one UPDATE that only takes rows still holding the figure that was
	 * read (a batch_salg UPDATE only rows still on the warehouse that was read), and only while varer.beholdning is still
	 * the figure that was read. A row changed since the snapshot fails
	 * that UPDATE (PostgreSQL: a serialization error; MySQL, whose UPDATE sees the newest row: the guard matches
	 * nothing), and then the whole repair is rolled back without the flag and the next login tries again. Runs once: the flag settings system/batch_stock_status is written in the same transaction as the rows,
	 * under a lock, and read again once the lock is held. Changed and listed items are logged with error_log(), and the
	 * flag's description holds the counts, the item numbers of the listed items and the repaired items with their
	 * figures before and after per warehouse (cut off with " ..." near 3900 bytes).
	 *
	 * @param string $dbType $db_type from includes/connect.php ('postgresql', 'mysql' or 'mysqli').
	 * @return string 'done' when the repair is complete (now or earlier), 'busy' when the MySQL lock was not granted,
	 *                'failed' when it was rolled back (the next login tries again).
	 */
	function repairBatchStockStatus($dbType) {
		$flagQuery = "SELECT id FROM settings WHERE var_grp = 'system' AND var_name = 'batch_stock_status'";
		if (db_fetch_array(db_select($flagQuery, __FILE__ . " linje " . __LINE__))) {
			return 'done';
		}
		$db = isset($GLOBALS['db']) ? (string) $GLOBALS['db'] : '';
		$isMysql = in_array($dbType, array('mysql', 'mysqli'), true);
		if ($isMysql) {
			// GET_LOCK is server-wide, so the name carries the database.
			$lockName = 'saldi_batchstock_' . substr(md5($db), 0, 16);
			$locked = db_fetch_array(db_select("SELECT GET_LOCK('$lockName', 30) AS acquired", __FILE__ . " linje " . __LINE__));
			if (!$locked || (int) $locked['acquired'] !== 1) {
				return 'busy'; // the next login tries again
			}
			$unlock = "SELECT RELEASE_LOCK('$lockName')";
		} else {
			db_select("SELECT pg_advisory_lock(hashtext('saldi_batch_stock_status'))", __FILE__ . " linje " . __LINE__);
			$unlock = "SELECT pg_advisory_unlock(hashtext('saldi_batch_stock_status'))";
		}
		$open = false; // whether this function's transaction is still open
		try {
			// Another login may have finished it while this one waited for the lock.
			if (db_fetch_array(db_select($flagQuery, __FILE__ . " linje " . __LINE__))) {
				return 'done';
			}
			// One snapshot for every read below. MySQL takes the level for the next transaction, PostgreSQL inside it.
			if ($isMysql) {
				db_modify("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ", __FILE__ . " linje " . __LINE__);
				transaktion('begin');
			} else {
				transaktion('begin');
				db_modify("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ", __FILE__ . " linje " . __LINE__);
			}
			$open = true;
			$batchItems = "SELECT id FROM varer WHERE gruppe IN (SELECT kodenr FROM grupper WHERE art = 'VG' AND trim(box9) = 'on')";
			// The GROUP BY repeats the expressions (doc/ai/convention_sql_alias_resolution.md).
			$warehouse = "CASE WHEN coalesce(lager, 0) < 1 THEN 1 ELSE lager END";
			$saleSql = batchSaleWarehouseSql();
			// Counters and capped texts only: a ledger can have tens of thousands of items with batch control, so the
			// items are read and repaired a page at a time, all in the one snapshot and transaction.
			$repairedItems = $listedItems = $movedItems = $saleListedItems = $movedRows = 0;
			$listedText = $repairedText = $logText = '';
			$logOmitted = 0;
			$addLog = function ($line) use (&$logText, &$logOmitted) {
				if (strlen($logText) + strlen($line) > 200000) {
					$logOmitted++;
				} else {
					$logText .= ($logText === '' ? '' : '; ') . $line;
				}
			};
			$addEntry = function (&$text, $entry) {
				if (strlen($text) <= 3900) {
					$text .= ($text === '' ? '' : ', ') . $entry;
				}
			};
			$lastItem = 0;
			do {
				$items = $rests = $rows = $bought = $sold = array();
				$qtxt = "SELECT id, varenr, beholdning FROM varer WHERE id IN ($batchItems) AND id > $lastItem ORDER BY id LIMIT 1000";
				$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
				while ($r = db_fetch_array($q)) {
					$items[(int) $r['id']] = array('varenr' => (string) $r['varenr'], 'beholdning' => $r['beholdning']);
					$lastItem = (int) $r['id'];
				}
				$pageSize = count($items);
				if (!$pageSize) {
					break;
				}
				$inPage = implode(', ', array_keys($items));
				$qtxt = "SELECT vare_id, coalesce(variant_id, 0) AS variant, $warehouse AS warehouse, sum(rest) AS rest FROM batch_kob ";
				$qtxt.= "WHERE vare_id IN ($inPage) AND rest IS NOT NULL GROUP BY vare_id, coalesce(variant_id, 0), $warehouse";
				$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
				while ($r = db_fetch_array($q)) {
					$rests[(int) $r['vare_id']][batchStockStatusKey($r['variant'], $r['warehouse'])] = $r['rest'];
				}
				$qtxt = "SELECT id, vare_id, variant_id, lager, beholdning FROM lagerstatus WHERE vare_id IN ($inPage) ORDER BY id";
				$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
				while ($r = db_fetch_array($q)) {
					$rows[(int) $r['vare_id']][] = $r;
				}
				// The sales and purchases only as sums per item, variant and warehouse: an item can have many thousands of rows.
				$qtxt = "SELECT vare_id, coalesce(variant_id, 0) AS variant, $warehouse AS warehouse, sum(antal) AS antal FROM batch_kob ";
				$qtxt.= "WHERE vare_id IN ($inPage) GROUP BY vare_id, coalesce(variant_id, 0), $warehouse";
				$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
				while ($r = db_fetch_array($q)) {
					$bought[(int) $r['vare_id']][batchStockStatusKey($r['variant'], $r['warehouse'])] = $r['antal'];
				}
				$qtxt = "SELECT vare_id, variant, warehouse, sum(antal) AS antal, sum(moving) AS moving FROM (";
				$qtxt.= "SELECT bs.vare_id, coalesce(bs.variant_id, 0) AS variant, $saleSql[new] AS warehouse, bs.antal, ";
				$qtxt.= "CASE WHEN $saleSql[new] <> $saleSql[now] THEN 1 ELSE 0 END AS moving FROM $saleSql[from] ";
				$qtxt.= "WHERE bs.vare_id IN ($inPage)) sales GROUP BY vare_id, variant, warehouse";
				$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
				while ($r = db_fetch_array($q)) {
					$sold[(int) $r['vare_id']][batchStockStatusKey($r['variant'], $r['warehouse'])] = array('antal' => $r['antal'], 'moving' => $r['moving']);
				}
				$plan = batchStockStatusPlan($items, $rests, $rows);
				$salePlan = batchSaleWarehousePlan($items, $rests, $bought, $sold);
				// Review of PR #1413: an item whose sales do not add up to its batches keeps its lagerstatus too; the item
				// card would count it back from the sales, and the flag would call it repaired.
				foreach ($salePlan['listed'] as $vareId => $reason) {
					if (isset($plan['changes'][$vareId])) {
						unset($plan['changes'][$vareId]);
						$plan['listed'][$vareId] = "its sales do not add up to the batches' rest ($reason)";
					}
				}
				foreach ($plan['changes'] as $vareId => $itemChanges) {
					$set = $where = $done = array();
					foreach ($itemChanges as $id => $change) {
						$set[] = "WHEN $id THEN $change[new]";
						$where[] = "(id = $id AND " . ($change['old'] === null ? 'beholdning IS NULL' : "beholdning = $change[old]") . ')';
						$done[] = "id $id " . ($change['old'] === null ? 'NULL' : $change['old']) . " -> $change[new]";
					}
					$card = batchStockStatusNumber($items[$vareId]['beholdning']);
					$cardCheck = $items[$vareId]['beholdning'] === null ? 'beholdning IS NULL' : "beholdning = $card";
					$qtxt = "UPDATE lagerstatus SET beholdning = CASE id " . implode(' ', $set) . " END WHERE vare_id = " . (int) $vareId;
					$qtxt.= " AND (" . implode(' OR ', $where) . ")";
					$qtxt.= " AND vare_id IN (SELECT id FROM varer WHERE id = " . (int) $vareId . " AND $cardCheck)";
					$written = db_modify($qtxt, __FILE__ . " linje " . __LINE__, false, null, true);
					if (!is_int($written) || $written !== count($itemChanges)) {
						// A sale, return, receipt or transfer changed the item since the snapshot: try again at the next login.
						$open = false;
						transaktion('rollback');
						error_log("Saldi $db: SST-1029 lagerstatus repair of item " . $items[$vareId]['varenr'] . " (vare_id $vareId) found it changed; rolled back, the next login tries again");
						return 'failed';
					}
					$repairedItems++;
					$addLog('item ' . $items[$vareId]['varenr'] . " (vare_id $vareId) " . implode(', ', $done));
					// For the flag: the figures by warehouse (and variant), the way the stock pages show them.
					$where = array();
					foreach ($rows[$vareId] as $row) {
						$where[(int) $row['id']] = 'lager ' . (int) $row['lager'] . ((int) $row['variant_id'] ? ' variant ' . (int) $row['variant_id'] : '');
					}
					$figures = array();
					foreach ($itemChanges as $id => $change) {
						$figures[] = $where[$id] . ' ' . ($change['old'] === null ? 'NULL' : $change['old']) . " -> $change[new]";
					}
					$addEntry($repairedText, $items[$vareId]['varenr'] . ' (' . implode('; ', $figures) . ')');
				}
				// The sales follow their batch's warehouse, so opening the item card counts them where lagerstatus has them.
				foreach ($salePlan['moves'] as $vareId => $expected) {
					$card = batchStockStatusNumber($items[$vareId]['beholdning']);
					$cardCheck = $items[$vareId]['beholdning'] === null ? 'beholdning IS NULL' : "beholdning = $card";
					$done = array();
					$moved = 0;
					$lastId = 0;
					do {
						// A page of the rows to move, in id order; the snapshot keeps every page consistent with the plan.
						$qtxt = "SELECT bs.id, bs.lager AS old_lager, $saleSql[new] AS new_lager FROM $saleSql[from] ";
						$qtxt.= "WHERE bs.vare_id = " . (int) $vareId . " AND bs.id > $lastId AND $saleSql[new] <> $saleSql[now] ORDER BY bs.id LIMIT 500";
						$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
						$page = array();
						$count = 0;
						while ($r = db_fetch_array($q)) {
							$old = ($r['old_lager'] === null || $r['old_lager'] === '') ? 'null' : (string) (int) $r['old_lager'];
							$page[$old . ':' . (int) $r['new_lager']][] = (int) $r['id'];
							$lastId = (int) $r['id'];
							$count++;
						}
						foreach ($page as $oldNew => $ids) {
							list($old, $new) = explode(':', $oldNew);
							$qtxt = "UPDATE batch_salg SET lager = " . (int) $new . " WHERE vare_id = " . (int) $vareId;
							$qtxt.= " AND id IN (" . implode(', ', $ids) . ") AND " . ($old === 'null' ? 'lager IS NULL' : 'lager = ' . (int) $old);
							$qtxt.= " AND vare_id IN (SELECT id FROM varer WHERE id = " . (int) $vareId . " AND $cardCheck)";
							$written = db_modify($qtxt, __FILE__ . " linje " . __LINE__, false, null, true);
							if (!is_int($written) || $written !== count($ids)) {
								$open = false;
								transaktion('rollback');
								error_log("Saldi $db: SST-1029 batch_salg warehouse repair of item " . $items[$vareId]['varenr'] . " (vare_id $vareId) found it changed; rolled back, the next login tries again");
								return 'failed';
							}
							$done[$oldNew] = (isset($done[$oldNew]) ? $done[$oldNew] : 0) + count($ids);
						}
						$moved += $count;
					} while ($count === 500);
					if ($moved !== (int) $expected) {
						$open = false;
						transaktion('rollback');
						error_log("Saldi $db: SST-1029 batch_salg warehouse repair of item " . $items[$vareId]['varenr'] . " (vare_id $vareId) moved $moved rows, planned $expected; rolled back, the next login tries again");
						return 'failed';
					}
					$text = array();
					foreach ($done as $oldNew => $n) {
						list($old, $new) = explode(':', $oldNew);
						$text[] = "$n from lager $old to $new";
					}
					$movedItems++;
					$movedRows += $moved;
					$addLog('item ' . $items[$vareId]['varenr'] . " (vare_id $vareId) sales " . implode(', ', $text));
				}
				foreach ($plan['listed'] + $salePlan['listed'] as $vareId => $reason) {
					$addEntry($listedText, $items[$vareId]['varenr']);
				}
				foreach ($plan['listed'] as $vareId => $reason) {
					$listedItems++;
					$addLog('item ' . $items[$vareId]['varenr'] . " (vare_id $vareId) left alone: $reason");
				}
				foreach ($salePlan['listed'] as $vareId => $reason) {
					$saleListedItems++;
					$addLog('item ' . $items[$vareId]['varenr'] . " (vare_id $vareId) sales left alone: $reason");
				}
				unset($items, $rests, $rows, $bought, $sold, $plan, $salePlan);
			} while ($pageSize === 1000);
			if ($logOmitted) {
				$logText .= "; ... $logOmitted more";
			}
			$summary = 'SST-1029 lagerstatus of items with batch control set to the rest of their batches: ' . $repairedItems . ' items repaired, ';
			$summary.= $listedItems . ' left alone for a manual check; ' . $movedRows . ' sales of ' . $movedItems . ' items moved to their batch\'s warehouse, ';
			$summary.= $saleListedItems . ' items\' sales left alone';
			// The flag says what changed, so support can answer why a figure moved without the server log: the items
			// left alone first (they need a hand), then the repaired ones with their figures before and after. The item
			// numbers come from the database in its own encoding, so whole entries are cut off, never bytes.
			$description = $summary . '.';
			$sections = array('Left alone' => $listedText, 'Repaired' => $repairedText);
			foreach ($sections as $label => $text) {
				if ($text === '') {
					continue;
				}
				foreach (explode(', ', $text) as $i => $entry) {
					$piece = ($i ? ', ' : " $label: ") . $entry;
					if (strlen($description) + strlen($piece) > 3900) {
						$description .= ' ...';
						break 2;
					}
					$description .= $piece;
				}
			}
			$qtxt = "INSERT INTO settings (var_name, var_grp, var_value, var_description, user_id) ";
			$qtxt.= "VALUES ('batch_stock_status', 'system', '" . date('Ymd') . "', '" . db_escape_string($description, false) . "', 0)";
			db_modify($qtxt, __FILE__ . " linje " . __LINE__);
			$open = false;
			transaktion('commit');
			// A failed statement rolls the whole transaction back on Postgres, the flag with it.
			if (!db_fetch_array(db_select($flagQuery, __FILE__ . " linje " . __LINE__))) {
				error_log("Saldi $db: SST-1029 lagerstatus repair was rolled back; the next login tries again");
				return 'failed';
			}
			if ($logText !== '') {
				error_log("Saldi $db: $summary ($logText)");
			}
			return 'done';
		} catch (Throwable $e) {
			// db_modify() throws instead of returning when $GLOBALS['db_throw_errors'] is set.
			if ($open) {
				transaktion('rollback');
			}
			error_log("Saldi $db: SST-1029 lagerstatus repair stopped (" . $e->getMessage() . "); rolled back, the next login tries again");
			return 'failed';
		} finally {
			db_select($unlock, __FILE__ . " linje " . __LINE__);
		}
	}
}
