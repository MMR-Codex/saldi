<?php

declare(strict_types=1);

namespace Saldi\Tests\OrderApiSupplierPriceDecimals;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../includes/std_func.php'; // ifset(), which the lifted createNewOrder() calls

// 20261221 CL/MMR SST-1214 Pins that Bestil (lager/orderapi.php) keeps the decimals of the supplier's price.
//
//                  Bestil in the purchase proposal (lager/lister/indkøb.php) and on the product
//                  card (lager/varekort.php) post to lager/orderapi.php, which put the price of
//                  the item's first supplier (vare_lev.kostpris) on the creditor order line
//                  through (int). A price of 55,50 became 55,00, so 10 pcs came to 550,00
//                  instead of 555,00, and a price under 1 kr became 0,00. The cut came before
//                  the currency conversion, so a supplier in another currency got the cut
//                  price converted.
//
//                  lager/orderapi.php is an endpoint that opens a session and runs genbestil()
//                  on include, so its functions are lifted out of the source and run against
//                  stub database functions in this file's own namespace (as
//                  CreditorOrderSupplierPriceTest does for kreditor/ordre.php). The stubs
//                  answer like Postgres does: numeric columns come back as strings with three
//                  decimals ("55.500"), and what is written is read back as numeric(15,3).
//                  ifset() is the real one from includes/std_func.php.

/** @var array<string, mixed> What the stubbed database answers with. */
$GLOBALS['sst1214Db'] = [];
/** @var array<int, string> Every INSERT/UPDATE the lifted code sent. */
$GLOBALS['sst1214Writes'] = [];

