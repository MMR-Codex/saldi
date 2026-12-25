<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * Rapporter » Varer » «Salg pr. postnummer» (lager/salg_rapport.php) for an invoice in a foreign currency.
 *
 * Invoicing stores each sold unit's price in kroner (batch_salg.pris, converted at the invoice's rate by batch_salg()
 * in includes/ordrefunc.php). The report multiplied that price by the order's rate once more, so an invoice of 100 EUR
 * at 746,00 showed 5.565,16 kr. instead of 746,00 kr., and an order without a stored rate (valutakurs NULL, older and
 * imported kroner orders) showed 0,00.
 *
 * Pins: the amount column is the kroner amount invoicing stored, for an EUR invoice, a DKK invoice and a kroner order
 * without a stored rate. The orders are invoiced through levering()/bogfor() (support/run_order_invoice.php), and the
 * report page runs as a child process (support/run_salg_rapport_page.php) in the class's own tenant.
 *
 * History:
 * 20261225 CL/MMR SST-1273 Created.
 */
final class SalesByPostcodeCurrencyTest extends CharacterizationTestCase
{
	/** EUR (grupper art 'VK') at 746,00 from 30 days ago, with an exchange-difference account, as bogfor() requires. */
	private static function euro(): void
	{
		if (self::one("SELECT id FROM grupper WHERE art = 'VK' AND box1 = 'EUR'") !== null) {
			return;
		}
		$vk = self::one("SELECT COALESCE(max(kodenr), 0) + 1 AS kodenr FROM grupper WHERE art = 'VK'");
		$dif = self::one(
			"SELECT kontonr FROM kontoplan WHERE regnskabsaar = $1 AND kontotype = 'D' AND (moms IS NULL OR moms = '') ORDER BY kontonr LIMIT 1",
			[self::$regnaar]
		);
		self::rows(
			"INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, fiscal_year) VALUES ('Euro', '', $1, 'VK', 'EUR', '746,00', $2, $3)",
			[(int)$vk['kodenr'], (string)$dif['kontonr'], self::$regnaar]
		);
		self::rows("INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, CURRENT_DATE - 30, 746)", [(int)$vk['kodenr']]);
	}

	/**
	 * An invoiced order of one unit at 100,00 in this currency, to a customer in this postcode.
	 *
	 * @return int the order id
	 */
	private function invoicedOrder(array $item, string $valuta, string $postnr): int
	{
		$debtor = self::$fx->debtor();
		self::rows('UPDATE adresser SET postnr = $1, bynavn = $2 WHERE id = $3', [$postnr, "By $postnr", $debtor['id']]);
		$order = self::$fx->order($debtor, [['item' => $item, 'antal' => 1, 'pris' => 100.00]], ['valuta' => $valuta]);
		$res = self::runChild('run_order_invoice.php', ['invoice', $order['id'], CharacterizationEnv::testDb()]);
		$lines = array_values(array_filter(explode("\n", trim($res['stdout']))));
		$out = $lines ? json_decode((string)end($lines), true) : null;
		$this->assertSame('OK', $out['bogfor'] ?? null, "order {$order['id']} is invoiced\nstdout: {$res['stdout']}\nstderr: {$res['stderr']}");
		return $order['id'];
	}

	/**
	 * The report's rows, as the cells of each table row that holds this item number.
	 *
	 * @return list<list<string>>
	 */
	private function reportRows(string $varenr): array
	{
		$res = self::runChild('run_salg_rapport_page.php', [CharacterizationEnv::sessionId(), '']);
		$this->assertStringNotContainsString('Query failed', $res['stderr'], 'the report query ran');
		$this->assertStringNotContainsString('Fatal error', $res['stderr'], 'the page ran to the end');
		$dom = new DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="UTF-8">' . $res['stdout']);
		libxml_clear_errors();
		$rows = [];
		foreach ((new DOMXPath($dom))->query('//tr[td]') as $tr) {
			$cells = [];
			foreach ($tr->getElementsByTagName('td') as $td) {
				$cells[] = trim(preg_replace('/\s+/u', ' ', $td->textContent));
			}
			if (in_array($varenr, $cells, true)) {
				$rows[] = $cells;
			}
		}
		return $rows;
	}

	/** The amount column of the report row for this postcode. */
	private function amountFor(array $rows, string $postnr): string
	{
		foreach ($rows as $cells) {
			$at = array_search($postnr, $cells, true);
			if ($at !== false) {
				return $cells[$at + 2]; // Postnr, Antal, Beløb
			}
		}
		$this->fail("no report row for postcode $postnr: " . json_encode($rows, JSON_UNESCAPED_UNICODE));
	}

	public function test_the_amount_is_the_kroner_amount_invoicing_stored(): void
	{
		self::euro();
		$item = self::$fx->item(['varenr' => 'SPC1']);
		$eur = $this->invoicedOrder($item, 'EUR', '8100');
		$this->invoicedOrder($item, 'DKK', '8200');
		$noRate = $this->invoicedOrder($item, 'DKK', '8300');
		self::rows('UPDATE ordrer SET valutakurs = NULL WHERE id = $1', [$noRate]); // as older and imported kroner orders have it

		$this->assertEqualsWithDelta(746.0, (float)self::one('SELECT valutakurs FROM ordrer WHERE id = $1', [$eur])['valutakurs'], 0.001, 'precondition: the EUR invoice has the rate 746,00');
		$this->assertEqualsWithDelta(746.0, (float)self::one('SELECT pris FROM batch_salg WHERE ordre_id = $1', [$eur])['pris'], 0.001, 'precondition: invoicing stored the unit price in kroner');

		$rows = $this->reportRows('SPC1');
		$this->assertSame('746,00', $this->amountFor($rows, '8100'), '100 EUR at 746,00 is 746,00 kr. (it showed 5.565,16, the rate applied twice)');
		$this->assertSame('100,00', $this->amountFor($rows, '8200'), 'a DKK invoice shows its amount');
		$this->assertSame('100,00', $this->amountFor($rows, '8300'), 'a kroner order without a stored rate shows its amount (it showed 0,00)');
	}
}
