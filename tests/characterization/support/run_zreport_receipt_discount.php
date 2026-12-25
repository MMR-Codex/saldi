<?php
// --- tests/characterization/support/run_zreport_receipt_discount.php ---
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261225 CL/MMR SST-1335 Child-process runner for ZReportReceiptDiscountTest: runs the real X/Z-report receipt function ordersWithDiscount() (debitor/pos_ordre_includes/report/rapportReceiptData.php) on register 1's sales of today.
//                 It runs in an isolated schema in the database named by the SALDI_ZREPORT_DSN environment variable (set by the test).
//                 It prints one JSON line: the number of discounted lines and their discount with VAT.
//                 Register 1 sold today 2 x 40 kr. (50 kr. with 25 % VAT) with 5 kr. off per item (rabatart 'amount'), which is 12,50 kr. off with VAT.
//                 It also sold 1 x 100 kr. (125 kr. with VAT) with 10 % off (12,50 kr. off with VAT) and a VAT-free 3 x 20 kr. with 2 kr. off per item (6 kr. off).
//                 Together that is 3 discounted lines and 31 kr.; a fourth line has no discount.
//                 Every PHP diagnostic fails the run (E_ALL). The date is bound as a query parameter.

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
$schema = 'zreport_receipt_discount_test_' . bin2hex(random_bytes(6));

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
require_once($root . '/debitor/pos_ordre_includes/report/rapportReceiptData.php');
$regnaar = 10;
$today = date('Y-m-d');
$exit = 0;
try {
	pg_query($connection, "CREATE SCHEMA $schema");
	pg_query($connection, "SET search_path TO $schema");
	pg_query($connection, "CREATE TABLE grupper (art text, kodenr text, fiscal_year int, box12 text, beskrivelse text)");
	pg_query($connection, "INSERT INTO grupper VALUES ('POS', '2', 10, '', NULL)");
	pg_query($connection, "CREATE TABLE report (id serial, date date, type text, description text, count int, total float, report_number int)");
	pg_query($connection, "CREATE TABLE ordrer (id int PRIMARY KEY, felt_5 text, fakturadate date, art text, felt_1 text, betalt numeric)");
	pg_query($connection, "CREATE TABLE ordrelinjer (ordre_id int, vare_id int, varenr text, pris numeric, antal numeric, rabat numeric, rabatart varchar(10), momssats numeric, vat_price numeric)");
	pg_query_params($connection, "INSERT INTO ordrer VALUES
		(1, '1', $1, 'PO', 'Kontant', 87.5),
		(2, '1', $1, 'PO', 'Visa', 112.5),
		(3, '1', $1, 'PO', 'Visa', 54)", array($today));
	pg_query($connection, "INSERT INTO ordrelinjer VALUES
		(1, 10, 'tilb', 40, 2, 5, 'amount', 25, 50),
		(2, 10, 'tilb', 100, 1, 10, '', 25, 125),
		(3, 20, 'gebyr', 20, 3, 2, 'amount', 0, 20),
		(3, 30, 'pose', 1, 1, 0, '', 25, 1.25)");

	$discount = ordersWithDiscount(1, $today);
	echo json_encode(array('count' => (int)$discount['count'], 'totalPrice' => round((float)$discount['totalPrice'], 2))), "\n";
} catch (Throwable $e) {
	echo "FAIL: " . get_class($e) . ": " . $e->getMessage() . "\n";
	$exit = 1;
} finally {
	pg_query($connection, "DROP SCHEMA IF EXISTS $schema CASCADE");
	pg_close($connection);
}
exit($exit);