function db_select($sql, $location = '')
{
    $db = $GLOBALS['sst1214Db'];
    $sql = preg_replace('/\s+/', ' ', (string)$sql);
    $row = null;
    if (str_contains($sql, 'SELECT ansat_id FROM brugere')) {
        $row = ['ansat_id' => '1'];
    } elseif (str_contains($sql, 'SELECT navn FROM ansatte')) {
        $row = ['navn' => 'Test Indkøber'];
    } elseif (str_contains($sql, 'SELECT * FROM vare_lev WHERE vare_id')) {
        $row = $db['vare_lev'];
    } elseif (str_contains($sql, 'SELECT id, sum, valutakurs FROM ordrer')) {
        $row = ifset($db, 'open_order', null);
    } elseif (str_contains($sql, 'SELECT * FROM adresser WHERE id')) {
        $row = ['id' => '7', 'gruppe' => '1', 'kontonr' => '70001', 'firmanavn' => 'Leverandør A/S', 'addr1' => '', 'addr2' => '',
                'postnr' => '', 'bynavn' => '', 'land' => '', 'betalingsdage' => '8', 'betalingsbet' => 'Netto', 'cvrnr' => '', 'notes' => ''];
    } elseif (str_contains($sql, 'SELECT box1, box3, box4 FROM grupper')) {
        $row = ['box1' => 'K1', 'box3' => ifset($db, 'valuta', 'DKK'), 'box4' => ''];
    } elseif (str_contains($sql, "FROM grupper WHERE art = 'VK'")) {
        $row = ['kodenr' => '2'];
    } elseif (str_contains($sql, 'SELECT kurs FROM valuta')) {
        $row = ['kurs' => ifset($db, 'kurs', '100.000')];
    } elseif (str_contains($sql, "FROM grupper WHERE art = 'KM'")) {
        $row = ['box2' => '25'];
    } elseif (str_contains($sql, 'SELECT id FROM ordrer WHERE ordrenr')) {
        $row = ['id' => '501'];
    } elseif (str_contains($sql, 'varer.varenr as varenr')) {
        $row = ['varenr' => 'V-100', 'beskrivelse' => 'Testvare', 'enhed' => 'stk', 'serienr' => '', 'lev_varenr' => 'L-100', 'momsfri' => ''];
    } elseif (str_contains($sql, 'SELECT sum FROM ordrer WHERE id')) {
        $row = ['sum' => ifset($GLOBALS['sst1214Db'], 'order_sum', '0.000')];
    }
    return new \ArrayIterator($row === null ? [] : [$row]);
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
    $GLOBALS['sst1214Writes'][] = (string)$sql;
    // The order's sum is read back by updateOrderSum() on the next Bestil, as numeric(15,3).
    if (preg_match("/UPDATE ordrer SET sum = '([^']*)'/", (string)$sql, $m)) {
        $GLOBALS['sst1214Db']['order_sum'] = number_format((float)$m[1], 3, '.', '');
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

final class OrderApiSupplierPriceDecimalsTest extends TestCase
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

    /**
     * Runs Bestil once and returns what reached the database.
     *
     * @return array{pris: float, sum: float, line: string}
     */
    private function bestil(string $kostpris, float $antal, string $valuta = 'DKK', string $kurs = '100.000', ?string $openOrderSum = null): array
    {
        self::lift();
        $GLOBALS['sst1214Db'] = [
            'vare_lev' => ['id' => '3', 'posnr' => '1', 'lev_id' => '7', 'vare_id' => '100', 'lev_varenr' => 'L-100', 'kostpris' => $kostpris],
            'valuta' => $valuta,
            'kurs' => $kurs,
        ];
        if ($openOrderSum !== null) {
            $GLOBALS['sst1214Db']['open_order'] = ['id' => '501', 'sum' => $openOrderSum, 'valutakurs' => $kurs];
            $GLOBALS['sst1214Db']['order_sum'] = $openOrderSum;
        }
        $GLOBALS['sst1214Writes'] = [];
        $GLOBALS['brugernavn'] = 'test';
        $GLOBALS['regnaar'] = 1;
        $GLOBALS['sprog_id'] = 1;
        $GLOBALS['baseCurrency'] = 'DKK';
        $GLOBALS['vare_id'] = 100;

        ob_start();
        genbestil(100, $antal);
        $printed = (string)ob_get_clean();
        self::assertSame('', $printed, 'Bestil printed an error instead of ordering');

        $line = '';
        $sum = null;
        foreach ($GLOBALS['sst1214Writes'] as $sql) {
            if (str_contains($sql, 'INSERT INTO ordrelinjer')) {
                $line = $sql;
            }
            if (preg_match("/UPDATE ordrer SET sum = '([^']*)'/", $sql, $m)) {
                $sum = $m[1];
            }
        }
        self::assertNotSame('', $line, 'no order line was written');
        self::assertNotNull($sum, 'the order sum was not written');
        // The line's values in column order: ordre_id, posnr, varenr, vare_id, beskrivelse, enhed, pris, lev_varenr, antal, ...
        self::assertSame(1, preg_match("/VALUES \\(\\s*'([^']*)',\\s*'([^']*)',\\s*'([^']*)',\\s*'([^']*)',\\s*'([^']*)',\\s*'([^']*)',\\s*'([^']*)'/", $line, $v), 'order line not understood');

        // Stored as numeric(15,3), the way Postgres keeps them.
        return ['pris' => round((float)$v[7], 3), 'sum' => round((float)$sum, 3), 'line' => $line];
    }

    /** @return array<string, array{0: string, 1: float, 2: float, 3: float}> kostpris as the database returns it, antal, line price, order sum */
    public static function prices(): array
    {
        return [
            'the ticket: 55,50 x 10 = 555,00' => ['55.500', 10.0, 55.5, 555.0],
            'under 1 kr: 0,75 x 10 = 7,50' => ['0.750', 10.0, 0.75, 7.5],
            'three decimals kept: 12,345 x 2' => ['12.345', 2.0, 12.345, 24.69],
            'whole kroner unchanged: 100 x 3' => ['100.000', 3.0, 100.0, 300.0],
            'a price of 0 stays 0' => ['0.000', 4.0, 0.0, 0.0],
            'a thousand and more: 1234,56 x 1' => ['1234.560', 1.0, 1234.56, 1234.56],
        ];
    }

    #[DataProvider('prices')]
    public function testTheOrderLineKeepsTheSuppliersPrice(string $kostpris, float $antal, float $pris, float $sum): void
    {
        $got = $this->bestil($kostpris, $antal);
        self::assertSame($pris, $got['pris'], "the order line's price is not the supplier's $kostpris");
        self::assertSame($sum, $got['sum'], 'the order sum is not price x quantity');
    }

    /** A second Bestil the same day goes on the open order and adds its full amount to the sum. */
    public function testASecondBestilAddsTheFullAmountToTheOpenOrder(): void
    {
        $got = $this->bestil('55.500', 10.0, 'DKK', '100.000', '100.000');
        self::assertSame(55.5, $got['pris']);
        self::assertSame(655.0, $got['sum']);
    }

    /** A supplier in another currency gets the whole price converted, not the price cut to whole kroner first. */
    public function testAForeignCurrencySupplierGetsTheWholePriceConverted(): void
    {
        $got = $this->bestil('55.500', 10.0, 'EUR', '745.000');
        self::assertSame(round(55.5 / 7.45, 3), $got['pris']);
        self::assertSame(round(55.5 / 7.45 * 10, 3), $got['sum']);
    }

    /** The same on an open order in that currency. */
    public function testAForeignCurrencyOpenOrderGetsTheWholePriceConverted(): void
    {
        $got = $this->bestil('0.750', 10.0, 'EUR', '745.000', '0.000');
        self::assertSame(round(0.75 / 7.45, 3), $got['pris']);
        self::assertSame(round(0.75 / 7.45 * 10, 3), $got['sum']);
    }
}
