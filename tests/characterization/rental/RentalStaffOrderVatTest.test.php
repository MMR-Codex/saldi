<?php
// tests/characterization/rental/RentalStaffOrderVatTest.test.php
//
// The order the staff booking page makes for a booking (rental/rental.php?createOrder,
// CreateOrder()) wrote a fixed VAT rate of 25 % on the order header and 25 % of the
// unrounded net amount as its VAT, whatever the booked item's VAT was. The item line
// itself gets the item's rate (opret_ordrelinje()), so a VAT-free item's order showed
// 25 % VAT on the header while its only priced line had none, and a price per week for a
// part of a week left sum and VAT with a third decimal. Opening the order in
// debitor/ordre.php corrected the header; until then the order lists showed the wrong
// amount. CreateOrder() also appended every request to rental/order.txt in the code folder.
//
// Pins: the order of a VAT-free item has 0 % and no VAT on its header; the order of a 25 %
// item priced per week, booked for ten days, has 25 % and sum and VAT in whole øre that
// match its item line; no request is written to rental/order.txt; and a stand whose item is
// gone looks up no VAT rate (no warning from that lookup; what fails after it is unchanged).
//
// Runs against the class's own test database through support/run_rental_api.php and skips
// cleanly when the database stack is not reachable.
//
// History:
// 20261225 CL/MMR SST-1261 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class RentalStaffOrderVatTest extends CharacterizationTestCase
{
    /** rental/order.txt before this suite (the file is tracked), or null when there was none. */
    private static ?string $orderLog = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $log = self::orderLogFile();
        self::$orderLog = is_file($log) ? (string) file_get_contents($log) : null;
    }

    public static function tearDownAfterClass(): void
    {
        $log = self::orderLogFile();
        if (self::$orderLog === null) {
            if (is_file($log)) {
                unlink($log);
            }
        } elseif (!is_file($log) || (string) file_get_contents($log) !== self::$orderLog) {
            file_put_contents($log, self::$orderLog);
        }
        parent::tearDownAfterClass();
    }

    private static function orderLogFile(): string
    {
        return dirname(__DIR__, 3) . '/rental/order.txt';
    }

    public function test_the_order_of_a_vat_free_item_has_no_vat_on_its_header(): void
    {
        $item = self::$fx->item(['salgspris' => 1000]);
        self::rows('UPDATE varer SET gruppe = $1, enhed = $2 WHERE id = $3', [self::vatFreeGroup($item['gruppe']), 'stk', $item['id']]);

        $order = $this->createOrder($item['id'], 7);

        $this->assertEqualsWithDelta(0.0, $order['header']['momssats'], 0.001, "the order's VAT rate is the VAT-free item's, not 25 %");
        $this->assertEqualsWithDelta(0.0, $order['header']['moms'], 0.001, 'a VAT-free booking has no VAT on its order');
        $this->assertEqualsWithDelta(1000.0, $order['header']['sum'], 0.001, 'the sum is the item line');
        $this->assertEqualsWithDelta($order['linesVat'], $order['header']['moms'], 0.001, "the header's VAT is its lines' VAT");
    }

    public function test_a_part_week_of_a_weekly_item_gives_sum_and_vat_in_whole_ore(): void
    {
        $item = self::$fx->item(['salgspris' => 99.95]);
        self::rows('UPDATE varer SET enhed = $1 WHERE id = $2', ['uge', $item['id']]);
        $rate = self::itemRate($item['gruppe']);
        $this->assertGreaterThan(0.0, $rate, "the fixture's item group carries VAT; with none this test proves nothing");

        $order = $this->createOrder($item['id'], 10); // 10 days = 1.43 weeks at 99.95 = 142.9285 net

        $this->assertEqualsWithDelta($rate, $order['header']['momssats'], 0.001, "the order's VAT rate is the item's");
        $this->assertSame(142.93, $order['header']['sum'], 'the sum is in whole øre');
        $this->assertSame(round(142.929 * $rate / 100, 2), $order['header']['moms'], 'the VAT is the rate of the net amount, in whole øre');
        $this->assertEqualsWithDelta(round($order['linesVat'], 2), $order['header']['moms'], 0.001, "the header's VAT is its lines' VAT");
    }

    public function test_the_request_is_not_written_to_order_txt(): void
    {
        $log = self::orderLogFile();
        $before = is_file($log) ? (string) file_get_contents($log) : null;
        $item = self::$fx->item(['salgspris' => 200]);

        $this->createOrder($item['id'], 7);

        $this->assertSame($before, is_file($log) ? (string) file_get_contents($log) : null, 'rental/order.txt is left as it was');
    }

    public function test_a_stand_whose_item_is_gone_looks_up_no_vat_rate(): void
    {
        $item = self::$fx->item(['salgspris' => 300]);
        [$customer, $body] = $this->booking($item['id'], 7);
        self::rows('DELETE FROM varer WHERE id = $1', [$item['id']]);

        // What follows the lookup (the item's text and price, the item line) fails on the missing item as before,
        // so the call is run without the crash check of runChild()
        $res = CharacterizationEnv::runChild(dirname(__DIR__) . '/support/run_rental_api.php', ['createOrder', CharacterizationEnv::sessionId(), 'localhost:5000', 'http', $body]);
        $lines = array_values(array_filter(explode("\n", trim($res['stdout'])), 'strlen'));
        $json = $lines !== [] ? json_decode(end($lines), true) : null;
        $this->assertIsArray($json, "run_rental_api.php reported nothing.\nstdout: {$res['stdout']}\nstderr: {$res['stderr']}");

        $source = explode("\n", (string) file_get_contents(dirname(__DIR__, 3) . '/rental/rental.php'));
        $lookup = array_keys(array_filter($source, static fn(string $line): bool => str_contains($line, '$itemGroup = ')));
        $this->assertCount(1, $lookup, "CreateOrder's item group lookup is found in rental/rental.php");
        $at = '(rental.php:' . ($lookup[0] + 1) . ')';
        foreach ($json['warnings'] as $warning) {
            $this->assertStringNotContainsString($at, $warning, 'the VAT lookup reads no item that is not there');
        }
    }

    /**
     * Books a stand of the item for a customer as the staff booking page does («Opret booking» with «Automatisk ordre»
     * on), asks for its order (createOrder) and answers the order's header and its priced lines.
     *
     * @return array{header:array{sum:float, moms:float, momssats:float}, linesVat:float}
     */
    private function createOrder(int $itemId, int $days): array
    {
        [$customer, $body] = $this->booking($itemId, $days);
        $res = $this->runChildJson('run_rental_api.php', ['createOrder', CharacterizationEnv::sessionId(), 'localhost:5000', 'http', $body]);
        $this->assertSame('"Ordren er nu oprettet"', trim((string) $res['body']), 'the page made the order');

        $header = self::one('SELECT id, sum, moms, momssats FROM ordrer WHERE konto_id = $1 ORDER BY id DESC LIMIT 1', [$customer['id']]);
        $this->assertNotNull($header, 'the order is written');
        $linesVat = 0.0;
        foreach (self::rows('SELECT antal, pris, rabat, momssats FROM ordrelinjer WHERE ordre_id = $1 AND vare_id > 0', [$header['id']]) as $line) {
            // as debitor/ordre.php adds it up when the order is opened
            $net = (float) $line['antal'] * ((float) $line['pris'] - (float) $line['pris'] * (float) $line['rabat'] / 100);
            $linesVat += $net * (float) $line['momssats'] / 100;
        }
        return [
            'header' => ['sum' => (float) $header['sum'], 'moms' => (float) $header['moms'], 'momssats' => (float) $header['momssats']],
            'linesVat' => $linesVat,
        ];
    }

    /**
     * A stand of the item, a customer and the booking of the stand for the days from 1 March 2027, and the body the
     * page sends for its order.
     *
     * @return array{0:array{id:int}, 1:string}
     */
    private function booking(int $itemId, int $days): array
    {
        $stand = (int) self::one('INSERT INTO rentalitems (item_name, product_id) VALUES ($1, $2) RETURNING id', ['Stand ' . $itemId, $itemId])['id'];
        $customer = self::$fx->debtor();
        $from = (new DateTimeImmutable('2027-03-01', new DateTimeZone('UTC')))->getTimestamp();
        $to = $from + ($days - 1) * 86400; // the page counts the first and the last day (rental/booking.js)
        $booking = (int) self::one(
            'INSERT INTO rentalperiod (item_id, cust_id, rt_from, rt_to, order_id) VALUES ($1, $2, $3, $4, 0) RETURNING id',
            [$stand, $customer['id'], $from, $to]
        )['id'];
        $body = json_encode([
            'customer_id' => (string) $customer['id'],
            'item_id' => (string) $stand,
            'from' => $from,
            'to' => $to,
            'fromDate' => '2027-03-01',
            'toDate' => gmdate('Y-m-d', $to),
            'days' => $days,
            'booking_id' => $booking,
        ]);
        return [$customer, (string) $body];
    }

    /** A VAT-free copy (box7 on) of an item group in the fiscal year, under a free group number. */
    private static function vatFreeGroup(int $gruppe): int
    {
        $group = self::one("SELECT kode, box1, box2, box3, box4, box8 FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string) $gruppe, self::$regnaar]);
        $free = 1 + (int) self::one("SELECT COALESCE(max(CAST(kodenr AS integer)), 0) AS n FROM grupper WHERE art = 'VG' AND fiscal_year = $1", [self::$regnaar])['n'];
        self::rows(
            "INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, box4, box7, box8, fiscal_year) VALUES ($1, $2, $3, 'VG', $4, $5, $6, $7, 'on', $8, $9)",
            [Fixtures::TAG . ' momsfri', $group['kode'], (string) $free, $group['box1'], $group['box2'], $group['box3'], $group['box4'], $group['box8'], self::$regnaar]
        );
        return $free;
    }

    /**
     * The VAT rate of an item group, the way opret_ordrelinje() finds it: the group's sales account (box4), that
     * account's VAT code (kontoplan.moms, e.g. S1) and the rate of that code (grupper art SM, box2).
     */
    private static function itemRate(int $gruppe): float
    {
        $group = self::one("SELECT box4 FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2", [(string) $gruppe, self::$regnaar]);
        $account = self::one('SELECT moms FROM kontoplan WHERE kontonr = $1 AND regnskabsaar = $2', [(int) $group['box4'], self::$regnaar]);
        $code = (int) substr(trim((string) $account['moms']), 1);
        $vat = self::one("SELECT box2 FROM grupper WHERE art = 'SM' AND kodenr = $1 AND fiscal_year = $2", [(string) $code, self::$regnaar]);
        return (float) ($vat['box2'] ?? 0);
    }
}
