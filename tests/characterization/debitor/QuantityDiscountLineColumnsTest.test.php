<?php
// tests/characterization/debitor/QuantityDiscountLineColumnsTest.test.php
//
// SST-1216: on the sales order page (debitor/ordre.php) the quantity discount line under an item line
// («Mængderabat -10 %») was drawn one column to the left. ordrelinjer() writes it as an extra row, and that row had
// no cell under the drag handle (⋮⋮) that the header and the item line start with, no Lager cell when there are
// several warehouses, and no Procent cell with percentage invoicing. So the text stood under Enhed, the price under
// Beskrivelse and the line total under Rabat, while Procent and I alt stayed empty.
//
// Pins: the discount row has as many visible cells as the item line up to I alt, its text stands under Beskrivelse,
// the discount per unit under Pris and the line total under I alt; with one warehouse and without percentage
// invoicing, and with two warehouses and percentage invoicing. The amounts are unchanged.
// For a reverse charge customer (O/B) the checkbox stays on the item line, the discount line has none, and drawing
// the discount line raises no PHP warning (it passed $serienr[$x], an offset into a string, to var2str()).
// The O/B heading stands over the checkboxes: the item lines have a serial number/batch cell and the delete button
// after I alt (and KDO, Levér) that the header had no heading for, so O/B stood one or two columns to the left of the
// checkboxes, with or without a quantity discount line. Pinned for a new order, an order with the Levér columns (and a
// text line without an item) and an item line with a serial number; without a reverse charge customer there is neither
// an O/B heading nor a checkbox.
//
// Runs against the test group's own tenant through support/run_debitor_order_page.php and skips cleanly when the
// database stack is not reachable.
//
// History:
// 20261224 CL/MMR SST-1216 Created.
// 20261224 CL/MMR SST-1216 The O/B checkbox of a reverse charge customer and no warnings from the discount line.
// 20261224 CL/MMR SST-1216 The O/B heading stands over the O/B checkboxes of every item line.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class QuantityDiscountLineColumnsTest extends CharacterizationTestCase
{
	/** @var array{id:int, kontonr:string} */
	private static array $debtor;

	/** @var array{id:int, varenr:string, salgspris:float, kostpris:float, gruppe:int} */
	private static array $item;

	/** @var list<int> warehouse groups (art LG) this class added */
	private static array $createdLg = array();

	/** @var array{id:int, box4:?string, box12:?string}|null the DIV 3 row whose box4 (quick invoicing) and box12 (percentage invoicing) the class changed */
	private static ?array $div3 = null;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$debtor = self::$fx->debtor();
		self::$item = self::$fx->item(array('salgspris' => 10.00, 'kostpris' => 5.00));
		// 10 % quantity discount from 2 units, as set on the item card.
		self::rows("UPDATE varer SET m_type = 'percent', m_antal = '0;2', m_rabat = '0;10' WHERE id = $1", array(self::$item['id']));
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$tenant) && self::$tenant) {
			self::setPercentageInvoicing(null);
			self::setQuickInvoicing(null);
			self::setWarehouses(1);
		}
		parent::tearDownAfterClass();
	}

	/** Switch «Anvend procentfakturering» (grupper DIV 3 box12) on or off; null restores the tenant's own value. */
	private static function setPercentageInvoicing(?bool $on): void
	{
		self::setDiv3Box('box12', $on);
	}

	/** Switch quick invoicing (grupper DIV 3 box4, no Levér columns on the order) on or off; null restores the tenant's own value. */
	private static function setQuickInvoicing(?bool $on): void
	{
		self::setDiv3Box('box4', $on);
	}

	/** @param 'box4'|'box12' $box */
	private static function setDiv3Box(string $box, ?bool $on): void
	{
		if (self::$div3 === null) {
			$row = self::one("SELECT id, box4, box12 FROM grupper WHERE art = 'DIV' AND kodenr = '3' ORDER BY id LIMIT 1");
			if ($row === null) {
				self::markTestSkipped('the tenant has no grupper DIV 3 row');
			}
			self::$div3 = array('id' => (int)$row['id'], 'box4' => $row['box4'], 'box12' => $row['box12']);
		}
		self::rows("UPDATE grupper SET $box = $1 WHERE id = $2", array($on === null ? self::$div3[$box] : ($on ? 'on' : ''), self::$div3['id']));
	}

	/** Make the tenant have at least $count warehouses (grupper art LG); 1 removes the ones this class added. */
	private static function setWarehouses(int $count): void
	{
		if ($count <= 1) {
			foreach (self::$createdLg as $id) {
				self::rows('DELETE FROM grupper WHERE id = $1', array($id));
			}
			self::$createdLg = array();
			return;
		}
		$have = self::one("SELECT count(*) AS n, COALESCE(max(kodenr::int), 0) AS top FROM grupper WHERE art = 'LG'");
		$next = (int)$have['top'];
		for ($n = (int)$have['n']; $n < $count; $n++) {
			$next++;
			$row = self::one("INSERT INTO grupper (beskrivelse, kodenr, art, fiscal_year) VALUES ($1, $2, 'LG', $3) RETURNING id",
				array('Lager SST1216 ' . $next, (string)$next, self::$regnaar));
			self::$createdLg[] = (int)$row['id'];
		}
	}

	/** A new order for 4 units at 10,00 whose line carries the 10 % quantity discount (1,00 per unit). */
	private function order(): int
	{
		$order = self::$fx->order(self::$debtor, array(array('item' => self::$item, 'antal' => 4, 'pris' => 10.00)));
		self::rows("UPDATE ordrelinjer SET m_rabat = 1, rabatart = 'percent' WHERE ordre_id = $1", array($order['id']));
		return (int)$order['id'];
	}

	/**
	 * Open the order and return the visible cells of the header, the item line and the discount line.
	 *
	 * @return array{header: list<string>, item: list<\DOMElement>, discount: list<\DOMElement>, warnings: list<string>}
	 */
	private function rowsOf(int $order): array
	{
		$result = $this->runChildJson('run_debitor_order_page.php', array("id=$order", CharacterizationEnv::sessionId()));
		$this->assertSame(200, (int)($result['status'] ?: 200));

		$doc = new \DOMDocument();
		libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="UTF-8">' . $result['html']);
		libxml_clear_errors();
		$xp = new \DOMXPath($doc);

		$headerRows = $xp->query("//tr[contains(concat(' ', normalize-space(@class), ' '), ' tr4-spacing ')]");
		$this->assertGreaterThan(0, $headerRows->length, 'the order lines header row was drawn');
		$header = array_map(static fn(\DOMElement $td) => trim($td->textContent), self::visibleCells($headerRows->item(0)));

		$discountInputs = $xp->query("//input[contains(@value, 'Mængderabat')]");
		$this->assertSame(1, $discountInputs->length, 'one quantity discount line was drawn; warnings: ' . implode("\n", $result['warnings']));
		$discountRow = $discountInputs->item(0)->parentNode->parentNode;
		$this->assertSame('tr', $discountRow->nodeName);

		$itemRows = $xp->query("//tr[contains(concat(' ', normalize-space(@class), ' '), ' ordrelinje ')]");
		$this->assertGreaterThan(0, $itemRows->length, 'the item line was drawn');

		return array('header' => $header, 'item' => self::visibleCells($itemRows->item(0)), 'discount' => self::visibleCells($discountRow),
			'warnings' => array_map('strval', (array)$result['warnings']));
	}

	/** @return list<\DOMElement> the row's own td cells that take a column (not display:none). */
	private static function visibleCells(\DOMNode $tr): array
	{
		$cells = array();
		foreach ($tr->childNodes as $node) {
			if ($node instanceof \DOMElement && $node->nodeName === 'td' && !preg_match('/display\s*:\s*none/i', $node->getAttribute('style'))) {
				$cells[] = $node;
			}
		}
		return $cells;
	}

	/** The value of the input in a cell, or '' for an empty cell. */
	private static function cellValue(\DOMElement $td): string
	{
		foreach ($td->getElementsByTagName('input') as $input) {
			return trim($input->getAttribute('value'));
		}
		return trim($td->textContent);
	}

	private function assertDiscountLineUnderTheRightHeadings(int $order, bool $warehouse, bool $percent): void
	{
		$rows = $this->rowsOf($order);
		$header = $rows['header'];
		$beskrivelse = array_search('Beskrivelse', $header, true);
		$pris = array_search('Pris', $header, true);
		$ialt = array_search('I alt', $header, true);
		$this->assertNotFalse($beskrivelse, 'header: ' . implode(' | ', $header));
		$this->assertNotFalse($pris);
		$this->assertNotFalse($ialt);
		$this->assertSame($warehouse, in_array('Lager', $header, true), 'the Lager column: ' . implode(' | ', $header));
		$this->assertSame($percent, in_array('Procent', $header, true), 'the Procent column: ' . implode(' | ', $header));

		$discount = array_map(array(self::class, 'cellValue'), $rows['discount']);
		$this->assertCount($ialt + 1, $discount, 'the discount line has a cell for every column up to I alt: ' . implode(' | ', $discount));
		$this->assertSame('', $discount[0], 'nothing under the drag handle');
		$this->assertSame('Mængderabat -10 %', $discount[$beskrivelse], 'the discount text stands under Beskrivelse');
		$this->assertSame('-1,00', $discount[$pris], 'the discount per unit stands under Pris');
		$this->assertSame('-4,00', $discount[$ialt], 'the line total stands under I alt');

		$item = array_map(array(self::class, 'cellValue'), $rows['item']);
		$this->assertSame('40,00', $item[$ialt], 'the item line itself is unchanged: 40,00 under I alt');
		$this->assertNotContains('O/B', $header, 'no O/B column for a customer without reverse charge');
		$this->assertSame(array(), self::checkboxes(array_merge($rows['item'], $rows['discount'])), 'and no O/B checkbox on the lines');
		$this->assertSame(array(), array_values(array_filter($rows['warnings'], static fn(string $w) => str_contains($w, 'ordre.php'))),
			'drawing the order lines raises no warning in debitor/ordre.php');
	}

	/** @param list<\DOMElement> $cells @return list<string> the names of the checkboxes in the cells */
	private static function checkboxes(array $cells): array
	{
		$names = array();
		foreach ($cells as $td) {
			foreach ($td->getElementsByTagName('input') as $input) {
				if ($input->getAttribute('type') === 'checkbox') {
					$names[] = $input->getAttribute('name');
				}
			}
		}
		return $names;
	}

	/** The column each cell starts in, counting colspan. @param list<\DOMElement> $cells @return list<int> */
	private static function columnsOf(array $cells): array
	{
		$columns = array();
		$column = 0;
		foreach ($cells as $td) {
			$columns[] = $column;
			$column += max(1, (int)$td->getAttribute('colspan'));
		}
		return $columns;
	}

	/** @param list<\DOMElement> $cells the row as text for a failure message, «{2}» after a cell spanning two columns */
	private static function rowText(array $cells): string
	{
		return implode(' | ', array_map(static function (\DOMElement $td): string {
			$names = self::checkboxes(array($td));
			$text = $names ? '[' . implode(',', $names) . ']' : (self::cellValue($td) !== '' ? self::cellValue($td) : (trim($td->textContent) !== '' ? trim($td->textContent) : '_'));
			$span = (int)$td->getAttribute('colspan');
			return mb_substr(preg_replace('/\s+/', ' ', $text), 0, 20) . ($span > 1 ? '{' . $span . '}' : '');
		}, $cells));
	}

	/**
	 * Open the order and return the header cells and the visible cells of each item line (not the empty input line).
	 *
	 * @return array{header: list<\DOMElement>, lines: list<list<\DOMElement>>, warnings: list<string>}
	 */
	private function linesOf(int $order): array
	{
		$result = $this->runChildJson('run_debitor_order_page.php', array("id=$order", CharacterizationEnv::sessionId()));
		$this->assertSame(200, (int)($result['status'] ?: 200));

		$doc = new \DOMDocument();
		libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="UTF-8">' . $result['html']);
		libxml_clear_errors();
		$xp = new \DOMXPath($doc);

		$headerRows = $xp->query("//tr[contains(concat(' ', normalize-space(@class), ' '), ' tr4-spacing ')]");
		$this->assertGreaterThan(0, $headerRows->length, 'the order lines header row was drawn');
		$lines = array();
		$query = "//tr[contains(concat(' ', normalize-space(@class), ' '), ' ordrelinje ')][.//input[starts-with(@name, 'posn') and @name != 'posn0']]";
		foreach ($xp->query($query) as $tr) {
			$lines[] = self::visibleCells($tr);
		}
		return array('header' => self::visibleCells($headerRows->item(0)), 'lines' => $lines, 'warnings' => array_map('strval', (array)$result['warnings']));
	}

	/**
	 * A reverse charge customer's order: line 1 is the item with the quantity discount (it gets a discount line),
	 * line 2 an item without discount, optionally with a serial number (the line then shows the serial number icon),
	 * and optionally line 3 a text line without an item.
	 */
	private function reverseChargeOrder(int $status, bool $serialNumber, bool $textLine = false): int
	{
		$plain = self::$fx->item(array('salgspris' => 20.00, 'kostpris' => 8.00));
		$order = self::$fx->order(self::$debtor, array(
			array('item' => self::$item, 'antal' => 4, 'pris' => 10.00),
			array('item' => $plain, 'antal' => 1, 'pris' => 20.00),
		), array('status' => $status));
		self::rows("UPDATE ordrelinjer SET m_rabat = 1, rabatart = 'percent' WHERE ordre_id = $1 AND vare_id = $2", array($order['id'], self::$item['id']));
		if ($serialNumber) {
			self::rows("UPDATE ordrelinjer SET serienr = 'on' WHERE ordre_id = $1 AND vare_id = $2", array($order['id'], $plain['id']));
		}
		if ($textLine) {
			self::rows("INSERT INTO ordrelinjer (ordre_id, vare_id, varenr, beskrivelse, enhed, posnr, antal, pris, kostpris, rabat, momssats, procent, leveres, leveret, oprettet_af)
				VALUES ($1, 0, '', 'SST-1216 tekstlinje', '', 3, 0, 0, 0, 0, 0, 100, 0, 0, 'chartest')", array($order['id']));
		}
		self::rows("UPDATE ordrer SET omvbet = 'on' WHERE id = $1", array($order['id']));
		return (int)$order['id'];
	}

	private function assertObHeadingOverTheCheckboxes(int $order, bool $deliveryColumns, bool $serialNumberIcon = false, int $lineCount = 2): void
	{
		$page = $this->linesOf($order);
		$header = array_map(static fn(\DOMElement $td) => trim($td->textContent), $page['header']);
		$ob = array_search('O/B', $header, true);
		$this->assertNotFalse($ob, 'the header has the O/B column: ' . self::rowText($page['header']));
		$this->assertSame(count($header) - 1, $ob, 'O/B is the last heading');
		$this->assertSame($deliveryColumns, in_array('Levér', $header, true), 'the Levér columns: ' . self::rowText($page['header']));
		$obColumn = self::columnsOf($page['header'])[$ob];

		$this->assertCount($lineCount, $page['lines'], "$lineCount order lines were drawn");
		$icons = 0;
		foreach ($page['lines'][1] as $td) {
			foreach ($td->getElementsByTagName('img') as $img) {
				$icons += str_contains($img->getAttribute('src'), 'serienr.png') ? 1 : 0;
			}
		}
		$this->assertSame($serialNumberIcon ? 1 : 0, $icons, 'the serial number icon on line 2: ' . self::rowText($page['lines'][1]));
		foreach ($page['lines'] as $n => $cells) {
			$at = null;
			foreach ($cells as $i => $td) {
				if (self::checkboxes(array($td)) === array('omvbet[' . ($n + 1) . ']')) {
					$at = $i;
				}
			}
			$this->assertNotNull($at, 'line ' . ($n + 1) . ' has its O/B checkbox: ' . self::rowText($cells));
			$this->assertSame($obColumn, self::columnsOf($cells)[$at], 'line ' . ($n + 1) . ': the O/B heading stands over the checkbox'
				. "\nheader: " . self::rowText($page['header']) . "\nline:   " . self::rowText($cells));
		}
		$this->assertSame(array(), array_values(array_filter($page['warnings'], static fn(string $w) => str_contains($w, 'ordre.php'))),
			'drawing the order lines raises no warning in debitor/ordre.php');
	}

	public function testObHeadingOverTheCheckboxesOnANewOrder(): void
	{
		self::setPercentageInvoicing(false);
		self::setWarehouses(1);
		$this->assertObHeadingOverTheCheckboxes($this->reverseChargeOrder(0, false), false);
	}

	public function testObHeadingOverTheCheckboxesWithTheDeliveryColumns(): void
	{
		self::setPercentageInvoicing(false);
		self::setWarehouses(1);
		self::setQuickInvoicing(false);
		try {
			$this->assertObHeadingOverTheCheckboxes($this->reverseChargeOrder(1, false, true), true, false, 3);
		} finally {
			self::setQuickInvoicing(null);
		}
	}

	public function testObHeadingOverTheCheckboxesWithASerialNumberLine(): void
	{
		self::setPercentageInvoicing(false);
		self::setWarehouses(1);
		self::setQuickInvoicing(false);
		try {
			$this->assertObHeadingOverTheCheckboxes($this->reverseChargeOrder(1, true), true, true);
		} finally {
			self::setQuickInvoicing(null);
		}
	}

	public function testReverseChargeCheckboxStaysOnTheItemLine(): void
	{
		self::setPercentageInvoicing(false);
		self::setWarehouses(1);
		$order = $this->order();
		self::rows("UPDATE ordrer SET omvbet = 'on' WHERE id = $1", array($order));
		$rows = $this->rowsOf($order);
		$this->assertContains('O/B', $rows['header'], 'the header has the O/B column: ' . implode(' | ', $rows['header']));

		$this->assertSame(array('omvbet[1]'), self::checkboxes($rows['item']), 'the item line has its O/B checkbox');
		$last = $rows['item'][count($rows['item']) - 1];
		$this->assertSame(array('omvbet[1]'), self::checkboxes(array($last)), 'as the last cell of the item line, as on a line without discount');
		$this->assertSame(array(), self::checkboxes($rows['discount']), 'the quantity discount line has no O/B checkbox');
		$this->assertSame('-4,00', self::cellValue($rows['discount'][count($rows['discount']) - 1]), 'the discount line still ends with its total under I alt');
		$this->assertSame(array(), array_values(array_filter($rows['warnings'], static fn(string $w) => str_contains($w, 'ordre.php'))),
			'drawing the order lines raises no warning in debitor/ordre.php');
	}

	public function testOneWarehouseWithoutPercentageInvoicing(): void
	{
		self::setPercentageInvoicing(false);
		self::setWarehouses(1);
		$this->assertDiscountLineUnderTheRightHeadings($this->order(), false, false);
	}

	public function testTwoWarehousesWithPercentageInvoicing(): void
	{
		self::setPercentageInvoicing(true);
		self::setWarehouses(2);
		try {
			$this->assertDiscountLineUnderTheRightHeadings($this->order(), true, true);
		} finally {
			self::setPercentageInvoicing(null);
			self::setWarehouses(1);
		}
	}
}
