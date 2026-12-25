<?php
// --- tests/characterization/support/run_zreport_amount_discount.php ---
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261225 CL/MMR SST-1322 Child-process runner for ZReportAmountDiscountTest: runs the real X/Z-report functions (debitor/pos_ordre_includes/report/rapportData.php) on register 1's sales of today.
//                 It runs in an isolated schema in the database named by the SALDI_ZREPORT_DSN environment variable (set by the test).
//                 It prints one JSON line: the VAT section (vatPayments()) and the turnover (calculateTurnover()).
//                 Register 1 sold today 2 x 40 kr. with a discount of 5 kr. per item (rabatart 'amount', 70 kr. without VAT) and 1 x 100 kr. with a discount of 10 % (90 kr. without VAT).
//                 Both have 25 % VAT: 160 kr. without VAT, 200 kr. with VAT.
// 20261225 CL/MMR SST-1322 A third, VAT-free sale has two lines of 0,5 x 99,97 kr. with 20 kr. off: each line is 39,985, settled as 39,99, so 79,98 (Codex round 1).
//                 The report counts 239,98 without VAT and 279,98 with VAT.
//                 Every PHP diagnostic fails the run (E_ALL).

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	throw new ErrorException($message, 0, $severity, $file, $line);
});
$dsn = getenv('SALDI_ZREPORT_DSN');
if (!extension_loaded('pgsql') || !$dsn) {
	fwrite(STDERR, "SALDI_ZREPORT_DSN and the pgsql extension are required\n");
	exit(2);
}
$connection = pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW);
$schema = 'zreport_amount_discount_test_' . bin2hex(random_bytes(6));

/** @return PgSql\Result */
function db_select($sql, $location) { return pg_query($GLOBALS['connection'], $sql); }
/** @return array|false */
function db_fetch_array($query) { return pg_fetch_assoc($query); }
/** @return string */
function db_escape_string($value) { return pg_escape_string($GLOBALS['connection'], (string)$value); }
$root = dirname(__DIR__, 3);
require_once($root . '/includes/std_func.php');
require_once($root . '/debitor/pos_ordre_includes/helperMethods/helperFunc.php');
require_once($root . '/debitor/pos_ordre_includes/helperMethods/helperFuncII.php');
require_once($root . '/debitor/pos_ordre_includes/report/reportSubtract.php');
require_once($root . '/debitor/pos_ordre_includes/report/rapportData.php');
$regnaar = 10;
$today = date('Y-m-d');
$exit = 0;
try {
	pg_query($connection, "CREATE SCHEMA $schema");
	pg_query($connection, "SET search_path TO $schema");
	pg_query($connection, "CREATE TABLE grupper (art text, kodenr text, fiscal_year int, box12 text, beskrivelse text)");
	pg_query($connection, "INSERT INTO grupper VALUES ('POS', '2', 10, '', NULL), ('VG', '4', 10, NULL, 'Tilbehør')");
	pg_query($connection, "CREATE TABLE report (id serial, date date, type text, description text, count int, total float, report_number int)");
	pg_query($connection, "CREATE TABLE ordrer (id int PRIMARY KEY, felt_5 text, fakturadate date, art text, felt_1 text, betalt numeric)");
	pg_query($connection, "CREATE TABLE ordrelinjer (ordre_id int, vare_id int, varenr text, pris numeric, antal numeric, rabat numeric, rabatart varchar(10), momssats numeric, vat_price numeric)");
	pg_query($connection, "INSERT INTO ordrer VALUES
		(1, '1', '$today', 'PO', 'Kontant', 87.5),
		(2, '1', '$today', 'PO', 'Visa', 112.5),
		(3, '1', '$today', 'PO', 'Visa', 79.98)");
	pg_query($connection, "INSERT INTO ordrelinjer VALUES
		(1, 10, 'tilb', 40, 2, 5, 'amount', 25, 50),
		(2, 10, 'tilb', 100, 1, 10, '', 25, 125),
		(3, 20, 'gebyr', 99.97, 0.5, 20, 'amount', 0, 99.97),
		(3, 20, 'gebyr', 99.97, 0.5, 20, 'amount', 0, 99.97)");

	$vatRows = vatPayments(1, $today);
	$vat = array();
	foreach ($vatRows as $key => $row) {
		$vat[(string)$key] = round((float)ifset($row, 'price', 0), 2);
	}
	$turnover = calculateTurnover(1, $today);
	echo json_encode(array('vat' => $vat,
		'turnoverWithoutVat' => round((float)$turnover['turnoverWithoutVat'], 2),
		'turnoverWithVat' => round((float)$turnover['turnoverWithVat'], 2))), "\n";
} catch (Throwable $e) {
	echo "FAIL: " . get_class($e) . ": " . $e->getMessage() . "\n";
	$exit = 1;
} finally {
	pg_query($connection, "DROP SCHEMA IF EXISTS $schema CASCADE");
	pg_close($connection);
}
exit($exit);
