<?php
// --- tests/characterization/support/run_zreport_vat_groups.php ---
// Copyright (c) 2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261225 CL/MMR SST-1306 Child-process runner for ZReportVatAndGroupTotalsTest: runs the real X/Z-report functions (debitor/pos_ordre_includes/report/rapportData.php) on register 1's sales of today.
//                 It runs in an isolated schema in the database named by the SALDI_ZREPORT_DSN environment variable (set by the test).
//                 It prints one JSON line: the VAT section (vatPayments()), the item groups (productGroupDescription()) and the turnover (calculateTurnover()).
//                 Register 1 sold today 1 x 100 kr. (125 with 25 % VAT) and 1 x 99.20 kr. (124 with VAT) in item group Tilbehør, and 1 x 50 kr. in the VAT-free item group Gebyr.
// 20261225 CL/MMR SST-1306 Every PHP diagnostic fails the run (E_ALL), except the known legacy warnings, which are counted and reported (review round 1).
//                 Those are setCountAndTotal()'s count/sellPrice keys and, without the fix, vatPayments()'s price key.
// 20261225 CL/MMR SST-1322 The ordrelinjer table gets the rabatart column (discount in kroner or percent), which the report now reads.
// 20261225 CL/MMR SST-1322 Loads includes/std_func.php (afrund(), ifset()), which the report functions now use (Codex round 1).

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
$schema = 'zreport_vat_groups_test_' . bin2hex(random_bytes(6));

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
	pg_query($connection, "INSERT INTO grupper VALUES ('POS', '2', 10, '', NULL), ('VG', '4', 10, NULL, 'Tilbehør'), ('VG', '5', 10, NULL, 'Gebyr')");
	pg_query($connection, "CREATE TABLE report (id serial, date date, type text, description text, count int, total float, report_number int)");
	pg_query($connection, "CREATE TABLE ordrer (id int PRIMARY KEY, felt_5 text, fakturadate date, art text, felt_1 text, betalt numeric)");
	pg_query($connection, "CREATE TABLE ordrelinjer (ordre_id int, vare_id int, varenr text, pris numeric, antal numeric, rabat numeric, momssats numeric, vat_price numeric, rabatart varchar(10))");
	pg_query($connection, "CREATE TABLE varer (id int, varenr text, gruppe text)");
	pg_query($connection, "CREATE TABLE batch_salg (vare_id int, ordre_id int, fakturadate date, antal numeric, pris numeric)");
	pg_query($connection, "INSERT INTO varer VALUES (10, 'tilb', '4'), (20, 'gebyr', '5')");
	pg_query($connection, "INSERT INTO ordrer VALUES
		(1, '1', '$today', 'PO', 'Visa', 125),
		(2, '1', '$today', 'PO', 'Kontant', 124),
		(3, '1', '$today', 'PO', 'Visa', 50)");
	pg_query($connection, "INSERT INTO ordrelinjer VALUES
		(1, 10, 'tilb', 100, 1, 0, 25, 125),
		(2, 10, 'tilb', 99.2, 1, 0, 25, 124),
		(3, 20, 'gebyr', 50, 1, 0, 0, 50)");
	pg_query($connection, "INSERT INTO batch_salg VALUES (10, 1, '$today', 1, 100), (10, 2, '$today', 1, 99.2), (20, 3, '$today', 1, 50)");

	// Before SST-1306 vatPayments() added to a 'price' key that did not exist yet: that warning is counted and reported,
	// so the run on a tree without the fix still shows its numbers; any other diagnostic fails the run.
	$priceWarnings = 0;
	set_error_handler(function($severity, $message, $file, $line) use (&$priceWarnings) {
		if ($message === 'Undefined array key "price"' && basename($file) === 'rapportData.php') {
			$priceWarnings++;
			return true;
		}
		throw new ErrorException($message, 0, $severity, $file, $line);
	});
	$vatRows = vatPayments(1, $today);
	restore_error_handler();
	fwrite(STDERR, "NOTE: vatPayments() raised the legacy 'Undefined array key \"price\"' warning $priceWarnings time(s)\n");
	$vat = array();
	foreach ($vatRows as $key => $row) {
		$vat[(string)$key] = round((float)($row['price'] ?? 0), 2);
	}
	// setCountAndTotal() reads the group's count/sellPrice keys before setting them (legacy, not changed here): only those
	// two warnings are allowed, counted and reported; any other diagnostic still fails the run.
	$knownWarnings = 0;
	set_error_handler(function($severity, $message, $file, $line) use (&$knownWarnings) {
		if (in_array($message, array('Undefined array key "count"', 'Undefined array key "sellPrice"'), true) && basename($file) === 'rapportData.php') {
			$knownWarnings++;
			return true;
		}
		throw new ErrorException($message, 0, $severity, $file, $line);
	});
	$groupRows = productGroupDescription(1, $today);
	restore_error_handler();
	fwrite(STDERR, "NOTE: setCountAndTotal() raised the known legacy count/sellPrice warnings $knownWarnings time(s)\n");
	$groups = array();
	foreach ($groupRows as $row) {
		if (isset($row['description'])) $groups[$row['description']] = round((float)$row['sellPrice'], 2);
	}
	$turnover = calculateTurnover(1, $today);
	echo json_encode(array('vat' => $vat, 'groups' => $groups,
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
