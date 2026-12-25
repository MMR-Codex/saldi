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
// credit_shop_order (create_credit_note()) makes a credit note dated today and invoices it through
// fakturer_ordre(); it checks today's date the same way before it creates anything, so a refusal
// leaves no unposted credit note that would block the retry.
//
// Pins: an invoice date (sent, or the order date) outside the fiscal year the request works in,
// or in that year when it is closed for posting (grupper RA box5), is refused before anything is
// written; the order keeps its status and dates and gets no invoice number and no postings.
// A date inside the open year is invoiced as before.
//
// History:
// 20261225 CL/MMR SST-1264 Created (sidefund 19): the REST invoice date must lie in the open fiscal year, as on the order page.
//                 Credit note in a closed year and an order id that does not exist (Codex).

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

	/** An order id that does not exist is answered without a write, with and without a date sent. */
	public function testAnOrderThatDoesNotExistIsAnswered(): void
	{
		foreach (['', self::inYear('-12-20')] as $date) {
			$res = $this->call(['action' => 'fakturer_ordre', 'saldi_ordre_id' => '999999', 'fakturadate' => $date]);

			$this->assertSame('Order 999999 not found', $res['answer'], "date '$date'");
			$this->assertStringNotContainsString('array offset', $res['stderr'], "date '$date'");
		}
	}

	/**
	 * A credit note in a fiscal year closed for posting is refused before anything is made, so the same call
	 * is not blocked as a duplicate once the year is open again. Whether the retried credit note is posted is
	 * not pinned here: create_credit_note() copies the lines with values the standard database refuses
	 * (ordrelinjer.varegruppe does not exist, '' for integer columns), a separate finding.
	 */
	public function testACreditNoteInAClosedFiscalYearMakesNothingAndCanBeRetried(): void
	{
		$today = date('Y-m-d');
		$open = self::one("SELECT box5 FROM grupper WHERE art = 'RA' AND kodenr = $1 AND box2 <= $2 AND box4 >= $2", [(string)self::$regnaar, substr($today, 0, 4)]);
		if (!$open || $open['box5'] !== 'on') {
			$this->markTestSkipped("the tenant's fiscal year does not cover today ($today)");
		}
		$order = $this->order($today);
		$this->assertSame($order, (int)$this->invoice($order, ''), 'the order to credit is invoiced');
		$shopId = 880000 + $order;
		self::rows('INSERT INTO shop_ordrer (saldi_id, shop_id) VALUES ($1, $2)', [$order, $shopId]);

		self::rows("UPDATE grupper SET box5 = '' WHERE art = 'RA' AND kodenr = $1", [(string)self::$regnaar]);
		try {
			$refused = $this->call(['action' => 'credit_shop_order', 'shop_ordre_id' => (string)$shopId]);
		} finally {
			self::rows("UPDATE grupper SET box5 = 'on' WHERE art = 'RA' AND kodenr = $1", [(string)self::$regnaar]);
		}
		$this->assertSame("Credit note date ($today) is outside the open fiscal year", $refused['answer']);
		$this->assertNull(self::one("SELECT id FROM ordrer WHERE kred_ord_id = $1 AND art = 'DK'", [$order]), 'no credit note is made');

		$retry = $this->call(['action' => 'credit_shop_order', 'shop_ordre_id' => (string)$shopId]);
		$this->assertNotSame("Credit note already exists for order $order", $retry['answer'], 'the retry is not blocked by the refused call');
		$this->assertNotNull(self::one("SELECT id FROM ordrer WHERE kred_ord_id = $1 AND art = 'DK'", [$order]), 'the retry makes the credit note');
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
		return $this->call(['action' => 'fakturer_ordre', 'saldi_ordre_id' => (string)$order, 'fakturadate' => $date])['answer'];
	}

	/**
	 * @param array<string, string> $params The request's action and its parameters.
	 * @return array{answer: mixed, stderr: string} The decoded JSON answer and the child's stderr.
	 */
	private function call(array $params): array
	{
		$res = self::runChild('run_rest_api.php', [json_encode([
			'db' => CharacterizationEnv::testDb(),
			'saldiuser' => 'chartest',
			'key' => self::$key,
		] + $params)]);
		$lines = array_values(array_filter(explode("\n", trim($res['stdout'])), 'strlen'));
		$this->assertNotSame([], $lines, "rest_api.php gave no answer.\nstderr: {$res['stderr']}");
		return ['answer' => json_decode(end($lines), true), 'stderr' => (string)$res['stderr']];
	}
}
