<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/orderIncludes/orderAccountLink.php --- ver 5.1.1 --- 2026-12-21 ---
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
// 20261221 CL/MMR SST-811 Created: the customer (konto_id) and account number (kontonr) a Gem of debitor/ordre.php saves.
//                 A number typed on an order already linked to a customer used to be saved next to the old konto_id, and the invoice went to the old customer.
// 20261221 CL/MMR SST-811 Codex round 2: the guarded move also matches an order whose stored kontonr is NULL (kontonr is null).

/**
 * The customer and account number a Gem of the sales order form (debitor/ordre.php) works on, from the posted Kontonr.
 * field and the posted hidden konto_id.
 *
 * - No customer posted (konto_id 0): as before (#20150222), the number is looked up among the debtors. Found, the order is
 *   linked to that debtor; not found, the number becomes '0'.
 * - A customer posted and the number posted back unchanged (the read-only field, as on almost every Gem): unchanged.
 * - A customer posted and another number typed: the page shows the Kontonr. field as an open field only when the order's
 *   stored number is empty or 0. Only then, and only while the order is not invoiced (status below 3) and still linked to
 *   the posted customer, is the typed number (trimmed) looked up. Found, the order moves to that debtor: konto_id and
 *   kontonr are written together, guarded by the order's state as it was read. Not found, the order stays with its
 *   customer and gets that customer's number, so the rest of the form is saved as usual. A form that is out of date (the
 *   order was invoiced, given a number or moved to another customer since it was drawn) changes nothing: the stored
 *   customer and number are kept.
 *
 * So the number a Gem saves never names another customer than the order's konto_id, which the posting follows
 * (includes/ordrefunc.php).
 *
 * @param int $orderId ordrer.id of the order being saved.
 * @param string $postedKontonr The posted Kontonr. field, raw (not escaped).
 * @param int $postedKontoId The posted hidden konto_id, 0 when none.
 * @return array{konto_id:int, kontonr:string} The customer and the account number, raw (not escaped), for the rest of the save.
 */
function orderAccountForPostedNumber(int $orderId, string $postedKontonr, int $postedKontoId): array
{
	if (!$postedKontoId) { #20150222
		$escaped = db_escape_string($postedKontonr);
		$r = db_fetch_array(db_select("select id from adresser where kontonr = '$escaped' and art = 'D'", __FILE__ . " linje " . __LINE__));
		$kontoId = (int)ifset($r, 'id', 0);
		if (!$kontoId) {
			return array('konto_id' => 0, 'kontonr' => '0');
		}
		db_modify("update ordrer set konto_id='$kontoId' where id='$orderId'", __FILE__ . " linje " . __LINE__);
		return array('konto_id' => $kontoId, 'kontonr' => $postedKontonr);
	}

	$order = db_fetch_array(db_select("select konto_id, kontonr, status from ordrer where id = '$orderId'", __FILE__ . " linje " . __LINE__));
	if (!$order) {
		return array('konto_id' => $postedKontoId, 'kontonr' => $postedKontonr);
	}
	$typed = trim($postedKontonr);
	$storedKontonr = (string)ifset($order, 'kontonr', '');
	$storedKontoId = (int)ifset($order, 'konto_id', 0);
	if ($typed === trim($storedKontonr)) {
		return array('konto_id' => $postedKontoId, 'kontonr' => $postedKontonr);
	}
	$openField = in_array(trim($storedKontonr), array('', '0'), true);
	if ((int)ifset($order, 'status', 0) >= 3 || !$openField || $storedKontoId !== $postedKontoId) {
		return array('konto_id' => $storedKontoId, 'kontonr' => $storedKontonr);
	}

	$linked = db_fetch_array(db_select("select kontonr from adresser where id = '$storedKontoId'", __FILE__ . " linje " . __LINE__));
	$linkedKontonr = $linked ? (string)ifset($linked, 'kontonr', '') : '';
	if ($linked && $typed === trim($linkedKontonr)) {
		return array('konto_id' => $storedKontoId, 'kontonr' => $linkedKontonr);
	}

	$escapedTyped = db_escape_string($typed);
	$found = db_fetch_array(db_select("select id, kontonr from adresser where kontonr = '$escapedTyped' and art = 'D'", __FILE__ . " linje " . __LINE__));
	$foundId = (int)ifset($found, 'id', 0);
	if (!$foundId) {
		return array('konto_id' => $storedKontoId, 'kontonr' => $linked ? $linkedKontonr : $storedKontonr);
	}

	$escapedFoundKontonr = db_escape_string((string)ifset($found, 'kontonr', ''));
	// The order's number as it was read: ordrer.kontonr may be NULL, which the page shows as the same open field as ''.
	$storedKontonrGuard = ifset($order, 'kontonr') === null ? 'kontonr is null' : "kontonr = '" . db_escape_string($storedKontonr) . "'";
	$qtxt = "update ordrer set konto_id = '$foundId', kontonr = '$escapedFoundKontonr' where id = '$orderId' ";
	$qtxt .= "and konto_id = '$storedKontoId' and $storedKontonrGuard and status < 3";
	db_modify($qtxt, __FILE__ . " linje " . __LINE__);
	// Read back what the order now has: when it was invoiced or changed in between, the guarded update wrote nothing.
	$order = db_fetch_array(db_select("select konto_id, kontonr from ordrer where id = '$orderId'", __FILE__ . " linje " . __LINE__));
	return array('konto_id' => (int)ifset($order, 'konto_id', 0), 'kontonr' => (string)ifset($order, 'kontonr', ''));
}
