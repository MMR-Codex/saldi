<?php

declare(strict_types=1);

namespace Saldi\Tests\OrderApiSupplierLine;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../includes/std_func.php'; // ifset(), which the lifted createNewOrder() calls

// 20261221 CL/MMR SST-1217 Pins that Bestil (lager/orderapi.php) puts the item on the creditor order whatever position its supplier line has.

// Bestil in the purchase proposal (lager/lister/indkøb.php) and on the product card (lager/varekort.php) post to
// lager/orderapi.php. It chose the supplier and the price from the item's first supplier line (ORDER BY posnr), but
// read the item's data for the order line from the line on position 1 only. An item whose only supplier line had
// position 2 or none (vare_lev.posnr NULL) got a new order header without any line and HTTP 200, so both pages said
// the order was made. Both callers read only the HTTP status, so a refused order must answer with an error status.
//
// lager/orderapi.php is an endpoint that opens a session and runs genbestil() on include, so its functions are lifted
// out of the source and run against stub database functions in this file's own namespace (as
// OrderApiSupplierPriceDecimalsTest does). The stubs keep a small vare_lev table and answer the item query by the
// condition it carries: the line on position 1, or the line with the given id. The supplier query sorts like Postgres
// does, with a line without position last. http_response_code() is stubbed here too, so the status the lifted code
// sets can be read (the CLI has no response).

/** @var array<string, mixed> What the stubbed database answers with. */
$GLOBALS['sst1217Db'] = [];
/** @var array<int, string> Every INSERT/UPDATE the lifted code sent. */
$GLOBALS['sst1217Writes'] = [];
/** @var int|null The HTTP status the lifted code set, or null when it set none (200). */
$GLOBALS['sst1217Status'] = null;

function http_response_code($code = 0)
{
    if ($code) {
        $GLOBALS['sst1217Status'] = (int)$code;
    }
    return $GLOBALS['sst1217Status'] ?? 200;
}

/**
 * The item's supplier lines in the order `SELECT * FROM vare_lev WHERE vare_id = … ORDER BY posnr` gives on Postgres.
 *
 * @return array<int, array<string, string|null>>
 */
function sortedSupplierLines(): array
{
    $lines = $GLOBALS['sst1217Db']['vare_lev'];
    usort($lines, function ($a, $b) {
        if ($a['posnr'] === null || $b['posnr'] === null) {
            return ($a['posnr'] === null) <=> ($b['posnr'] === null);
        }
        return (int)$a['posnr'] <=> (int)$b['posnr'];
    });
    return $lines;
}

function db_select($sql, $location = '')
{
    $db = $GLOBALS['sst1217Db'];
    $sql = preg_replace('/\s+/', ' ', (string)$sql);
    $rows = [];
    if (str_contains($sql, 'SELECT ansat_id FROM brugere')) {
        $rows = [['ansat_id' => '1']];
    } elseif (str_contains($sql, 'SELECT navn FROM ansatte')) {
        $rows = [['navn' => 'Test Indkøber']];
    } elseif (str_contains($sql, 'SELECT * FROM vare_lev WHERE vare_id')) {
        $rows = sortedSupplierLines();
    } elseif (str_contains($sql, 'SELECT id, sum, valutakurs FROM ordrer')) {
        $open = ifset($db, 'open_order', null);
        $rows = $open ? [$open] : [];
    } elseif (str_contains($sql, 'SELECT * FROM adresser WHERE id')) {
        preg_match('/WHERE id = (\d+)/', $sql, $m);
        $rows = [['id' => $m[1], 'gruppe' => '1', 'kontonr' => '700' . $m[1], 'firmanavn' => 'Leverandør ' . $m[1], 'addr1' => '',
                  'addr2' => '', 'postnr' => '', 'bynavn' => '', 'land' => '', 'betalingsdage' => '8', 'betalingsbet' => 'Netto',
                  'cvrnr' => '', 'notes' => '']];
    } elseif (str_contains($sql, 'SELECT box1, box3, box4 FROM grupper')) {
        $rows = [['box1' => 'K1', 'box3' => 'DKK', 'box4' => '']];
    } elseif (str_contains($sql, "FROM grupper WHERE art = 'KM'")) {
        $rows = [['box2' => '25']];
    } elseif (str_contains($sql, 'SELECT id FROM ordrer WHERE ordrenr')) {
        $rows = [['id' => '501']];
    } elseif (str_contains($sql, 'varer.varenr as varenr')) {
        // The item joined with one supplier line and the item's group (VG).
        if (ifset($db, 'item_group', true)) {
            foreach ($db['vare_lev'] as $line) {
                $match = preg_match('/vare_lev\.posnr = 1\b/', $sql) ? $line['posnr'] === '1'
                    : (preg_match('/vare_lev\.id = (\d+)\b/', $sql, $m) && $line['id'] === $m[1]);
                if ($match) {
                    $rows[] = ['varenr' => 'V-100', 'beskrivelse' => 'Testvare', 'enhed' => 'stk', 'serienr' => ifset($db, 'serienr', ''),
                               'lev_varenr' => $line['lev_varenr'], 'momsfri' => ''];
                }
            }
        }
    } elseif (str_contains($sql, 'COUNT(*) as count FROM serienr')) {
        $rows = [['count' => ifset($db, 'serials', '0')]];
    } elseif (str_contains($sql, 'SELECT sum FROM ordrer WHERE id')) {
        $rows = [['sum' => ifset($GLOBALS['sst1217Db'], 'order_sum', null)]];
    } elseif (str_contains($sql, 'SELECT varenr FROM varer WHERE id')) {
        $rows = [['varenr' => 'V-100']];
    }
    return new \ArrayIterator($rows);
}

