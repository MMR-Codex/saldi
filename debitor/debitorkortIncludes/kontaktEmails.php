<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- debitor/debitorkortIncludes/kontaktEmails.php --- ver 5.1.1 --- 2026-12-22 ---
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
// 20261222 CL/MMR SST-1225 Created. The card's main «E-mail» field only holds the main address ('hoved', or a row without a type), or adresser.email when there is none.
//                 A typed address (for example 'ordre' for order confirmations) is listed under «Ekstra e-mails» and is never shown, saved or synced to adresser.email as the customer's e-mail.

/**
 * SQL condition that matches a customer's main address in kontakt_emails.
 */
function debitorkortMainEmailCondition(): string
{
	return "(email_type IS NULL OR trim(email_type) = '' OR lower(trim(email_type)) = 'hoved')";
}

/**
 * Loads the customer's addresses for the card. Slot 1 is the main address, or an empty slot with
 * id 0 and type 'hoved' when there is none; every other row follows from slot 2 in id order.
 *
 * @return array{ids: array<int, int|string>, vals: array<int, string>, types: array<int, string>, count: int}
 */
function debitorkortLoadKontaktEmails(int $id, string $charset): array
{
	$ids = array(1 => 0);
	$vals = array(1 => '');
	$types = array(1 => 'hoved');
	$count = 1;
	if ($id <= 0) {
		return array('ids' => $ids, 'vals' => $vals, 'types' => $types, 'count' => $count);
	}
	$q = db_select("SELECT id, email, email_type FROM kontakt_emails WHERE konto_id = '$id' ORDER BY id", __FILE__ . " linje " . __LINE__);
	while ($r = db_fetch_array($q)) {
		$type = trim((string)$r['email_type']);
		if (!$ids[1] && ($type === '' || strtolower($type) === 'hoved')) {
			$slot = 1;
		} else {
			$slot = ++$count;
		}
		$ids[$slot] = $r['id'];
		$vals[$slot] = htmlentities(trim((string)$r['email']), ENT_COMPAT, $charset);
		$types[$slot] = htmlentities($type, ENT_COMPAT, $charset);
	}
	return array('ids' => $ids, 'vals' => $vals, 'types' => $types, 'count' => $count);
}

/**
 * Copies the main address to adresser.email after a save, or clears adresser.email when the card
 * has no main address left. The card shows adresser.email in the empty main slot and saves it as
 * the main address, so a card without a main address after the save had an empty «E-mail» field.
 * A typed address never becomes the customer's e-mail.
 */
function debitorkortSyncMainEmail(int $id): void
{
	if ($id <= 0) return;
	$r = db_fetch_array(db_select("SELECT email FROM kontakt_emails WHERE konto_id = '$id' AND " . debitorkortMainEmailCondition() . " ORDER BY id LIMIT 1", __FILE__ . " linje " . __LINE__));
	$email = $r ? db_escape_string((string)$r['email']) : '';
	db_modify("UPDATE adresser SET email = '$email' WHERE id = '$id'", __FILE__ . " linje " . __LINE__);
}
