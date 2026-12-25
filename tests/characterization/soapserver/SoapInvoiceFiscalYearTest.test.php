<?php
// tests/characterization/soapserver/SoapInvoiceFiscalYearTest.test.php
//
// The SOAP invoice function (soapserver/invoice.php) invoices an order on its order date: it sets
// levdate and fakturadate to ordredate and calls levering() and bogfor() as a webservice. bogfor()
// skips its "Fakturadato udenfor regnskabsår" check for webservice callers, so an order dated in a
// year that does not exist, in the year before, or in a fiscal year closed for posting (grupper RA
// box5) was invoiced and posted there, while the order page refuses that date. REST closes the same
// gap in fakturer_ordre() (SST-1264).
//
// Pins, against a real test database: an order whose date lies outside the session's fiscal year,
// or in that year while it is closed for posting, is refused with
// "1\tInvoicedate (<date>) is outside the open fiscal year" before anything is written; the order
// keeps its status and dates and gets no invoice number and no postings. An order dated in the open
// year is invoiced and posted on its order date as before.
//
// Runs through support/run_soap_invoice.php (SST-1260) and skips cleanly when the database stack is
// not reachable.
//
// History:
// 20261225 CL/MMR SST-1265 Created: the SOAP invoice date must lie in the open fiscal year, as on the order page.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class SoapInvoiceFiscalYearTest extends CharacterizationTestCase
{
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		// invoice() writes temp/invoice.log in the checkout, as every installation has a temp folder
		$temp = CharacterizationEnv::repoRoot() . '/temp';
		if (!is_dir($temp)) {
			mkdir($temp, 0775, true);
		}
	}

	/** @return array<string, array{int, string}> year offset and month-day of the order date */
	public static function datesOutsideTheYear(): array
	{
		return [
			'order date in the year after'  => [1, '-01-15'],
			'order date in the year before' => [-1, '-12-15'],
		];
	}

	/** The reported case: an order dated outside the fiscal year is refused, not invoiced or posted. */
	#[DataProvider('datesOutsideTheYear')]
	public function testAnOrderDateOutsideTheFiscalYearIsRefused(int $years, string $monthDay): void
	{
		$date = self::inYear($monthDay, $years);
		$order = $this->order($date);
		$before = $this->state($order);

		$res = $this->invoice($order);

		$this->assertSame('1' . chr(9) . "Invoicedate ($date) is outside the open fiscal year", $res['returned'], "printed:\n" . $res['output']);
		$this->assertSame($before, $this->state($order), 'the refused order is left as it was');
		$this->assertSame(0, $this->postings($order), 'nothing is posted for the refused order');
	}

	/** The session's fiscal year is closed for posting (box5 off): its dates are refused too. */
	public function testAnOrderDateInAClosedFiscalYearIsRefused(): void
	{
		$date = self::inYear('-12-01');
		$order = $this->order($date);
		$before = $this->state($order);
		self::rows("UPDATE grupper SET box5 = '' WHERE art = 'RA' AND kodenr = $1", [(string)self::$regnaar]);
		try {
			$res = $this->invoice($order);
		} finally {
			self::rows("UPDATE grupper SET box5 = 'on' WHERE art = 'RA' AND kodenr = $1", [(string)self::$regnaar]);
		}

		$this->assertSame('1' . chr(9) . "Invoicedate ($date) is outside the open fiscal year", $res['returned'], "printed:\n" . $res['output']);
		$this->assertSame($before, $this->state($order), 'the refused order is left as it was');
		$this->assertSame(0, $this->postings($order), 'nothing is posted for the refused order');
	}

	/** An order dated in the open fiscal year is invoiced and posted on its order date, as before. */
	public function testAnOrderDateInsideTheOpenFiscalYearIsInvoiced(): void
	{
		$date = self::inYear('-12-01');
		$order = $this->order($date);

		$res = $this->invoice($order);

		$after = $this->state($order);
		$this->assertGreaterThanOrEqual(3, (int)$after['status'], "the order is invoiced; answer: " . json_encode($res['returned']) . "\nprinted:\n" . $res['output']);
		$this->assertNotSame('', trim((string)$after['fakturanr']), 'the order has an invoice number');
		$this->assertSame($date, $after['fakturadate'], 'the invoice date is the order date');
		$this->assertGreaterThan(0, $this->postings($order), 'the invoice is posted');
		$this->assertStringNotContainsString('fiscal year', (string)$res['returned']);
	}

	/** A date in the tenant's fiscal year (January to December of grupper RA box2), moved by whole years. */
	private static function inYear(string $monthDay, int $years = 0): string
	{
		$year = self::one("SELECT box2 FROM grupper WHERE art = 'RA' AND kodenr = $1", [(string)self::$regnaar]);
		return sprintf('%04d', (int)$year['box2'] + $years) . $monthDay;
	}

	/** An open order of one item in the base currency, dated on the date given. */
	private function order(string $ordredate): int
	{
		return self::$fx->order(self::$fx->debtor(), [['item' => self::$fx->item(['salgspris' => 125])]], ['ordredate' => $ordredate, 'valuta' => 'DKK'])['id'];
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

	/**
	 * Calls the SOAP function for the order, and fails on a thrown error or a failed query.
	 *
	 * @return array{returned:mixed, output:string, warnings:list<string>, thrown:?string, encoding:?string}
	 */
	private function invoice(int $order): array
	{
		$res = $this->runChildJson('run_soap_invoice.php', [CharacterizationEnv::sessionId(), (string)$order]);
		$this->assertNull($res['thrown'], 'the SOAP function ended with an error');
		foreach ($res['warnings'] as $warning) {
			$this->assertStringNotContainsString('Query failed', $warning, 'no SQL statement failed on the way');
		}
		return $res;
	}
}
