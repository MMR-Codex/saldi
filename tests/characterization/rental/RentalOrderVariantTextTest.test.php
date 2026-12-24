<?php
// tests/characterization/rental/RentalOrderVariantTextTest.test.php
//
// Booking (rental/rental.php), the order a booking makes (createOrder). opret_ordrelinje() looks the product number
// up as a variant barcode and adds the variant's text to the item line. It read variant_varer.variant_type as one
// number ($r['variant_type']*1), but a variant of two or more variant types stores their ids joined by a tab
// (VARCHAR(100), as includes/opdat_4.0.php makes it on an updated ledger). PHP then warned «A non-numeric value» and
// only the first type was looked up, so the line lost the other types' text.
//
// Pins: the item line of a booking whose product is a variant of two types gets both types' text, in the order the
// variant has them, as includes/ordrefunc.php's opret_ordrelinje() writes it.
//
// History:
// 20261225 CL/MMR SST-1253 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class RentalOrderVariantTextTest extends CharacterizationTestCase
{
	/** @var array{item: int, stand: int, customer: int, groups: list<int>} */
	private static array $fixture = array();

	/** createOrder logs each order's request to rental/order.txt: what was there before this class, or null for no file. */
	private static ?string $orderLog = null;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		$log = self::orderLogFile();
		self::$orderLog = is_file($log) ? (string) file_get_contents($log) : null;
		self::rows('ALTER TABLE variant_varer ALTER COLUMN variant_type TYPE VARCHAR(100)');
		$types = array();
		$groups = array();
		foreach (array('Størrelse' => 'Medium', 'Farve' => 'Signalrød') as $group => $type) {
			$g = (int) self::one('INSERT INTO varianter (beskrivelse) VALUES ($1) RETURNING id', array($group))['id'];
			$groups[] = $g;
			$types[] = (int) self::one('INSERT INTO variant_typer (variant_id, beskrivelse) VALUES ($1, $2) RETURNING id', array($g, $type))['id'];
		}
		$item = self::$fx->item(array('beskrivelse' => 'Telt'));
		// The product number is the variant's barcode, so opret_ordrelinje() finds the variant.
		self::rows(
			'INSERT INTO variant_varer (vare_id, variant_type, variant_stregkode, variant_beholdning) VALUES ($1, $2, $3, 0)',
			array($item['id'], $types[0] . "\t" . $types[1], strtoupper((string) $item['varenr']))
		);
		$stand = (int) self::one('INSERT INTO rentalitems (item_name, product_id) VALUES ($1, $2) RETURNING id', array('Stand 1', $item['id']))['id'];
		self::$fixture = array('item' => (int) $item['id'], 'stand' => $stand, 'customer' => (int) self::$fx->debtor()['id'], 'groups' => $groups);
	}

	public static function tearDownAfterClass(): void
	{
		$log = self::orderLogFile();
		if (self::$orderLog === null) {
			if (is_file($log)) {
				unlink($log);
			}
		} else {
			file_put_contents($log, self::$orderLog);
		}
		parent::tearDownAfterClass();
	}

	private static function orderLogFile(): string
	{
		return CharacterizationEnv::repoRoot() . '/rental/order.txt';
	}

	/** A day as rental/booking.js stores it: new Date('YYYY-MM-DD') / 1000, midnight UTC. */
	private static function staffDay(string $date): int
	{
		return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->getTimestamp();
	}

	public function testTheBookingOrderLineHasTheTextOfEveryVariantType(): void
	{
		$booking = (int) self::one(
			'INSERT INTO rentalperiod (item_id, cust_id, rt_from, rt_to, order_id) VALUES ($1, $2, $3, $4, 0) RETURNING id',
			array(self::$fixture['stand'], self::$fixture['customer'], self::staffDay('2027-03-01'), self::staffDay('2027-03-08'))
		)['id'];
		$body = json_encode(array(
			'customer_id' => (string) self::$fixture['customer'],
			'item_id' => (string) self::$fixture['stand'],
			'from' => self::staffDay('2027-03-01'),
			'to' => self::staffDay('2027-03-08'),
			'fromDate' => '2027-03-01',
			'toDate' => '2027-03-08',
			'days' => 7,
			'booking_id' => $booking,
		));
		$this->runChildJson('run_rental_api.php', array('createOrder', CharacterizationEnv::sessionId(), 'localhost:5000', 'http', $body));

		$order = (int) self::one('SELECT order_id FROM rentalperiod WHERE id = $1', array($booking))['order_id'];
		$this->assertGreaterThan(0, $order, 'the booking got its order');
		$line = self::one('SELECT beskrivelse, variant_id FROM ordrelinjer WHERE ordre_id = $1 AND vare_id = $2', array($order, self::$fixture['item']));
		$this->assertNotNull($line, 'the order has the item line');
		$this->assertGreaterThan(0, (int) $line['variant_id'], 'the line is the variant');
		$this->assertSame('Telt Medium Signalrød', (string) $line['beskrivelse']);
	}
}
