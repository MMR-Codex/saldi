<?php
// tests/characterization/api/RestInvoiceFiscalYearTest.test.php
//
// fakturer_ordre in api/rest_api.php, called the way an integration calls it (run_rest_api.php),
// against the class's own tenant.
//
// The order page refuses to invoice on a date outside the fiscal year in use ("Fakturadato
// udenfor regnskabsår", bogfor() in includes/ordrefunc.php), but bogfor() skips that check for
// webservice callers. The REST API therefore invoiced and posted an order on any date the shop
// sent (or on the order date, when it sent none): a year that does not exist, the year before,
// or a year closed for posting, so the invoice and its VAT landed in a period already reported.
//
// Pins: an invoice date (sent, or the order date) outside the fiscal year the request works in,
// or in that year when it is closed for posting (grupper RA box5), is refused before anything is
// written; the order keeps its status and dates and gets no invoice number and no postings.
// A date inside the open year is invoiced as before.
//
// History:
// 20261225 CL/MMR SST-1264 Created (sidefund 19): the REST invoice date must lie in the open fiscal year, as on the order page.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class RestInvoiceFiscalYearTest extends CharacterizationTestCase
{
	/** The tenant's REST key for this run only, never a literal in the repository. */
	private static string $key;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$key = bin2hex(random_bytes(16));
		self::rows("DELETE FROM grupper WHERE art = 'API'");
		self::rows(
			"INSERT INTO grupper (beskrivelse, art, kodenr, box1, box2) VALUES ($1, 'API', '1', $2, '*')",
			[Fixtures::TAG, self::$key]
		);
	}

	/** @return array<string, array{int, string, int, string}> year offset and month-day of the order date, then of the date sent ('' = none sent) */
	public static function datesOutsideTheYear(): array
	{
		return [
			'sent date in the year after'      => [0, '-12-01', 1, '-01-15'],
			'sent date in the year before'     => [0, '-12-01', -1, '-12-15'],
			'no date, ordered the year before' => [-1, '-12-01', 0, ''],
		];
	}

	/** The reported case: a date outside the fiscal year is refused, and the order is not invoiced or posted. */
	#[DataProvider('datesOutsideTheYear')]
	public function testAnInvoiceDateOutsideTheFiscalYearIsRefused(int $orderYear, string $orderDay, int $sentYear, string $sentDay): void
	{
		$order = $this->order(self::inYear($orderDay, $orderYear));
		$sent = $sentDay === '' ? '' : self::inYear($sentDay, $sentYear);
		$before = $this->state($order);

		$answer = $this->invoice($order, $sent);

		$this->assertIsString($answer, 'the refusal is a text, not the order id');
		$this->assertStringStartsWith('Invoicedate', $answer);
		$this->assertSame($before, $this->state($order), 'the refused order is left as it was');
		$this->assertSame(0, $this->postings($order), 'nothing is posted for the refused order');
	}

	/** The fiscal year in use is closed for posting (box5 off): its dates are refused too. */
	public function testAnInvoiceDateInAClosedFiscalYearIsRefused(): void
	{
		$order = $this->order(self::inYear('-12-01'));
		$before = $this->state($order);
		self::rows("UPDATE grupper SET box5 = '' WHERE art = 'RA' AND kodenr = $1", [(string)self::$regnaar]);
		try {
			$answer = $this->invoice($order, self::inYear('-12-20'));
		} finally {
			self::rows("UPDATE grupper SET box5 = 'on' WHERE art = 'RA' AND kodenr = $1", [(string)self::$regnaar]);
		}

		$this->assertIsString($answer, 'the refusal is a text, not the order id');
		$this->assertStringStartsWith('Invoicedate', $answer);
		$this->assertSame($before, $this->state($order), 'the refused order is left as it was');
		$this->assertSame(0, $this->postings($order), 'nothing is posted for the refused order');
	}

	/** @return array<string, array{string}> the date sent ('' = none, the order date is used) */
	public static function datesInsideTheYear(): array
	{
		return [
			'a date'  => ['-12-20'],
			'no date' => [''],
		];
	}

	/** An order dated in the open fiscal year is invoiced and posted as before. */
	#[DataProvider('datesInsideTheYear')]
	public function testAnInvoiceDateInsideTheOpenFiscalYearIsInvoiced(string $sentDay): void
	{
		$order = $this->order(self::inYear('-12-01'));
		$date = $sentDay === '' ? self::inYear('-12-01') : self::inYear($sentDay);

		$answer = $this->invoice($order, $sentDay === '' ? '' : $date);

		$this->assertSame($order, (int)$answer, 'the invoice answers the order id');
		$after = $this->state($order);
		$this->assertNotNull($after['fakturanr'], 'the order has an invoice number');
		$this->assertSame($date, $after['fakturadate'], 'the invoice date is the one sent, or the order date');
		$this->assertGreaterThan(0, $this->postings($order), 'the invoice is posted');
	}

	/** A date in the tenant's fiscal year (January to December of grupper RA box2), moved by whole years. */
	private static function inYear(string $monthDay, int $years = 0): string
	{
		$year = self::one("SELECT box2 FROM grupper WHERE art = 'RA' AND kodenr = $1", [(string)self::$regnaar]);
		return sprintf('%04d', (int)$year['box2'] + $years) . $monthDay;
	}

	/** An open order of one item in the base currency, ordered and delivered on the date given. */
	private function order(string $ordredate): int
	{
		$item = self::$fx->item();
		$order = self::$fx->order(self::$fx->debtor(), [['item' => $item]], ['ordredate' => $ordredate, 'valuta' => 'DKK']);
		self::rows('UPDATE ordrer SET levdate = $1 WHERE id = $2', [$ordredate, $order['id']]);
		return $order['id'];
	}

	/** @return array{status:string, fakturanr:?string, fakturadate:?string, levdate:?string} */
	private function state(int $order): array
	{
		return self::one('SELECT status, fakturanr, fakturadate, levdate FROM ordrer WHERE id = $1', [$order]);
	}

	private function postings(int $order): int
	{
		return (int)self::one('SELECT count(*) AS n FROM transaktioner WHERE ordre_id = $1', [$order])['n'];
	}

	/** @return mixed The decoded JSON answer. */
	private function invoice(int $order, string $date)
	{
		$res = self::runChild('run_rest_api.php', [json_encode([
			'db' => CharacterizationEnv::testDb(),
			'saldiuser' => 'chartest',
			'key' => self::$key,
			'action' => 'fakturer_ordre',
			'saldi_ordre_id' => (string)$order,
			'fakturadate' => $date,
		])]);
		$lines = array_values(array_filter(explode("\n", trim($res['stdout'])), 'strlen'));
		$this->assertNotSame([], $lines, "rest_api.php gave no answer.\nstderr: {$res['stderr']}");
		return json_decode(end($lines), true);
	}
}
