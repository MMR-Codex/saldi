<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * «Varespor» (lager/varespor.php), the sections «Bestilt» (open purchase orders) and «Ordrebeholdning» (open sales
 * orders), for an order with more than one line of the same item (two variants of one item, or the item twice).
 *
 * The page summed the quantity line by line and multiplied each line's price by the running quantity instead of the
 * line's own, so 2 at 10,00 and 3 at 20,00 on one order showed 120,00 instead of 80,00.
 *
 * Pins: the price column is the sum of each line's quantity x price, per order and in the «i alt» total, for a
 * purchase order and a sales order. The page runs as a child process (support/run_varespor_page.php).
 *
 * History:
 * 20261225 CL/MMR SST-1286 Created.
 */
final class ItemTraceOpenOrderPriceTest extends CharacterizationTestCase
{
	/**
	 * The page's table rows, as their cells.
	 *
	 * @return list<list<string>>
	 */
	private function pageRows(int $vareId): array
	{
		$res = self::runChild('run_varespor_page.php', [CharacterizationEnv::sessionId(), "vare_id=$vareId"]);
		$this->assertStringNotContainsString('Query failed', $res['stderr'], 'the page queries ran');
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
			$rows[] = $cells;
		}
		return $rows;
	}

	/** The last cell (the price) of the row for this order number. */
	private function priceFor(array $rows, int $ordrenr): string
	{
		foreach ($rows as $cells) {
			if (count($cells) === 5 && $cells[3] === (string)$ordrenr) {
				return $cells[4];
			}
		}
		$this->fail("no row for order $ordrenr: " . json_encode($rows, JSON_UNESCAPED_UNICODE));
	}

	/** The last cell of the total row with this label. */
	private function totalFor(array $rows, string $label): string
	{
		foreach ($rows as $cells) {
			if ($cells[0] === $label) {
				return end($cells);
			}
		}
		$this->fail("no total row $label: " . json_encode($rows, JSON_UNESCAPED_UNICODE));
	}

	public function test_an_open_order_with_two_lines_of_the_item_shows_the_sum_of_each_line(): void
	{
		$item = self::$fx->item();
		$lines = [['item' => $item, 'antal' => 2, 'pris' => 10.00], ['item' => $item, 'antal' => 3, 'pris' => 20.00]];
		$purchase = self::$fx->creditorOrder(self::$fx->creditor(), $lines);
		$sale = self::$fx->order(self::$fx->debtor(), $lines);

		$rows = $this->pageRows((int)$item['id']);
		$shown = [
			'Bestilt' => $this->priceFor($rows, $purchase['ordrenr']),
			'Bestilt i alt' => $this->totalFor($rows, 'Bestilt i alt'),
			'Ordrebeholdning' => $this->priceFor($rows, $sale['ordrenr']),
		];
		$this->assertSame(
			['Bestilt' => '80,00', 'Bestilt i alt' => '80,00', 'Ordrebeholdning' => '80,00'],
			$shown,
			'2 x 10,00 + 3 x 20,00 is 80,00 for the purchase order, its total and the sales order (it showed more, depending on the line order)'
		);
	}
}
