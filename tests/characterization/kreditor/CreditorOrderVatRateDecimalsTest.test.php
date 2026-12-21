<?php

declare(strict_types=1);

namespace Saldi\Tests\CreditorOrderVatRateDecimals;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../includes/std_func.php'; // ifset() and usdecimal(), which insertAccount() calls

// 20261221 CL/MMR SST-1221 Pins that a new creditor order keeps the decimals of the supplier group's purchase VAT rate.

// kreditor/orderIncludes/insertAccount.php reads the rate of the creditor group's purchase VAT code (grupper art KM,
// box2, stored with a decimal point because saveData.php runs usdecimal() on it) and ran usdecimal() on it again.
// usdecimal() reads a point as a thousands separator, so 12.5 became 125 and 12.25 became 1225 in ordrer.momssats.
// kreditor/ordre.php calls insertAccount() for every new order made by hand: the supplier picked in the lookup, an order
// started from an item number and a typed account number.
//
// insertAccount() is lifted out of the source and run against stub database functions in this file's own namespace, so
// the other tests' database functions are not redefined. The stubs answer like Postgres does: box2 is a varchar and
// comes back as stored.

/** @var array<string, mixed> What the stubbed database answers with. */
$GLOBALS['sst1221Db'] = [];
/** @var array<int, string> Every INSERT/UPDATE the lifted code sent. */
$GLOBALS['sst1221Writes'] = [];

