<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// tests/characterization/soapserver/SoapInvoiceTest.test.php
//
// SST-1239: soapserver/invoice.php invoice() delivers the order with levering() and webservice set. levering() used to
// end the request with an HTML alert on a stop (an item with serial numbers, say); it now returns the reason, so
// invoice() answers "1<tab><reason>" and rolls back its open transaction first. The order id the client sends went
// into every query as sent; one that is not a positive whole number is refused before any query.
// invoice() is lifted out of the script by token (the script starts a SoapServer on include) and run in its own
// namespace, whose stubs answer one order and record the queries.
//
// History:
// 20261224 CL/MMR SST-1239 Created.
// 20261224 CL/MMR SST-1239 Leading zeros are still taken, and the answer repeats the id as sent (Codex round 2).
// 20261225 CL/MMR SST-1260 invoice() takes calls for the same order one at a time (pg_advisory_xact_lock) and reads the order's status and invoice number again before it writes; an invoiced order is refused.
//                 The stub answers that read with an open order unless a test sets another.
// 20261225 CL/MMR SST-1265 invoice() checks the order date with checkOpenFiscalYear() before it writes; the stub answers the date read and the check.
final class SoapInvoiceTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';
    private const NS = 'SoapInvoiceFixture';
    private const SESSION = 'sessionabc';

    /** @var string Stand-in for the script's folder: soapserver/ and empty includes/*.php. */
    private static $tmp = '';

    public static function setUpBeforeClass(): void
    {
        require_once self::ROOT . '/includes/std_func.php'; // afrund()
        require_once self::ROOT . '/includes/stdFunc/checkOpenFiscalYear.php'; // defined, so invoice() does not include it from the stand-in folder; the fixture's stub answers
        self::$tmp = sys_get_temp_dir() . '/soap_invoice_' . bin2hex(random_bytes(4));
        mkdir(self::$tmp . '/soapserver', 0700, true);
        mkdir(self::$tmp . '/includes', 0700);
        foreach (self::INCLUDES as $name) {
            file_put_contents(self::$tmp . '/includes/' . $name, "<?php\n");
        }
        if (!function_exists(self::NS . '\invoice')) {
            $source = str_replace('__DIR__', var_export(self::$tmp . '/soapserver', true), self::functionSource(self::ROOT . '/soapserver/invoice.php', 'invoice'));
            eval('namespace ' . self::NS . ';' . self::STUBS . $source);
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::INCLUDES as $name) {
            if (is_file(self::$tmp . '/includes/' . $name)) {
                unlink(self::$tmp . '/includes/' . $name);
            }
        }
        foreach (array('/includes', '/soapserver', '') as $dir) {
            if (is_dir(self::$tmp . $dir)) {
                rmdir(self::$tmp . $dir);
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function orderIdsThatAreNotIds(): array
    {
        return array(
            'quote'    => array("4711' or '1'='1"),
            'text'     => array('abc'),
            'decimal'  => array('22.9'),
            'negative' => array('-5'),
            'zero'     => array('0'),
            'zeros'    => array('0000'),
            'too big'  => array('99999999999'),
            'empty'    => array(''),
        );
    }

    /** The order id went into every query as sent; one that is not an order id is refused before any query. */
    #[DataProvider('orderIdsThatAreNotIds')]
    public function testAnOrderIdThatIsNotDigitsIsRefused(string $id): void
    {
        self::assertSame('1' . chr(9) . 'Invalid order ID', $this->invoice($id, 'OK'));
        self::assertSame(array(), SoapInvoiceFixture\Db::$selects, 'the refused call ran a query');
        self::assertSame(array(), SoapInvoiceFixture\Db::$writes, 'the refused call wrote to the database');
        self::assertSame(array(), SoapInvoiceFixture\Db::$calls, 'the refused call opened a transaction or delivered');
    }

    /** A stop levering() returns is the answer, nothing is posted, and the open transaction is rolled back. */
    public function testADeliveryStopIsAnsweredAndRolledBack(): void
    {
        $stop = 'Der er sat 1 til levering men valgt 0 serienumre (pos nr: 1)';

        self::assertSame('1' . chr(9) . $stop, $this->invoice('4711', $stop));
        self::assertSame(array('transaktion begin', 'levering', 'transaktion rollback'), SoapInvoiceFixture\Db::$calls);
    }

    /** @return array<string, array{string, string, string}> */
    public static function orderIdsThatAreIds(): array
    {
        return array(
            'plain'          => array('4711', '4711', '4711'),
            'whitespace'     => array(" 4711\n", '4711', ' 4711'),
            'leading zeros'  => array('0002', '2', '0002'),
        );
    }

    /** An order levering() delivers is posted and mailed as before; the answer repeats the id as the client sent it. */
    #[DataProvider('orderIdsThatAreIds')]
    public function testADeliveredOrderIsPosted(string $sent, string $id, string $answered): void
    {
        self::assertSame('0' . chr(9) . $answered, $this->invoice($sent, 'OK'));
        self::assertSame(array('transaktion begin', 'levering', 'bogfor', 'transaktion commit', 'drain', 'formularprint'), SoapInvoiceFixture\Db::$calls);
        self::assertContains("select status,fakturanr from ordrer where id = '$id'", SoapInvoiceFixture\Db::$selects, "the order's status is read before it is written");
        self::assertSame(array('2026-12-01'), SoapInvoiceFixture\Db::$checkedDates, 'the order date is checked against the open fiscal year');
        foreach (array_merge(SoapInvoiceFixture\Db::$selects, SoapInvoiceFixture\Db::$writes) as $sql) {
            self::assertMatchesRegularExpression("/( where (ordre_)?id ?= ?'$id'( and vare_id>'0')?|^select pg_advisory_xact_lock\\(1260, $id\\))$/", $sql);
        }
    }

    /** SST-1260: an order that is invoiced (status 3 or more, or an invoice number) is refused before anything is written. */
    public function testAnInvoicedOrderIsRefusedBeforeAnythingIsWritten(): void
    {
        foreach (array(array('status' => '3', 'fakturanr' => '17'), array('status' => '2', 'fakturanr' => '17'), array('status' => '4', 'fakturanr' => '')) as $header) {
            SoapInvoiceFixture\Db::$header = $header;
            self::assertSame('1' . chr(9) . 'Order already invoiced', $this->invoice('4711', 'OK', $header), json_encode($header));
            self::assertSame(array(), SoapInvoiceFixture\Db::$writes, 'nothing is written');
            self::assertSame(array('transaktion begin', 'transaktion rollback'), SoapInvoiceFixture\Db::$calls, 'the transaction is rolled back, nothing delivered or posted');
        }
    }

    /** An order dated outside the open fiscal year (or in a year closed for posting) is refused before anything is written. */
    public function testAnOrderDateOutsideTheOpenFiscalYearIsRefusedBeforeAnythingIsWritten(): void
    {
        SoapInvoiceFixture\Db::$openYear = false;
        try {
            self::assertSame('1' . chr(9) . 'Invoicedate (2026-12-01) is outside the open fiscal year', $this->invoice('4711', 'OK'));
        } finally {
            SoapInvoiceFixture\Db::$openYear = true;
        }
        self::assertSame(array('2026-12-01'), SoapInvoiceFixture\Db::$checkedDates, 'the order date is the date checked');
        self::assertSame(array(), SoapInvoiceFixture\Db::$writes, 'nothing is written');
        self::assertSame(array('transaktion begin', 'transaktion rollback'), SoapInvoiceFixture\Db::$calls, 'the transaction is rolled back, nothing delivered or posted');
    }

    /**
     * Calls invoice() with "<session><tab><order id>", levering() answering $delivery, for an order whose status and
     * invoice number are $header (an open order when null).
     *
     * @param array<string, string>|null $header
     */
    private function invoice(string $id, string $delivery, ?array $header = null): string
    {
        SoapInvoiceFixture\Db::$header = $header ?? array('status' => '1', 'fakturanr' => '');
        SoapInvoiceFixture\Db::$selects = array();
        SoapInvoiceFixture\Db::$writes = array();
        SoapInvoiceFixture\Db::$calls = array();
        SoapInvoiceFixture\Db::$checkedDates = array();
        SoapInvoiceFixture\Db::$delivery = $delivery;
        return SoapInvoiceFixture\invoice(self::SESSION . chr(9) . $id);
    }

    /**
     * Source of a top-level function in a file, cut out by token.
     *
     * @param string $file Path to the PHP file.
     * @param string $name Function name.
     * @return string
     */
    private static function functionSource(string $file, string $name): string
    {
        $tokens = token_get_all((string)file_get_contents($file));
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            $j = $i + 1;
            while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $name) {
                continue;
            }
            $source = '';
            $level = 0;
            for ($k = $i; $k < $count; $k++) {
                $part = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                $source .= $part;
                if ($part === '{' || (is_array($tokens[$k]) && in_array($tokens[$k][0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
                    $level++;
                } elseif ($part === '}' && --$level === 0) {
                    return $source . "\n";
                }
            }
        }
        self::fail("$name() is gone from $file");
    }

    /** The files invoice() includes, empty in the stand-in folder. */
    private const INCLUDES = array('connect.php', 'online.php', 'std_func.php', 'ordrefunc.php', 'formfunk.php');

    /** Stand-ins for what invoice() calls, declared in the fixture namespace so they win over any global function. */
    private const STUBS = <<<'PHP'
        final class Db {
            /** @var list<string> */
            public static $selects = array();
            /** @var list<string> */
            public static $writes = array();
            /** @var list<string> */
            public static $calls = array();
            /** @var string What levering() answers. */
            public static $delivery = 'OK';
            /** @var array<string, string> The order's status and invoice number, as invoice() reads them in its transaction. */
            public static $header = array('status' => '1', 'fakturanr' => '');
            /** @var bool What checkOpenFiscalYear() answers. */
            public static $openYear = true;
            /** @var list<string> The dates checkOpenFiscalYear() was asked about. */
            public static $checkedDates = array();
        }
        function checkOpenFiscalYear($date) {
            Db::$checkedDates[] = $date;
            return Db::$openYear ? 1 : 0;
        }
        function db_select($sql, $where = '') {
            Db::$selects[] = $sql;
            if (stripos($sql, 'select momssats from ordrer') !== false) {
                return new \ArrayIterator(array(array('momssats' => '25.000')));
            }
            if (stripos($sql, 'select status,fakturanr from ordrer') !== false) {
                return new \ArrayIterator(array(Db::$header));
            }
            if (stripos($sql, 'select ordredate from ordrer') !== false) {
                return new \ArrayIterator(array(array('ordredate' => '2026-12-01')));
            }
            if (stripos($sql, 'from ordrelinjer') !== false) {
                return new \ArrayIterator(array(array('vare_id' => '1', 'antal' => '1.000', 'pris' => '100.000', 'rabat' => '0.000', 'momssats' => '25.000', 'momsfri' => '', 'kostpris' => '60.000')));
            }
            return new \ArrayIterator(array());
        }
        function db_fetch_array($result) {
            if (!$result->valid()) {
                return false;
            }
            $row = $result->current();
            $result->next();
            return $row;
        }
        function db_modify($sql, $where = '') {
            Db::$writes[] = $sql;
            return '0' . chr(9);
        }
        function transaktion($what) {
            Db::$calls[] = 'transaktion ' . $what;
        }
        function levering(...$args) {
            Db::$calls[] = 'levering';
            return Db::$delivery;
        }
        function bogfor(...$args) {
            Db::$calls[] = 'bogfor';
            return 'OK' . chr(9);
        }
        function shopSyncDrainQueue(...$args) {
            Db::$calls[] = 'drain';
            return 0;
        }
        function formularprint(...$args) {
            Db::$calls[] = 'formularprint';
            return 'OK';
        }
        function fopen($path, $mode) {
            return \fopen('php://memory', 'w+');
        }

        PHP;
}
