<?php
// tests/characterization/support/run_kontrolspor_filters.php
//
// Child-process runner for KontrolsporFilterMysqlTest: builds Finans > Kontrolspor's filters with the real udvaelg()
// (includes/udvaelg.php) and the field and field type finans/kontrolspor.php passes for each, and runs them on a table
// of entries.
//
// argv: 1 = mode
//       pgsql <tenant db>   run on a temporary table in the caller-owned PostgreSQL test tenant
//       mysql <socket> [UTF8|LATIN9]
//                           run on a table in a scratch database on this MySQL/MariaDB server (db_type mysqli, the real
//                           db_connect(), db_select() and db_escape_string()), on a UTF-8 (default) or a LATIN9
//                           installation's connection (latin1 table); SALDI_TEST_MYSQL_USER/_PASS, default root
//       sql mysqli          only build the filters for db_type mysqli, with no server (db_escape_string() stands in for
//                           mysqli_real_escape_string(): a backslash before \, ', ", NUL, CR, LF and Ctrl-Z)
// Prints one JSON line: per case the filter and, when run, the ids of the entries it keeps (or the database error).
//
// History:
// 20261225 CL/MMR SST-1320 Created.
// 20261225 CL/MMR SST-1320 Cases for an apostrophe at the end, a backslash, Danish letters, no match and a LATIN9 connection (Codex round 1).
//                 All diagnostics are reported during the MySQL setup too.

if ($argc < 3) {
    fwrite(STDERR, "usage: php run_kontrolspor_filters.php pgsql <tenant_db> | mysql <socket> | sql mysqli\n");
    exit(2);
}
$mode = $argv[1];
$root = dirname(__DIR__, 3);

/** What the user types in a Kontrolspor field (the page's variable for it) and the entries that hold it. */
$cases = [
    'Søgetekst husleje' => ['beskrivelse', 'husleje'],
    'Søgetekst HUS*' => ['beskrivelse', 'HUS*'],
    "Søgetekst o'brien" => ['beskrivelse', "o'brien"],
    'Søgetekst varekøb' => ['beskrivelse', 'varekøb'],
    "Søgetekst o'" => ['beskrivelse', "o'"],
    "Søgetekst O'B*" => ['beskrivelse', "O'B*"],
    'Søgetekst a\\b' => ['beskrivelse', 'a\\b'],
    'Søgetekst ab' => ['beskrivelse', 'ab'],
    "Søgetekst 's c:\\t" => ['beskrivelse', "'s c:\\t"],
    'Søgetekst ÆBLE' => ['beskrivelse', 'ÆBLE'],
    'Søgetekst æble*' => ['beskrivelse', 'æble*'],
    'Søgetekst ???' => ['beskrivelse', '???'],
    'Fakturanr. 1001' => ['fakturanumre', '1001'],
    'Fakturanr. f-7*' => ['fakturanumre', 'f-7*'],
    'Bilag 5' => ['bilagsnumre', '5'],
    'Bilag 5:6' => ['bilagsnumre', '5:6'],
    'Konto 1000' => ['kontonumre', '1000'],
    'Dato 01-12-2026' => ['transdatoer', '01-12-2026'],
    'Tid 10.15' => ['logtid', '10.15'],
];
$entries = [
    [1, 5, 1000, '2026-12-01', '10:15:00', 'Husleje januar', '1001'],
    [2, 6, 2000, '2026-12-02', '11:00:00', 'Varekøb diverse', '1002'],
    [3, 50, 1000, '2026-12-03', '12:30:00', "O'Brien konsulent", 'F-77'],
    [4, 51, 3000, '2026-12-04', '13:00:00', 'Konto A\\B', 'F-80'],
    [5, 52, 3000, '2026-12-04', '13:05:00', 'Konto AB', 'F-81'],
    [6, 53, 3000, '2026-12-05', '14:00:00', "It's C:\\Temp", 'F-82'],
    [7, 54, 3000, '2026-12-06', '15:00:00', 'Æble grød', 'F-83'],
];