function db_select($sql, $location = '')
{
    $db = $GLOBALS['sst1221Db'];
    $sql = preg_replace('/\s+/', ' ', (string)$sql);
    $row = null;
    if (str_contains($sql, 'select * from adresser where id')) {
        $row = ['id' => '7', 'gruppe' => '1', 'kontonr' => '70001', 'firmanavn' => 'Leverandør A/S', 'addr1' => '', 'addr2' => '',
                'postnr' => '', 'bynavn' => '', 'land' => '', 'betalingsdage' => '8', 'betalingsbet' => 'Netto', 'cvrnr' => '',
                'notes' => '', 'mailfakt' => ''];
    } elseif (str_contains($sql, "from grupper where art='KG'")) {
        $row = ['box1' => $db['box1'], 'box3' => 'DKK', 'box4' => '', 'box9' => ''];
    } elseif (str_contains($sql, "from grupper where art='KM'")) {
        $row = array_key_exists('box2', $db) ? ['box2' => $db['box2']] : null;
    } elseif (str_contains($sql, 'select max(id) as id from ordrer')) {
        $row = ['id' => '501'];
    } elseif (str_contains($sql, 'select tidspkt from ordrer where id=')) {
        $row = ['tidspkt' => '1'];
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
    $GLOBALS['sst1221Writes'][] = (string)$sql;
    return true;
}

function transaktion($what)
{
}

function get_next_order_number($art, $lock = true)
{
    return 9001;
}

function alert($text)
{
    throw new \RuntimeException("insertAccount() alerted: $text");
}

final class CreditorOrderVatRateDecimalsTest extends TestCase
{
    private const INSERT_ACCOUNT = __DIR__ . '/../../../kreditor/orderIncludes/insertAccount.php';

    private static bool $lifted = false;

    /** Defines insertAccount() in this namespace, without the file's function_exists() wrapper. */
    private static function lift(): void
    {
        if (self::$lifted) {
            return;
        }
        $src = file_get_contents(self::INSERT_ACCOUNT);
        self::assertNotFalse($src, 'could not read kreditor/orderIncludes/insertAccount.php');
        $at = strpos($src, 'function insertAccount(');
        self::assertNotFalse($at, 'insertAccount() is gone from kreditor/orderIncludes/insertAccount.php');
        $code = preg_replace('/\}\}\s*(\?>)?\s*$/', '}', substr($src, $at));
        eval('namespace ' . __NAMESPACE__ . ';' . "\n" . $code);
        self::$lifted = true;
    }

    /**
     * Runs insertAccount() for supplier 7 and returns what it wrote to ordrer.momssats.
     *
     * @param string $box1 the creditor group's VAT group (K1, E1, Y1 or '')
     * @param string|null $box2 the KM rate as stored, or null for no KM row
     * @param mixed $posted the global $momssats the caller left (kreditor/ordre.php runs usdecimal() on a posted rate)
     * @param int $id 0 for a new order, or the id of an order to update
     */
    private function storedRate(string $box1, ?string $box2, $posted = null, int $id = 0): string
    {
        self::lift();
        $GLOBALS['sst1221Db'] = ['box1' => $box1] + ($box2 === null ? [] : ['box2' => $box2]);
        $GLOBALS['sst1221Writes'] = [];
        foreach (['addr1', 'addr2', 'art', 'betalingsbet', 'betalingsdate', 'bynavn', 'cvrnr', 'gruppe', 'kred_ord_id', 'lager',
                  'land', 'postnr', 'status', 'sum', 'valuta', 'omlev', 'afd', 'ref', 'ordredate', 'levdate'] as $name) {
            $GLOBALS[$name] = null;
        }
        $GLOBALS['brugernavn'] = 'test';
        $GLOBALS['regnaar'] = 1;
        $GLOBALS['momssats'] = $posted;

        ob_start();
        $result = insertAccount($id, 7, false);
        $printed = (string)ob_get_clean();
        self::assertSame('', $printed, 'insertAccount() printed a message');
        self::assertSame($id ? $id : '501', $id ? $result : (string)$result, 'insertAccount() returned another order');

        $writes = array_values(array_filter($GLOBALS['sst1221Writes'], fn($sql) => str_contains($sql, 'ordrer')));
        self::assertCount(1, $writes, 'the order header was not written once');
        if ($id) {
            self::assertSame(1, preg_match("/momssats='([^']*)'/", $writes[0], $m), 'update ordrer sets no momssats');
            $stored = $m[1];
        } else {
            self::assertSame(1, preg_match('/\(([^)]*)\) values \((.*)\)\s*$/s', $writes[0], $m), 'insert into ordrer not understood');
            $columns = array_map('trim', explode(',', $m[1]));
            $values = array_map('trim', str_getcsv($m[2], ',', "'", ''));
            self::assertCount(count($columns), $values, 'insert into ordrer has not one value per column');
            $stored = $values[array_search('momssats', $columns, true)];
        }
        self::assertSame((float)$stored, $GLOBALS['momssats'], 'the global $momssats is not the stored rate');
        return $stored;
    }

    /** @return array<string, array{0: string|null, 1: string}> KM box2 as stored, what ordrer.momssats gets */
    public static function groupRates(): array
    {
        return [
            '12.5'               => ['12.5', '12.5'],
            '12.25'              => ['12.25', '12.25'],
            '12.500'             => ['12.500', '12.5'],
            '0.75'               => ['0.75', '0.75'],
            '25'                 => ['25', '25'],
            '25.00'              => ['25.00', '25'],
            '0'                  => ['0', '0'],
            'empty'              => ['', '0'],
            'no KM row'          => [null, '0'],
            'comma 12,5 (older)' => ['12,5', '12.5'],
        ];
    }

    /** The supplier picked in the lookup, an order from an item number or a typed account number: a new order. */
    #[DataProvider('groupRates')]
    public function testNewOrderStoresTheGroupRateWithItsDecimals(?string $box2, string $expected): void
    {
        $this->assertSame($expected, $this->storedRate('K1', $box2));
    }

    /** The same lookup when insertAccount() updates an order of the user's (the branch kreditor/ordre.php does not reach today). */
    public function testUpdatedOrderStoresTheGroupRateWithItsDecimals(): void
    {
        $this->assertSame('12.5', $this->storedRate('K1', '12.5', null, 88));
        $this->assertSame('12.25', $this->storedRate('K1', '12.25', null, 88));
    }

    /** E and Y groups store 0, whatever the caller left, as before. */
    public function testAcquisitionAndServiceGroupsStoreZero(): void
    {
        $this->assertSame('0', $this->storedRate('E1', '12.5', '12.50'));
        $this->assertSame('0', $this->storedRate('Y1', '12.5', '12.50'));
    }

    /** @return array<string, array{0: mixed, 1: string}> the rate the caller left, what ordrer.momssats gets */
    public static function callerRates(): array
    {
        return [
            'usdecimal() result 12.50' => ['12.50', '12.5'],
            'usdecimal() result 25.00' => ['25.00', '25'],
            'number 12.5'              => [12.5, '12.5'],
            'decimal comma 12,5'       => ['12,5', '12.5'],
            'unset'                    => [null, '0'],
        ];
    }

    /** A group without a VAT group keeps the rate the caller left, read as a number. */
    #[DataProvider('callerRates')]
    public function testGroupWithoutVatGroupKeepsTheCallersRate($posted, string $expected): void
    {
        $this->assertSame($expected, $this->storedRate('', '12.5', $posted));
    }
}
