<?php

declare(strict_types=1);

namespace Saldi\Tests\OrderApiVatRate;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../includes/std_func.php'; // ifset(), which the lifted createNewOrder() calls

// 20261221 CL/MMR SST-1218 Pins that Bestil (lager/orderapi.php) gives a new creditor order the purchase VAT rate of the supplier's group with its decimals.

// Bestil in the purchase proposal (lager/lister/indkøb.php) and on the product card (lager/varekort.php) post to
// lager/orderapi.php. When it opens a new order, getVatRate() reads the rate of the group's purchase VAT code (grupper
// art KM, box2, stored with a decimal point because saveData.php runs usdecimal() on it) and cast it with (int), so a
// rate of 12,5 became 12 in ordrer.momssats.
//
// lager/orderapi.php is an endpoint that opens a session and runs genbestil() on include, so its functions are lifted
// out of the source and run against stub database functions in this file's own namespace (as
// OrderApiSupplierPriceDecimalsTest does). The stubs answer like Postgres does: box2 is a varchar and comes back as
// stored.

/** @var array<string, mixed> What the stubbed database answers with. */
$GLOBALS['sst1218Db'] = [];
/** @var array<int, string> Every INSERT/UPDATE the lifted code sent. */
$GLOBALS['sst1218Writes'] = [];
/** @var array<int, string> Every SELECT the lifted code sent. */
$GLOBALS['sst1218Reads'] = [];

function db_select($sql, $location = '')
{
    $db = $GLOBALS['sst1218Db'];
    $sql = preg_replace('/\s+/', ' ', (string)$sql);
    $GLOBALS['sst1218Reads'][] = $sql;
    $row = null;
    if (str_contains($sql, 'SELECT ansat_id FROM brugere')) {
        $row = ['ansat_id' => '1'];
    } elseif (str_contains($sql, 'SELECT navn FROM ansatte')) {
        $row = ['navn' => 'Test Indkøber'];
    } elseif (str_contains($sql, 'SELECT * FROM vare_lev WHERE vare_id')) {
        $row = ['id' => '3', 'posnr' => '1', 'lev_id' => '7', 'vare_id' => '100', 'lev_varenr' => 'L-100', 'kostpris' => '10.000'];
    } elseif (str_contains($sql, 'SELECT id, sum, valutakurs FROM ordrer')) {
        $row = null; // no open order today, so Bestil opens a new one
    } elseif (str_contains($sql, 'SELECT * FROM adresser WHERE id')) {
        $row = ['id' => '7', 'gruppe' => '1', 'kontonr' => '70001', 'firmanavn' => 'Leverandør A/S', 'addr1' => '', 'addr2' => '',
                'postnr' => '', 'bynavn' => '', 'land' => '', 'betalingsdage' => '8', 'betalingsbet' => 'Netto', 'cvrnr' => '', 'notes' => ''];
    } elseif (str_contains($sql, 'SELECT box1, box3, box4 FROM grupper')) {
        $row = ['box1' => 'K1', 'box3' => 'DKK', 'box4' => ''];
    } elseif (str_contains($sql, "FROM grupper WHERE art = 'KM'")) {
        $row = array_key_exists('box2', $db) ? ['box2' => $db['box2']] : null;
    } elseif (str_contains($sql, 'SELECT id FROM ordrer WHERE ordrenr')) {
        $row = ['id' => '501'];
    } elseif (str_contains($sql, 'varer.varenr as varenr')) {
        $row = ['varenr' => 'V-100', 'beskrivelse' => 'Testvare', 'enhed' => 'stk', 'serienr' => '', 'lev_varenr' => 'L-100', 'momsfri' => ''];
    } elseif (str_contains($sql, 'SELECT sum FROM ordrer WHERE id')) {
        $row = ['sum' => null];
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
    $GLOBALS['sst1218Writes'][] = (string)$sql;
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

final class OrderApiVatRateTest extends TestCase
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
     * Runs Bestil once with the KM rate as stored (or no KM row for null) and returns ordrer.momssats as written.
     */
    private function newOrderVatRate(?string $box2): string
    {
        self::lift();
        $GLOBALS['sst1218Db'] = $box2 === null ? [] : ['box2' => $box2];
        $GLOBALS['sst1218Writes'] = [];
        $GLOBALS['sst1218Reads'] = [];
        $GLOBALS['brugernavn'] = 'test';
        $GLOBALS['regnaar'] = 1;
        $GLOBALS['sprog_id'] = 1;
        $GLOBALS['baseCurrency'] = 'DKK';
        $GLOBALS['vare_id'] = 100;

        ob_start();
        genbestil(100, 2.0);
        $printed = (string)ob_get_clean();
        self::assertSame('', $printed, 'Bestil printed an error instead of ordering');

        $kmReads = array_values(array_filter($GLOBALS['sst1218Reads'], fn($sql) => str_contains($sql, "art = 'KM'")));
        self::assertCount(1, $kmReads, 'the purchase VAT code was not looked up once');
        self::assertStringContainsString("kode = 'K' AND kodenr = '1'", $kmReads[0], "not the group's purchase VAT code K1");

        $headers = array_values(array_filter($GLOBALS['sst1218Writes'], fn($sql) => str_contains($sql, 'INSERT INTO ordrer ')));
        self::assertCount(1, $headers, 'no new order was opened');
        // momssats is the 16th value: ordrenr, konto_id, kontonr, firmanavn, addr1, addr2, postnr, bynavn, land,
        // betalingsdage, betalingsbet, cvrnr, notes, art, ordredate, momssats, ...
        self::assertSame(1, preg_match("/VALUES \\(" . str_repeat("\\s*'([^']*)',", 15) . "\\s*'([^']*)'/", $headers[0], $v), 'order header not understood');
        self::assertSame('KO', $v[14]);
        return $v[16];
    }

    /** @return array<string, array{0: string|null, 1: float}> KM box2 as stored, the rate ordrer.momssats gets */
    public static function rates(): array
    {
        return [
            'the ticket: 12,5 stays 12,5' => ['12.5', 12.5],
            'three decimals as numeric text: 12.500' => ['12.500', 12.5],
            'under 1 %: 0,75' => ['0.75', 0.75],
            'whole rate unchanged: 25' => ['25', 25.0],
            'whole rate with decimals: 25.00' => ['25.00', 25.0],
            'zero rate' => ['0', 0.0],
            'empty rate stays 0' => ['', 0.0],
            'no purchase VAT code row gives 0' => [null, 0.0],
        ];
    }

    #[DataProvider('rates')]
    public function testANewOrderGetsTheGroupsPurchaseVatRateWithItsDecimals(?string $box2, float $momssats): void
    {
        $written = $this->newOrderVatRate($box2);
        self::assertTrue(is_numeric($written), "ordrer.momssats '$written' is not a number");
        self::assertSame($momssats, (float)$written, "ordrer.momssats is not the KM rate '$box2'");
    }
}