function db_fetch_array($result)
{
    if (!$result instanceof \ArrayIterator || !$result->valid()) {
        return false;
    }
    $row = $result->current();
    $result->next();
    return $row;
}

function db_escape_string($value)
{
    return str_replace("'", "''", (string)$value);
}

function db_modify($sql, $location = '')
{
    $GLOBALS['sst1217Writes'][] = (string)$sql;
    if (preg_match("/UPDATE ordrer SET sum = '([^']*)'/", (string)$sql, $m)) {
        $GLOBALS['sst1217Db']['order_sum'] = number_format((float)$m[1], 3, '.', '');
    }
    return true;
}

function get_next_order_number($art)
{
    return 9001;
}

function findtekst($id, $sprog_id)
{
    return "tekst $id";
}

final class OrderApiSupplierLineTest extends TestCase
{
    private const ORDERAPI = __DIR__ . '/../../../lager/orderapi.php';

    private static bool $lifted = false;

    /** Defines lager/orderapi.php's functions (genbestil() and its helpers) in this namespace, without the endpoint's top. */
    private static function lift(): void
    {
        if (self::$lifted) {
            return;
        }
        $src = file_get_contents(self::ORDERAPI);
        self::assertNotFalse($src, 'could not read lager/orderapi.php');
        $at = strpos($src, 'function genbestil(');
        self::assertNotFalse($at, 'genbestil() is gone from lager/orderapi.php');
        $code = substr($src, $at);
        $code = preg_replace('/\?>\s*$/', '', $code);
        eval('namespace ' . __NAMESPACE__ . ';' . "\n" . $code);
        self::$lifted = true;
    }

    /** One supplier line of item 100: id, position, supplier (adresser.id), supplier's item number. */
    private static function line(string $id, ?string $posnr, string $levId, string $levVarenr): array
    {
        return ['id' => $id, 'posnr' => $posnr, 'lev_id' => $levId, 'vare_id' => '100', 'lev_varenr' => $levVarenr, 'kostpris' => '10.000'];
    }

    /**
     * Runs Bestil of 3 pcs once and returns what reached the database.
     *
     * @param array<int, array<string, string|null>> $lines The item's supplier lines.
     * @param array<string, mixed>                   $extra More answers for the stubbed database.
     * @return array{headers: array<int, string>, lines: array<int, array{ordre_id: string, lev_varenr: string, antal: string}>,
     *               sum: string|null, printed: string, status: int}
     */
    private function bestil(array $lines, array $extra = []): array
    {
        self::lift();
        $GLOBALS['sst1217Db'] = ['vare_lev' => $lines] + $extra;
        $GLOBALS['sst1217Writes'] = [];
        $GLOBALS['sst1217Status'] = null;
        $GLOBALS['brugernavn'] = 'test';
        $GLOBALS['regnaar'] = 1;
        $GLOBALS['sprog_id'] = 1;
        $GLOBALS['baseCurrency'] = 'DKK';
        $GLOBALS['vare_id'] = 100;

        ob_start();
        genbestil(100, 3.0);
        $printed = (string)ob_get_clean();

        $headers = [];
        $orderLines = [];
        $sum = null;
        foreach ($GLOBALS['sst1217Writes'] as $sql) {
            if (str_contains($sql, 'INSERT INTO ordrer ')) {
                // konto_id is the second value.
                self::assertSame(1, preg_match("/VALUES \\(\\s*'[^']*',\\s*'([^']*)'/", $sql, $h), 'order header not understood');
                $headers[] = $h[1];
            }
            if (str_contains($sql, 'INSERT INTO ordrelinjer')) {
                // ordre_id, posnr, varenr, vare_id, beskrivelse, enhed, pris, lev_varenr, antal, ...
                self::assertSame(1, preg_match("/VALUES \\(" . str_repeat("\\s*'([^']*)',", 8) . "\\s*'([^']*)'/", $sql, $v), 'order line not understood');
                $orderLines[] = ['ordre_id' => $v[1], 'lev_varenr' => $v[8], 'antal' => $v[9]];
            }
            if (preg_match("/UPDATE ordrer SET sum = '([^']*)'/", $sql, $m)) {
                $sum = $m[1];
            }
        }
        return ['headers' => $headers, 'lines' => $orderLines, 'sum' => $sum, 'printed' => $printed,
                'status' => $GLOBALS['sst1217Status'] ?? 200];
    }

