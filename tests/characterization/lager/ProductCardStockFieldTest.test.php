<?php
// tests/characterization/lager/ProductCardStockFieldTest.test.php
//
// Lager > Varekort with two warehouses. Saving the card with a stock field left empty (or holding text) stopped the
// page with «Uncaught TypeError: Unsupported operand types: int + string» (lager/varekort.php, the loop that adds the
// new stock per warehouse): the field went into the sum as posted, and PHP 8 does not add an empty string.
//
// Pins: such a field keeps that warehouse's stock (Morten 2026-12-20: «Uændret») and the card saves without a PHP
// error; a number still sets the stock; a decimal comma is read as a decimal point. The page runs in a child process
// (support/run_product_card_page.php) against the class's own tenant: the card is opened once, its form is posted
// back with Gem the way a browser posts it, and the stock is read from lagerstatus.
//
// History:
// 20261220 CL/MMR Created.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class ProductCardStockFieldTest extends CharacterizationTestCase
{
	private const STOCK = array(1 => 5, 2 => 7);

	private int $itemId = 0;
	/** @var list<int> the warehouse groups (grupper art 'LG') this test added */
	private array $warehouses = array();

	protected function setUp(): void
	{
		foreach (array(1 => 'Hovedlager', 2 => 'Filial') as $kodenr => $name) {
			if (self::one("SELECT id FROM grupper WHERE art = 'LG' AND kodenr = $1", array($kodenr)) === null) {
				$row = self::one(
					"INSERT INTO grupper (beskrivelse, art, kodenr, fiscal_year) VALUES ($1, 'LG', $2, $3) RETURNING id",
					array($name, $kodenr, self::$regnaar)
				);
				$this->warehouses[] = (int)$row['id'];
			}
		}
		$item = self::$fx->item(array('beholdning' => array_sum(self::STOCK)));
		$this->itemId = $item['id'];
		foreach (self::STOCK as $warehouse => $stock) {
			// the card reads a warehouse's stock from the open purchase batches, as stock is booked
			self::rows(
				"INSERT INTO batch_kob (kobsdate, fakturadate, vare_id, variant_id, linje_id, ordre_id, pris, antal, rest, lager)
				 VALUES ('2026-01-05', '2026-01-05', $1, 0, 0, 0, 75, $2, $2, $3)",
				array($this->itemId, $stock, $warehouse)
			);
			self::rows(
				'INSERT INTO lagerstatus (vare_id, lager, variant_id, beholdning) VALUES ($1, $2, 0, $3)',
				array($this->itemId, $warehouse, $stock)
			);
		}
	}

	protected function tearDown(): void
	{
		self::rows('DELETE FROM batch_salg WHERE vare_id = $1', array($this->itemId));
		self::rows('DELETE FROM batch_kob WHERE vare_id = $1', array($this->itemId));
		self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', array($this->itemId));
		self::rows('DELETE FROM varer WHERE id = $1', array($this->itemId));
		foreach ($this->warehouses as $id) {
			self::rows('DELETE FROM grupper WHERE id = $1', array($id));
		}
		$this->warehouses = array();
	}

	/**
	 * Opens the card, puts these values in the stock fields and saves it with Gem.
	 *
	 * @param array<int, string> $stockFields warehouse => what the user typed
	 * @return string stdout and stderr of the save
	 */
	private function saveCard(array $stockFields): string
	{
		$open = self::runChild('run_product_card_page.php', array(CharacterizationEnv::sessionId(), 'id=' . $this->itemId));
		$fields = PageForm::fields($open['stdout'], 'varekort');
		foreach ($stockFields as $warehouse => $typed) {
			$this->assertArrayHasKey("ny_lagerbeh[$warehouse]", $fields, "the card shows a stock field for warehouse $warehouse");
			$fields["ny_lagerbeh[$warehouse]"] = $typed;
		}
		$fields['saveItem'] = 'Gem';
		$saved = self::runChild(
			'run_product_card_page.php',
			array(CharacterizationEnv::sessionId(), 'id=' . $this->itemId, http_build_query($fields))
		);
		$all = $saved['stdout'] . "\n" . $saved['stderr'];
		$this->assertDoesNotMatchRegularExpression('/Fatal error|TypeError|Unsupported operand/', $all, 'the card saves without a PHP error');
		return $all;
	}

	/** @return array<int, float> warehouse => stock */
	private function stock(): array
	{
		$stock = array();
		foreach (self::rows('SELECT lager, beholdning FROM lagerstatus WHERE vare_id = $1 ORDER BY lager', array($this->itemId)) as $row) {
			$stock[(int)$row['lager']] = (float)$row['beholdning'];
		}
		return $stock;
	}

	/** @return array<string, array{0: string}> */
	public static function notANumber(): array
	{
		return array(
			'left empty' => array(''),
			'text' => array('abc'),
			'only a minus' => array('-'),
		);
	}

	#[DataProvider('notANumber')]
	public function testAFieldThatIsNotANumberKeepsThatWarehousesStock(string $typed): void
	{
		$this->saveCard(array(2 => $typed));

		$this->assertEquals(array(1 => 5.0, 2 => 7.0), $this->stock());
	}

	public function testANumberStillSetsTheStock(): void
	{
		$this->saveCard(array(1 => '3', 2 => ''));

		$this->assertEquals(array(1 => 3.0, 2 => 7.0), $this->stock(), 'warehouse 1 is set, the empty warehouse 2 is kept');
	}

	public function testADecimalCommaIsReadAsADecimalPoint(): void
	{
		$this->saveCard(array(1 => '2,5'));

		$this->assertEquals(array(1 => 2.5, 2 => 7.0), $this->stock());
	}
}
