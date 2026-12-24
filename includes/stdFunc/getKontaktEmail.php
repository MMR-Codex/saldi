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
// Falls back to the main e-mail, then to adresser.email, if no matching kontakt_emails record found.
// 20260611 MJ Normalize email_type matching so purpose-specific emails are not skipped.
// 20261222 CL/SS SST-1225 A row of another type is never used: the type asked for, then the main e-mail (type hoved or no type), then adresser.email.
//                An Ordre address no longer becomes the invoice, statement or reminder address.
//                kontakt_email_is_primary() and kontakt_email_primary_sql() are the one check for the main e-mail.
//                kontakt_email_is_primary() trims only spaces, as SQL trim() does, so the two agree on a type with a tab (CodeRabbit).

/**
 * Whether a kontakt_emails row is the customer's main e-mail: type hoved, or no type.
 * @param string|null $email_type  kontakt_emails.email_type
 * @return bool
 */
function kontakt_email_is_primary($email_type) {
	return in_array(strtolower(trim((string)$email_type, ' ')), array('hoved', ''), true);
}

/**
 * The SQL condition for kontakt_email_is_primary(), on the kontakt_emails columns.
 * @return string
 */
function kontakt_email_primary_sql() {
	return "lower(trim(coalesce(email_type, ''))) IN ('hoved', '')";
}

/**
 * The customer's main e-mail: the first kontakt_emails row of type hoved or without a type.
 * @param int $konto_id  Customer ID (adresser.id)
 * @return string  Email address or empty string
 */
function kontakt_email_primary($konto_id) {
	$konto_id = intval($konto_id);
	$qtxt = "SELECT email FROM kontakt_emails WHERE konto_id = '$konto_id' AND " . kontakt_email_primary_sql() . " ORDER BY id LIMIT 1";
	$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
	return ($r && trim($r['email'])) ? trim($r['email']) : '';
}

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

	$primary = kontakt_email_primary($konto_id);
	if ($primary !== '') return $primary;

	// Final fallback: adresser.email
	$qtxt = "SELECT email FROM adresser WHERE id = '$konto_id'";
	$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
	if ($r && trim($r['email'])) return trim($r['email']);

	return '';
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

	$primary = kontakt_email_primary($konto_id);
	if ($primary !== '') return $primary;

	// Fallback to adresser.email
	$qtxt = "SELECT email FROM adresser WHERE id = '$konto_id'";
	$r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
	if ($r && trim($r['email'])) return trim($r['email']);

	return '';
}
?>
