<?php
// tests/characterization/rental/RemoteBookingAllDatesTest.test.php
//
// The public booking calendar gets the taken days of a product with no
// rental items as an empty JSON list (SST-1232).
//
// The booking page (remoteBooking/index.js) and Mit salg (mysale/remote.js)
// ask getAllDates=<product id> for the days the product's stands are taken
// and read the answer with response.json(). getAllDates first reads the
// product's stands from rentalitems and then their reservations with
// "item_id = ANY(ARRAY[<stand ids>])". A product without stands, or a
// product id that does not exist, gave an empty list there, and PostgreSQL
// refused "ANY(ARRAY[])" (cannot determine type of empty array). db_select()
// then mailed "SALDI Fejl - select" to fejl@saldi.dk and printed an alert
// before the "[]", so the answer was not JSON. Both copies of the endpoint,
// remoteBooking/api.php and mysale/api.php, did the same.
//
// Driven through the two scripts themselves in a child process whose
// sendmail_path writes to a file of the test's own, so the error mail reaches
// no mail program and the test sees it. The scripts only take account
// database names that end in _<number>, so they run against a fresh
// installation copied under such a name (support/PublicBookingDatabase.php).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1232 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/support/PublicBookingDatabase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class RemoteBookingAllDatesTest extends CharacterizationTestCase
{
    /** The regnskab the public endpoints are asked about: a name they accept. */
    private static string $booking = '';

    /** A product without rental items. */
    private static int $noStands = 0;

    /** A product with one rental item, $stand. */
    private static int $oneStand = 0;

    /** The rental item of $oneStand. */
    private static int $stand = 0;

    /** A product id no product has. */
    private const UNKNOWN_PRODUCT = 999999;

    /** The reservation of $stand (rentalreserved.rr_from and rr_to). */
    private const RESERVED_FROM = 1798761600;
    private const RESERVED_TO = 1799366400;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $booking = PublicBookingDatabase::name('_ad_1');
        PublicBookingDatabase::create(static::class, $booking);
        self::$booking = $booking; // from here on tearDownAfterClass() drops it, whatever fails below

        $conn = CharacterizationEnv::connect(self::$booking);
        try {
            $fx = new Fixtures($conn, self::$regnaar);
            self::$noStands = (int) $fx->item()['id'];
            self::$oneStand = (int) $fx->item()['id'];
            self::$stand = (int) CharacterizationEnv::one($conn, 'INSERT INTO rentalitems (item_name, product_id) VALUES ($1, $2) RETURNING id', ['Stand 1', self::$oneStand])['id'];
            CharacterizationEnv::rows($conn, 'INSERT INTO rentalreserved (item_id, rr_from, rr_to) VALUES ($1, $2, $3)', [self::$stand, self::RESERVED_FROM, self::RESERVED_TO]);
            if (CharacterizationEnv::one($conn, 'SELECT id FROM varer WHERE id = $1', [self::UNKNOWN_PRODUCT]) !== null) {
                throw new RuntimeException('the regnskab has a product with the id the test takes for an unknown one');
            }
        } finally {
            pg_close($conn);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$booking !== '') {
            PublicBookingDatabase::drop(self::$booking);
            self::$booking = '';
        }
        parent::tearDownAfterClass();
    }

    /**
     * What the script answered to getAllDates for $product, and the mail it sent.
     *
     * @return array{status:int|false, body:string, mail:string}
     */
    private function allDates(string $script, int $product): array
    {
        $param = $script === 'remoteBooking/api.php' ? 'id' : 'db';
        $mail = (string) tempnam(sys_get_temp_dir(), 'saldi-alldates-mail-');
        $err = tmpfile();
        try {
            $proc = proc_open(
                [PHP_BINARY, '-d', 'sendmail_path=cat >> ' . escapeshellarg($mail), __DIR__ . '/../support/run_public_booking_api.php',
                    $script, 'getAllDates=' . $product . '&' . $param . '=' . rawurlencode(self::$booking)],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $err],
                $pipes
            );
            $this->assertIsResource($proc, 'the script starts');
            $stdout = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($proc);
            rewind($err);
            $stderr = (string) stream_get_contents($err);
            $this->assertNotSame(255, $exit, "$script crashed.\nstdout: $stdout\nstderr: $stderr");
            $lines = array_values(array_filter(explode("\n", trim($stdout))));
            $res = $lines !== [] ? json_decode(end($lines), true) : null;
            $this->assertIsArray($res, "the runner must emit JSON on its last stdout line.\nstdout: $stdout\nstderr: $stderr");
            $this->assertNotSame(400, $res['status'], "$script refused the regnskab: " . $res['body']);
            return ['status' => $res['status'], 'body' => (string) $res['body'], 'mail' => (string) file_get_contents($mail)];
        } finally {
            fclose($err);
            @unlink($mail);
        }
    }

    /** @return array<string, array{string}> */
    public static function endpoints(): array
    {
        return [
            'remoteBooking/api.php' => ['remoteBooking/api.php'],
            'mysale/api.php' => ['mysale/api.php'],
        ];
    }

    #[DataProvider('endpoints')]
    public function testProductWithoutRentalItemsGetsAnEmptyJsonList(string $script): void
    {
        $res = $this->allDates($script, self::$noStands);

        $this->assertSame(['body' => '[]', 'mail' => ''], ['body' => trim($res['body']), 'mail' => $res['mail']], "$script answers an empty JSON list, without an alert and without an error mail");
        $this->assertSame([], json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('endpoints')]
    public function testUnknownProductGetsAnEmptyJsonList(string $script): void
    {
        $res = $this->allDates($script, self::UNKNOWN_PRODUCT);

        $this->assertSame(['body' => '[]', 'mail' => ''], ['body' => trim($res['body']), 'mail' => $res['mail']], "$script answers an empty JSON list, without an alert and without an error mail");
        $this->assertSame([], json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('endpoints')]
    public function testProductWithOneRentalItemGetsItsStandAndReservation(string $script): void
    {
        $res = $this->allDates($script, self::$oneStand);

        $this->assertSame(
            [
                ['id' => (string) self::$stand, 'rt_from' => null, 'rt_to' => null],
                ['rt_from' => (string) self::RESERVED_FROM, 'rt_to' => (string) self::RESERVED_TO, 'id' => (string) self::$stand],
            ],
            json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR),
            "$script answers the stand and its reservation as before"
        );
        $this->assertSame('', $res['mail'], "$script sends no error mail");
    }
}
