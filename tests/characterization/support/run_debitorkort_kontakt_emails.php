<?php
// --- tests/characterization/support/run_debitorkort_kontakt_emails.php ---
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261222 CL/MMR SST-1225 Child-process runner for DebitorkortKontaktEmailsTest.
//                 A customer card with only typed addresses (for example 'ordre') must not show, save or use one of them as the customer's e-mail.
//                 It runs the real debitorkortIncludes/kontaktEmails.php and includes/stdFunc/getKontaktEmail.php against an isolated schema in the database named by SALDI_KONTAKT_EMAILS_DSN.
//                 It prints one "PASS: <label>" per check, and "FAIL: <label>" plus exit 1 on the first failure.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	throw new ErrorException($message, 0, $severity, $file, $line);
});
$dsn = getenv('SALDI_KONTAKT_EMAILS_DSN');
if (!extension_loaded('pgsql') || !$dsn) {
	fwrite(STDERR, "SALDI_KONTAKT_EMAILS_DSN and the pgsql extension are required\n");
	exit(2);
}
$connection = pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW);
$schema = 'kontakt_emails_test_' . bin2hex(random_bytes(6));

/** @return PgSql\Result */
function db_select($sql, $location) { return pg_query($GLOBALS['connection'], $sql); }
/** @return array|false */
function db_fetch_array($query) { return pg_fetch_array($query); }
/** @return PgSql\Result */
function db_modify($sql, $location) { return pg_query($GLOBALS['connection'], $sql); }
/** @return string */
function db_escape_string($value) { return pg_escape_string($GLOBALS['connection'], (string)$value); }
require_once(__DIR__ . '/../../../debitor/debitorkortIncludes/kontaktEmails.php');
require_once(__DIR__ . '/../../../includes/stdFunc/getKontaktEmail.php');

/** @return void */
function check($condition, $message) {
	if (!$condition) {
		echo "FAIL: $message\n";
		throw new RuntimeException($message);
	}
	echo "PASS: $message\n";
}
/** @return void */
function run($sql) { pg_query($GLOBALS['connection'], $sql); }
/** @return string */
function cardEmail($id) { return (string)pg_fetch_result(pg_query($GLOBALS['connection'], "SELECT coalesce(email,'') FROM adresser WHERE id = $id"), 0); }

