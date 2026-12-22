<?php
// --- includes/stdFunc/getKontaktEmail.php --- ver 5.1.1 --- 2026-12-22 ---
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
//
// Copyright (c) 2008-2026 Danosoft ApS
// ----------------------------------------------------------------------
// Retrieves email(s) from kontakt_emails table by konto_id and optional email_type.
// Falls back to adresser.email if no matching kontakt_emails record found.
// 20260611 MJ Normalize email_type matching so purpose-specific emails are not skipped.
// 20261222 CL/MMR SST-1225 Both lookups fall back to the main address, never to an address of another type, and use adresser.email only for a customer without kontakt_emails rows.

/**
 * Get customer email by type from kontakt_emails table.
 * @param int $konto_id  Customer ID (adresser.id)
 * @param string $email_type  Email type: 'tilbud', 'ordre', 'faktura', 'kontoudtog', 'rykker', 'andet' (optional)
 * @return string  Email address or empty string
 */
function getKontaktEmail($konto_id, $email_type = '') {
	$konto_id = intval($konto_id);
	if (!$konto_id) return '';

	// If specific type requested, try that first
	if ($email_type) {
		$email_type = db_escape_string(strtolower(trim($email_type)));
		$qtxt = "SELECT email FROM kontakt_emails WHERE konto_id = '$konto_id' AND lower(trim(email_type)) = '$email_type' ORDER BY id LIMIT 1";
		$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
		if ($r && trim($r['email'])) return trim($r['email']);
	}

	// Fallback: the main address, never an address of another type (SST-1225)
	$main = kontaktEmailMainFallback($konto_id);
	return $main ? $main[0] : '';
}

/**
 * The fallback when no address of the requested type exists: the customer's main address(es)
 * ('hoved', or rows without a type). adresser.email is only used for a customer with no
 * kontakt_emails rows at all (older cards); once rows exist it may hold a typed address copied
 * there by an earlier card save, so an 'ordre' address never becomes the invoice e-mail.
 * @param int $konto_id  Customer ID (adresser.id), already an int
 * @return array<int, string>  Addresses in id order (the first is the main address), or an empty array
 */
function kontaktEmailMainFallback($konto_id) {
	$emails = array();
	$rows = 0;
	$q = db_select("SELECT email, email_type FROM kontakt_emails WHERE konto_id = '$konto_id' ORDER BY id", __FILE__ . " linje " . __LINE__);
	while ($r = db_fetch_array($q)) {
		$rows++;
		$type = strtolower(trim((string)$r['email_type']));
		if (($type === '' || $type === 'hoved') && trim($r['email'])) $emails[] = trim($r['email']);
	}
	if ($emails || $rows) return $emails;

	$r = db_fetch_array(db_select("SELECT email FROM adresser WHERE id = '$konto_id'", __FILE__ . " linje " . __LINE__));
	if ($r && trim($r['email'])) return array(trim($r['email']));
	return array();
}

/**
 * Get all customer emails of a specific type from kontakt_emails table.
 * Returns semicolon-separated string of emails for the given type.
 * @param int $konto_id  Customer ID (adresser.id)
 * @param string $email_type  Email type filter (optional - returns all if empty)
 * @return string  Semicolon-separated email addresses
 */
function getAllKontaktEmails($konto_id, $email_type = '') {
	$konto_id = intval($konto_id);
	if (!$konto_id) return '';

	$emails = array();
	if ($email_type) {
		$email_type = db_escape_string(strtolower(trim($email_type)));
		$qtxt = "SELECT email FROM kontakt_emails WHERE konto_id = '$konto_id' AND lower(trim(email_type)) = '$email_type' ORDER BY id";
	} else {
		$qtxt = "SELECT email FROM kontakt_emails WHERE konto_id = '$konto_id' ORDER BY id";
	}
	$q = db_select($qtxt, __FILE__ . " linje " . __LINE__);
	while ($r = db_fetch_array($q)) {
		if (trim($r['email'])) $emails[] = trim($r['email']);
	}

	if (count($emails)) return implode(';', $emails);

	// Fallback: the main address, or adresser.email on a customer without kontakt_emails rows (SST-1225)
	$main = kontaktEmailMainFallback($konto_id);
	return $main ? $main[0] : '';
}
?>