// The field and type kontrolspor.php gives udvaelg() for each variable, read from the page itself.
$source = (string)file_get_contents("$root/finans/kontrolspor.php");
preg_match_all('/udvaelg\(\$(\w+),\s*\'(transaktioner\.\w+)\',\s*\'([A-Z]*)\'\)/', $source, $calls, PREG_SET_ORDER);
$fields = [];
foreach ($calls as $call) {
    $fields[$call[1]] ??= [$call[2], $call[3]];
}

if ($mode === 'pgsql') {
    $tenantDb = $argv[2];
    require __DIR__ . '/bootstrap_ordrefunc.php';
    ob_end_clean();
} elseif ($mode === 'mysql') {
    $db_type = 'mysqli';
    $db_encode = ($argv[3] ?? 'UTF8') === 'LATIN9' ? 'LATIN9' : 'UTF8';
    $_SERVER['REQUEST_URI'] = '/saldi/finans/kontrolspor.php';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    ini_set('mysqli.default_socket', $argv[2]);
    chdir("$root/finans");
    error_reporting(E_ALL);
    ini_set('display_errors', 'stderr');
    include "$root/includes/db_query.php";
    $connection = db_connect('localhost', getenv('SALDI_TEST_MYSQL_USER') ?: 'root', getenv('SALDI_TEST_MYSQL_PASS') ?: '', '', __FILE__ . " linje " . __LINE__);
    $db = 'saldi_kontrolspor_test_' . getmypid();
    mysqli_query($connection, "CREATE DATABASE $db CHARACTER SET " . ($db_encode === 'UTF8' ? 'utf8mb4' : 'latin1'));
    mysqli_select_db($connection, $db);
    register_shutdown_function(static function () use ($db, $root) {
        mysqli_query($GLOBALS['connection'], "DROP DATABASE $db");
        foreach (glob("$root/temp/$db/{,.}*", GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir("$root/temp/$db")) {
            rmdir("$root/temp/$db");
        }
    });
} else {
    $db_type = $argv[2];
    function db_escape_string($qtext)
    {
        return addcslashes(str_replace("\0", '', (string)$qtext), "\\'\"\r\n\x1a");
    }
}
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
include_once "$root/includes/udvaelg.php";

if ($mode !== 'sql') {
    $GLOBALS['db_throw_errors'] = true;
    $table = $mode === 'pgsql' ? 'create temp table' : 'create table';
    db_modify("$table transaktioner (id int, bilag int, kontonr int, transdate date, logtime time, beskrivelse text, faktura text)", __FILE__ . " linje " . __LINE__);
    foreach ($entries as [$id, $bilag, $konto, $date, $time, $text, $faktura]) {
        db_modify("insert into transaktioner (id, bilag, kontonr, transdate, logtime, beskrivelse, faktura) values ($id, $bilag, $konto, '$date', '$time', '" . db_escape_string($text) . "', '$faktura')", __FILE__ . " linje " . __LINE__);
    }
}

$out = [];
foreach ($cases as $label => [$variable, $typed]) {
    if (!isset($fields[$variable])) {
        fwrite(STDERR, "kontrolspor.php: no udvaelg() call for \$$variable\n");
        exit(3);
    }
    [$key, $art] = $fields[$variable];
    $condition = trim(udvaelg($typed, $key, $art));
    $result = ['filter' => $condition];
    if ($mode !== 'sql') {
        try {
            $ids = [];
            $q = db_select("select id from transaktioner where 1=1 $condition order by id", __FILE__ . " linje " . __LINE__);
            while ($r = db_fetch_array($q)) {
                $ids[] = (int)$r['id'];
            }
            $result['kept'] = $ids;
        } catch (RuntimeException $e) {
            $result['kept'] = 'database error: ' . ($mode === 'mysql' ? mysqli_error($connection) : pg_last_error($connection));
        }
    }
    $out[$label] = $result;
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n"; // a LATIN9 filter holds latin1 bytes