try {
	run("CREATE SCHEMA $schema");
	run("SET search_path TO $schema");
	run("CREATE TABLE adresser (id int PRIMARY KEY, kontonr text, firmanavn text, email text)");
	run("CREATE TABLE kontakt_emails (id serial PRIMARY KEY, konto_id int NOT NULL, email varchar(255) NOT NULL, email_type varchar(50) DEFAULT '')");

	// The customer's case: no main address, only the warehouse address for order confirmations.
	run("INSERT INTO adresser (id,kontonr,firmanavn,email) VALUES (1,'1001','Kun ordre-mail','')");
	run("INSERT INTO kontakt_emails (konto_id,email,email_type) VALUES (1,'ordre@lager.test','ordre')");
	$card = debitorkortLoadKontaktEmails(1, 'UTF-8');
	check($card['ids'][1] === 0 && $card['vals'][1] === '' && $card['types'][1] === 'hoved',
		'A card with only an ordre address shows an empty «E-mail» field');
	check($card['count'] === 2 && $card['vals'][2] === 'ordre@lager.test' && $card['types'][2] === 'ordre' && $card['rows'] === 1,
		'The ordre address is listed under «Ekstra e-mails» with its own type');
	debitorkortSyncMainEmail(1, false);
	check(cardEmail(1) === '', 'Saving that card does not make the ordre address the customer\'s e-mail');
	check(getKontaktEmail(1, 'faktura') === '' && getKontaktEmail(1, 'kontoudtog') === '' && getKontaktEmail(1, '') === '',
		'The ordre address is not used for invoices, statements or as the general e-mail');
	check(getKontaktEmail(1, 'ordre') === 'ordre@lager.test', 'The ordre address is still used for orders');

	// Typing a main address on that card inserts a new main row (slot 1 had id 0); the ordre row stays.
	run("INSERT INTO kontakt_emails (konto_id,email,email_type) VALUES (1,'faktura@kunde.test','hoved')");
	$card = debitorkortLoadKontaktEmails(1, 'UTF-8');
	debitorkortSyncMainEmail(1, false);
	check($card['vals'][1] === 'faktura@kunde.test' && $card['vals'][2] === 'ordre@lager.test' && cardEmail(1) === 'faktura@kunde.test',
		'A main address added later becomes the «E-mail» field and the customer\'s e-mail, though its id is higher');
	check(getKontaktEmail(1, 'faktura') === 'faktura@kunde.test' && getKontaktEmail(1, 'ordre') === 'ordre@lager.test',
		'Invoices fall back to the main address, orders keep the ordre address');

	// Earlier saves copied the ordre address into adresser.email; the card does not show it as the main address.
	run("INSERT INTO adresser (id,kontonr,firmanavn,email) VALUES (2,'1002','Gammel kopi','ordre@lager.test')");
	run("INSERT INTO kontakt_emails (konto_id,email,email_type) VALUES (2,'ordre@lager.test','ordre')");
	$card = debitorkortLoadKontaktEmails(2, 'UTF-8');
	check($card['vals'][1] === '' && $card['rows'] === 1, 'A card whose adresser.email holds an old copy of the ordre address still loads with an empty main slot');
	debitorkortSyncMainEmail(2, false);
	check(cardEmail(2) === 'ordre@lager.test', 'Without a main address a save leaves adresser.email as it was (data is repaired separately)');
	check(getKontaktEmail(2, 'faktura') === '' && getAllKontaktEmails(2, 'rykker') === '' && getAllKontaktEmails(2, 'faktura') === '',
		'That old copy in adresser.email is not used for invoices or reminders');

	// Clearing the main address clears adresser.email.
	run("INSERT INTO adresser (id,kontonr,firmanavn,email) VALUES (3,'1003','Ryddet','hoved@kunde.test')");
	run("INSERT INTO kontakt_emails (konto_id,email,email_type) VALUES (3,'tilbud@kunde.test','tilbud')");
	debitorkortSyncMainEmail(3, true);
	check(cardEmail(3) === '', 'A save that removed the main address clears adresser.email');

	// Rows without a type count as the main address, as before; a second main row keeps its type in the extras.
	run("INSERT INTO adresser (id,kontonr,firmanavn,email) VALUES (4,'1004','Uden type','')");
	run("INSERT INTO kontakt_emails (konto_id,email,email_type) VALUES (4,'faktura@x.test','faktura'),(4,'blank@x.test',''),(4,'hoved2@x.test','hoved')");
	$card = debitorkortLoadKontaktEmails(4, 'UTF-8');
	debitorkortSyncMainEmail(4, false);
	check($card['vals'][1] === 'blank@x.test' && $card['types'][1] === '' && cardEmail(4) === 'blank@x.test',
		'A row without a type is the main address');
	check($card['count'] === 3 && $card['vals'][2] === 'faktura@x.test' && $card['vals'][3] === 'hoved2@x.test' && $card['types'][3] === 'hoved',
		'The other rows follow in id order with their own types');

	// A card with a main address first works as before.
	run("INSERT INTO adresser (id,kontonr,firmanavn,email) VALUES (5,'1005','Normal','')");
	run("INSERT INTO kontakt_emails (konto_id,email,email_type) VALUES (5,'hoved@n.test','hoved'),(5,'rykker@n.test','rykker')");
	$card = debitorkortLoadKontaktEmails(5, 'UTF-8');
	debitorkortSyncMainEmail(5, false);
	check($card['vals'][1] === 'hoved@n.test' && $card['vals'][2] === 'rykker@n.test' && cardEmail(5) === 'hoved@n.test'
		&& getKontaktEmail(5, 'rykker') === 'rykker@n.test' && getKontaktEmail(5, 'faktura') === 'hoved@n.test'
		&& getAllKontaktEmails(5, 'rykker') === 'rykker@n.test' && getAllKontaktEmails(5, 'faktura') === 'hoved@n.test',
		'A card with a main address first works as before');

	// A customer with no kontakt_emails rows falls back to adresser.email, as before.
	run("INSERT INTO adresser (id,kontonr,firmanavn,email) VALUES (6,'1006','Gammelt kort','gammel@kunde.test')");
	$card = debitorkortLoadKontaktEmails(6, 'UTF-8');
	check($card['rows'] === 0 && getKontaktEmail(6, 'faktura') === 'gammel@kunde.test' && getAllKontaktEmails(6, 'rykker') === 'gammel@kunde.test',
		'A customer without kontakt_emails rows still uses adresser.email');
	check(debitorkortLoadKontaktEmails(0, 'UTF-8')['ids'] === array(1 => 0), 'A new card gets an empty main slot');
} finally {
	pg_query($connection, "DROP SCHEMA IF EXISTS $schema CASCADE");
	pg_close($connection);
}