    /** @return array<string, array{0: string|null}> The position of the item's only supplier line. */
    public static function soleLinePositions(): array
    {
        return [
            'the ticket: position 2' => ['2'],
            'no position (vare_lev.posnr NULL)' => [null],
            'position 1, as before' => ['1'],
        ];
    }

    /** The item's only supplier line gives one order to that supplier with the item on it, whatever its position. */
    #[DataProvider('soleLinePositions')]
    public function testTheOnlySupplierLineGivesAnOrderWithTheItem(?string $posnr): void
    {
        $got = $this->bestil([self::line('31', $posnr, '7', 'L-A')]);
        self::assertSame(['7'], $got['headers'], 'one new order to the supplier');
        self::assertCount(1, $got['lines'], 'the item is not on the order');
        self::assertSame(['ordre_id' => '501', 'lev_varenr' => 'L-A', 'antal' => '3'], $got['lines'][0]);
        self::assertSame(30.0, (float)$got['sum'], 'the order sum is not price x quantity');
        self::assertSame('', $got['printed']);
        self::assertSame(200, $got['status']);
    }

    /** With no line on position 1, the first line by position decides both the supplier and the supplier's item number. */
    public function testTheLineAndTheSupplierComeFromTheSameSupplierLine(): void
    {
        $got = $this->bestil([self::line('41', '3', '8', 'L-B'), self::line('40', '2', '7', 'L-A')]);
        self::assertSame(['7'], $got['headers']);
        self::assertCount(1, $got['lines']);
        self::assertSame('L-A', $got['lines'][0]['lev_varenr']);
    }

    /** Two lines with position 1 and 2: the order goes to the supplier on position 1 with its item number, as before. */
    public function testPositionOneStillWinsOverPositionTwo(): void
    {
        $got = $this->bestil([self::line('51', '2', '8', 'L-B'), self::line('50', '1', '7', 'L-A')]);
        self::assertSame(['7'], $got['headers']);
        self::assertSame('L-A', $got['lines'][0]['lev_varenr']);
    }

    /** Today's open order to the supplier gets the item, also when the supplier line is not on position 1. */
    public function testTodaysOpenOrderGetsTheItem(): void
    {
        $got = $this->bestil([self::line('61', '2', '7', 'L-A')], [
            'open_order' => ['id' => '777', 'sum' => '100.000', 'valutakurs' => '100'],
            'order_sum' => '100.000',
        ]);
        self::assertSame([], $got['headers'], 'no new order next to the open one');
        self::assertCount(1, $got['lines']);
        self::assertSame('777', $got['lines'][0]['ordre_id']);
        self::assertSame(130.0, (float)$got['sum']);
    }

    /** An item that cannot be put on an order line (here: its item group is gone) opens no order at all. */
    public function testAnItemThatCannotBeOrderedOpensNoOrder(): void
    {
        $got = $this->bestil([self::line('71', '1', '7', 'L-A')], ['item_group' => false]);
        self::assertSame([], $got['headers'], 'an order without lines was opened');
        self::assertSame([], $got['lines']);
        self::assertNull($got['sum']);
        self::assertSame(422, $got['status'], 'the callers would show the order as made');
    }

    /** The serial number check runs for a supplier line on position 2 too, and stops before an order is opened. */
    public function testTheSerialNumberCheckRunsForAnyPosition(): void
    {
        $got = $this->bestil([self::line('81', '2', '7', 'L-A')], ['serienr' => 'on', 'serials' => '2']);
        self::assertStringContainsString('registrerede serienr', $got['printed']);
        self::assertSame([], $got['headers'], 'an order was opened although the quantity was refused');
        self::assertSame([], $got['lines']);
        self::assertSame(422, $got['status'], 'the callers would show the order as made');
    }

    /** As many pieces as registered serial numbers is still ordered, on any position. */
    public function testASerialNumberItemWithinTheRegisteredCountIsOrdered(): void
    {
        $got = $this->bestil([self::line('91', '2', '7', 'L-A')], ['serienr' => 'on', 'serials' => '3']);
        self::assertSame('', $got['printed']);
        self::assertSame(['7'], $got['headers']);
        self::assertCount(1, $got['lines']);
        self::assertSame(200, $got['status']);
    }

    /**
     * The endpoint is called with fetch() and judged by its status, so online.php must print nothing before it: with
     * output_buffering off the status could then no longer be sent. OrderApiHttpStatusTest runs the real request.
     */
    public function testTheEndpointTellsOnlinePhpToPrintNothing(): void
    {
        $src = (string)file_get_contents(self::ORDERAPI);
        self::assertSame(1, preg_match('#^include\(.*includes/online\.php.*\);#m', $src, $m, PREG_OFFSET_CAPTURE), 'lager/orderapi.php no longer includes online.php');
        $top = substr($src, 0, $m[0][1]);
        self::assertMatchesRegularExpression('/^\$header = \'nix\';/m', $top, 'online.php would print the HTML head');
        self::assertMatchesRegularExpression('/^\$bg = \'nix\';/m', $top, 'online.php would print the <body> tag');
        self::assertMatchesRegularExpression('/^\$_GET\[\'api\'\] = \'1\';/m', $top, 'online.php would print its error box and button styles');
    }
}
