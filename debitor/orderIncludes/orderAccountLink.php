<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/orderIncludes/orderAccountLink.php --- ver 5.1.1 --- 2026-12-23 ---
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
// 20261222 CL/SZ SST-811 Review of PR #1590: orderAccountForPostedNumber() only looks the typed customer up and says the move; orderAccountMove() writes it.
//                debitor/ordre.php moves only on Gem, not on a case order, after the customer's card (header, lukket) is read and before anything is saved.
// 20261223 CL/SZ SST-811 Review of PR #1590, round 2: orderAccountTypedNumberMoves() tells the page that a typed number would move the order, so another button than Gem is refused instead of carrying on with the old customer.
//                A number of only spaces is not looked up.

/**
 * The customer and account number a Gem of the sales order form (debitor/ordre.php) works on, from the posted Kontonr.
 * field and the posted hidden konto_id.
 *
 * - No customer posted (konto_id 0): as before (#20150222), the number is looked up among the debtors. Found, the order is
 *   linked to that debtor; not found, the number becomes '0'.
 * - A customer posted and the number posted back unchanged (the read-only field, as on almost every Gem): unchanged.
 * - A customer posted and another number typed: the page shows the Kontonr. field as an open field only when the order's
 *   stored number is empty or 0. Only then, and only while the order is not invoiced (status below 3) and still linked to
 *   the posted customer, is the typed number (trimmed) looked up. Found, the order is to move to that debtor: the result
 *   names it and 'move' holds the order's state as it was read, for orderAccountMove(), which writes it. Nothing is
 *   written here: the caller first reads the new customer's card (its header, and whether it is closed). Not found, the
 *   order stays with its customer and gets that customer's number, so the rest of the form is saved as usual. A form that
 *   is out of date (the order was invoiced, given a number or moved to another customer since it was drawn) changes
 *   nothing: the stored customer and number are kept. So does a typed number when $mayMove is false (another button than
 *   Gem, or a case order, whose customer is the case's).
 *
 * So the number a Gem saves never names another customer than the order's konto_id, which the posting follows
 * (includes/ordrefunc.php).
 *
 * @param int $orderId ordrer.id of the order being saved.
 * @param string $postedKontonr The posted Kontonr. field, raw (not escaped).
 * @param int $postedKontoId The posted hidden konto_id, 0 when none.
 * @param bool $mayMove Whether a typed number may move the order to another customer (Gem, not a case order).
 * @return array{konto_id:int, kontonr:string, move:array{konto_id:int, kontonr:?string}|null} The customer and the
 *         account number, raw (not escaped), for the rest of the save; 'move' the order's state as read when it is to move.
 */
