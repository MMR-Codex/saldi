<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/orderIncludes/orderViewTotals.php --- ver 5.1.1 --- 2026-12-20 ---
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
// but WITHOUT ANY KIND OF CLAIM OR WARRANTY.
// See GNU General Public License for more details.
// http://www.saldi.dk/dok/GNU_GPL_v2.html
//
// Copyright (c) 2026-2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261220 CL/MMR SST-1081 Created. debitor/ordre.php stores an open order's totals (sum, kostpris, moms) when it draws the order.
//                 It now writes them only when they differ from the stored ones, and not for a session that may not change the order.
//                 Codex round 1: the three amounts are read as float once, for the comparison and the UPDATE.

/**
 * Whether this session may change sales orders, as the permission gate in includes/online.php decides a write: always
 * while role enforcement is 'log' (nothing is refused then), and under 'deny' for a role with write on Debitorordre or a
 * request the case exception (SST-967) admitted. An auditor session holds the read-only Revisor role under 'deny'.
 *
 * @return bool True when the session may change the order.
 */
function orderSessionMayWrite(): bool
{
	if (!function_exists('perm_enforcement_mode') || perm_enforcement_mode() !== 'deny') {
		return true;
	}
	if (!empty($GLOBALS['sst967_admitted'])) {
		return true;
	}
	return perm_can('debitor.ordre', 'write');
}

/**
 * Stores the totals the order page computed for an open order, when they differ from the stored ones (to the 3
 * decimals the columns hold, or a column is empty) and the session may change the order. Stale totals, left by a
 * change of the lines elsewhere, are still put right by a view, as the order list reads them.
 *
 * @param int|string $orderId  The order (ordrer.id).
 * @param float      $sum      The order's net amount.
 * @param float      $kostsum  The order's cost price, the sum of its lines' cost.
 * @param float      $moms     The order's VAT.
 * @param bool       $mayWrite Whether the session may change the order (orderSessionMayWrite()).
 * @return bool True when the totals were written.
 */
function orderStoreViewTotals($orderId, $sum, $kostsum, $moms, bool $mayWrite): bool
{
	$orderId = (int) $orderId;
	$sum = (float) $sum;
	$kostsum = (float) $kostsum;
	$moms = (float) $moms;
	if (!$mayWrite || $orderId < 1) {
		return false;
	}
	$stored = db_fetch_array(db_select("select sum, kostpris, moms from ordrer where id = '$orderId'", __FILE__ . " linje " . __LINE__));
	if (!$stored) {
		return false;
	}
	$changed = false;
	foreach (array('sum' => $sum, 'kostpris' => $kostsum, 'moms' => $moms) as $column => $value) {
		$current = ifset($stored, $column);
		if ($current === null || $current === '' || round((float) $current, 3) != round($value, 3)) {
			$changed = true;
		}
	}
	if (!$changed) {
		return false;
	}
	db_modify("update ordrer set sum=$sum,kostpris=$kostsum,moms=$moms where id=$orderId", __FILE__ . " linje " . __LINE__);
	return true;
}