function orderAccountForPostedNumber(int $orderId, string $postedKontonr, int $postedKontoId, bool $mayMove = true): array
{
	if (!$postedKontoId) { #20150222
		$escaped = db_escape_string($postedKontonr);
		$r = db_fetch_array(db_select("select id from adresser where kontonr = '$escaped' and art = 'D'", __FILE__ . " linje " . __LINE__));
		$kontoId = (int)ifset($r, 'id', 0);
		if (!$kontoId) {
			return array('konto_id' => 0, 'kontonr' => '0', 'move' => null);
		}
		db_modify("update ordrer set konto_id='$kontoId' where id='$orderId'", __FILE__ . " linje " . __LINE__);
		return array('konto_id' => $kontoId, 'kontonr' => $postedKontonr, 'move' => null);
	}

	$order = db_fetch_array(db_select("select konto_id, kontonr, status from ordrer where id = '$orderId'", __FILE__ . " linje " . __LINE__));
	if (!$order) {
		return array('konto_id' => $postedKontoId, 'kontonr' => $postedKontonr, 'move' => null);
	}
	$typed = trim($postedKontonr);
	$storedKontonr = (string)ifset($order, 'kontonr', '');
	$storedKontoId = (int)ifset($order, 'konto_id', 0);
	if ($typed === trim($storedKontonr)) {
		return array('konto_id' => $postedKontoId, 'kontonr' => $postedKontonr, 'move' => null);
	}
	if ($typed === '') {
		// Only spaces: no number to look up (a debtor card may have a blank one), so the stored customer and number are kept.
		return array('konto_id' => $storedKontoId, 'kontonr' => $storedKontonr, 'move' => null);
	}
	$openField = in_array(trim($storedKontonr), array('', '0'), true);
	if ((int)ifset($order, 'status', 0) >= 3 || !$openField || $storedKontoId !== $postedKontoId) {
		return array('konto_id' => $storedKontoId, 'kontonr' => $storedKontonr, 'move' => null);
	}

	$linked = db_fetch_array(db_select("select kontonr from adresser where id = '$storedKontoId'", __FILE__ . " linje " . __LINE__));
	$linkedKontonr = $linked ? (string)ifset($linked, 'kontonr', '') : '';
	if ($linked && $typed === trim($linkedKontonr)) {
		return array('konto_id' => $storedKontoId, 'kontonr' => $linkedKontonr, 'move' => null);
	}

	$escapedTyped = db_escape_string($typed);
	$found = $mayMove ? db_fetch_array(db_select("select id, kontonr from adresser where kontonr = '$escapedTyped' and art = 'D'", __FILE__ . " linje " . __LINE__)) : false;
	$foundId = (int)ifset($found, 'id', 0);
	if (!$foundId) {
		return array('konto_id' => $storedKontoId, 'kontonr' => $linked ? $linkedKontonr : $storedKontonr, 'move' => null);
	}
	// The order's number as it was read: ordrer.kontonr may be NULL, which the page shows as the same open field as ''.
	$move = array('konto_id' => $storedKontoId, 'kontonr' => ifset($order, 'kontonr') === null ? null : $storedKontonr);
	return array('konto_id' => $foundId, 'kontonr' => (string)ifset($found, 'kontonr', ''), 'move' => $move);
}

/**
 * Moves the order to the customer orderAccountForPostedNumber() found: konto_id and kontonr are written together, only
 * while the order is still as it was read ($move: its customer and number) and not invoiced.
 *
 * @param int $orderId ordrer.id
 * @param array{konto_id:int, kontonr:?string} $move the 'move' orderAccountForPostedNumber() returned
 * @param int $kontoId the new customer (adresser.id)
 * @param string $kontonr the new customer's number, raw (not escaped)
 * @return bool true when the order was moved; false when it changed since the form was drawn (nothing written)
 */
function orderAccountMove(int $orderId, array $move, int $kontoId, string $kontonr): bool
{
	$storedKontoId = (int)$move['konto_id'];
	$storedKontonrGuard = $move['kontonr'] === null ? 'kontonr is null' : "kontonr = '" . db_escape_string((string)$move['kontonr']) . "'";
	$qtxt = "update ordrer set konto_id = '$kontoId', kontonr = '" . db_escape_string($kontonr) . "' where id = '$orderId' ";
	$qtxt .= "and konto_id = '$storedKontoId' and $storedKontonrGuard and status < 3";
	db_modify($qtxt, __FILE__ . " linje " . __LINE__);
	// Read back what the order now has: when it was invoiced or changed in between, the guarded update wrote nothing.
	$order = db_fetch_array(db_select("select konto_id, kontonr from ordrer where id = '$orderId'", __FILE__ . " linje " . __LINE__));
	return $order && (int)ifset($order, 'konto_id', 0) === $kontoId && (string)ifset($order, 'kontonr', '') === $kontonr;
}

/**
 * Whether a Gem of this form would move the order to another customer: the posted Kontonr. names another debtor than
 * the order's (orderAccountForPostedNumber() with $mayMove true says a move). Only Gem moves the order, so the page
 * refuses another button that acts on the order while such a number is typed, instead of carrying on with the old
 * customer (Fakturér would post the invoice to it). Nothing is written.
 *
 * @param int $orderId ordrer.id of the order being saved.
 * @param string $postedKontonr The posted Kontonr. field, raw (not escaped).
 * @param int $postedKontoId The posted hidden konto_id, 0 when none.
 * @return bool true when a Gem would move the order; false for an order without a customer, whose lookup links it as before.
 */
function orderAccountTypedNumberMoves(int $orderId, string $postedKontonr, int $postedKontoId): bool
{
	if (!$orderId || !$postedKontoId || trim($postedKontonr) === '') {
		return false;
	}
	$account = orderAccountForPostedNumber($orderId, $postedKontonr, $postedKontoId, true);
	return $account['move'] !== null;
}
