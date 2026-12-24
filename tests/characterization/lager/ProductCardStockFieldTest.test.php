<?php
// tests/characterization/lager/ProductCardStockFieldTest.test.php
//
// Lager > Varekort with two warehouses. Saving the card with a stock field left empty (or holding text) stopped the
// page with «Uncaught TypeError: Unsupported operand types: int + string» (lager/varekort.php, the loop that adds the
// new stock per warehouse): the field went into the sum as posted, and PHP 8 does not add an empty string.
//
// Pins: such a field keeps that warehouse's stock (Morten 2026-12-20: «Uændret»), also in the stock-change question
// and stocklog, and the card saves without a PHP error; a number still sets the stock; a decimal comma is read as a
// decimal point; the card's other fields are saved as before. The page runs in a child process
// (support/run_product_card_page.php) against the class's own tenant: the card is opened once, its form is posted
// back with Gem the way a browser posts it, and the stock is read from lagerstatus.
//
// History:
// 20261220 CL/MMR SST-1205 Created.
//                 With «Bekræft lagerændring» on, an empty field counts as that warehouse's current stock in the question and in stocklog.
//                 OK books nothing for that warehouse, so stock that arrives before Gem or while the question is open is kept.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class ProductCardStockFieldTest extends CharacterizationTestCase
{
	private const STOCK = array(1 => 5, 2 => 7);

	private int $itemId = 0;
	/** @var list<int> the warehouse groups (grupper art 'LG') this test added */
	private array $warehouses = array();

	/** grupper art 'DIV' kodenr 3 box6 (FIFO) before the test; with FIFO on the card shows the stock read-only */
	private ?string $fifo = null;

	protected function setUp(): void
	{
		$div = self::one("SELECT box6 FROM grupper WHERE art = 'DIV' AND kodenr = '3'");
		$this->fifo = $div === null ? null : (string)$div['box6'];
		self::rows("UPDATE grupper SET box6 = '' WHERE art = 'DIV' AND kodenr = '3'");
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
		if ($this->fifo !== null) {
			self::rows("UPDATE grupper SET box6 = $1 WHERE art = 'DIV' AND kodenr = '3'", array($this->fifo));
		}
		self::rows('DELETE FROM batch_salg WHERE vare_id = $1', array($this->itemId));
		self::rows('DELETE FROM batch_kob WHERE vare_id = $1', array($this->itemId));
		self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', array($this->itemId));
		self::rows('DELETE FROM stocklog WHERE item_id = $1', array($this->itemId));
		self::rows("DELETE FROM settings WHERE var_name = 'confirmStockChange' AND var_grp = 'items'");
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
	 * @param array<string, string> $extra other form fields to change, by field name (e.g. 'notes')
	 * @return array{exit: int, stdout: string, stderr: string} the save request, as runChild() returns it
	 */
	private function saveCard(array $stockFields, array $extra = array()): array
	{
		$open = self::runChild('run_product_card_page.php', array(CharacterizationEnv::sessionId(), 'id=' . $this->itemId));
		$fields = PageForm::fields($open['stdout'], 'varekort');
		foreach ($stockFields as $warehouse => $typed) {
			$this->assertMatchesRegularExpression("/<input class='inputbox' type='text'[^>]*name='ny_lagerbeh\\[$warehouse\\]'/", $open['stdout'], "the card has an editable stock field for warehouse $warehouse");
			$fields["ny_lagerbeh[$warehouse]"] = $typed;
		}
		$fields = array_merge($fields, $extra);
		$fields['saveItem'] = 'Gem';
		$saved = self::runChild(
			'run_product_card_page.php',
			array(CharacterizationEnv::sessionId(), 'id=' . $this->itemId, http_build_query($fields))
		);
		$this->assertNoNewDiagnostics($saved['stderr']);
		return $saved;
	}

	/** No fatal error, and no warning from the lines this fix touched (the legacy page has other, older warnings). */
	private function assertNoNewDiagnostics(string $stderr): void
	{
		$this->assertDoesNotMatchRegularExpression('/Fatal error|TypeError|Unsupported operand|A non-numeric value|stockFieldInput\.php/', $stderr, 'no PHP error from the stock fields');
	}

	private function confirmOn(): void
	{
		self::rows("DELETE FROM settings WHERE var_name = 'confirmStockChange' AND var_grp = 'items'");
		self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('confirmStockChange', 'items', 'on')");
	}

	/**
	 * Answers the «Du er ved at ændre lagerbeholdningen» question the save drew, with OK (and a reason and initials) or Afbryd.
	 *
	 * @return array{exit: int, stdout: string, stderr: string} the answer request, as runChild() returns it
	 */
	private function answer(string $dialog, bool $ok): array
	{
		$fields = PageForm::fields($dialog, 'confirmStockChange');
		if ($ok) {
			$fields['reason'] = 'Optalt';
			$fields['initials'] = 'TST';
			$fields['acceptStockChange'] = 'OK';
		} else {
			$fields['cancelStockChange'] = 'Afbryd';
		}
		$res = self::runChild('run_product_card_page.php', array(CharacterizationEnv::sessionId(), 'id=' . $this->itemId, http_build_query($fields)));
		$this->assertNoNewDiagnostics($res['stderr']);
		return $res;
	}

	/** Stock arriving in a warehouse (a purchase receipt): a batch and the stock rows, as a receipt books them. */
	private function receive(int $warehouse, float $qty): void
	{
		self::rows(
			"INSERT INTO batch_kob (kobsdate, fakturadate, vare_id, variant_id, linje_id, ordre_id, pris, antal, rest, lager)
			 VALUES (CURRENT_DATE, CURRENT_DATE, $1, 0, 0, 0, 75, $2, $2, $3)",
			array($this->itemId, $qty, $warehouse)
		);
		self::rows('UPDATE lagerstatus SET beholdning = beholdning + $1 WHERE vare_id = $2 AND lager = $3', array($qty, $this->itemId, $warehouse));
		self::rows('UPDATE varer SET beholdning = beholdning + $1 WHERE id = $2', array($qty, $this->itemId));
	}

	/** @return array{rest: float, salesInWarehouse2: int} what the purchase batches hold, and the sales booked from warehouse 2 */
	private function batches(): array
	{
		$rest = self::one('SELECT COALESCE(SUM(rest), 0) AS rest FROM batch_kob WHERE vare_id = $1', array($this->itemId));
		$sales = self::one('SELECT count(*) AS n FROM batch_salg WHERE vare_id = $1 AND lager = 2', array($this->itemId));
		return array('rest' => (float)$rest['rest'], 'salesInWarehouse2' => (int)$sales['n']);
	}

	/** @return list<float> the corrections stocklog holds for the item */
	private function corrections(): array
	{
		return array_map(
			static fn(array $row): float => (float)$row['correction'],
			self::rows('SELECT correction FROM stocklog WHERE item_id = $1 ORDER BY id', array($this->itemId))
		);
	}

	private static function asks(string $html): ?string
	{
		return preg_match('/lagerbeholdningen for varenr: \S* fra ([0-9.,-]+) til ([0-9.,-]+)</u', $html, $m) ? $m[1] . ' -> ' . $m[2] : null;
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

	public function testWithTheQuestionOnAnUnchangedCardWithAnEmptyFieldAsksNothing(): void
	{
		$this->confirmOn();
		$saved = $this->saveCard(array(1 => '5', 2 => ''));

		$this->assertNull(self::asks($saved['stdout']), 'nothing changes, so nothing is asked');
		$this->assertSame(array(), $this->corrections(), 'and nothing is logged');
		$this->assertEquals(array(1 => 5.0, 2 => 7.0), $this->stock());
	}

	public function testWithTheQuestionTheEmptyFieldCountsAsItsCurrentStock(): void
	{
		$this->confirmOn();
		$saved = $this->saveCard(array(1 => '3', 2 => ''));

		$this->assertSame('12 -> 10', self::asks($saved['stdout']), 'the question counts lager 2 as its 7');
		$this->assertEquals(array(1 => 5.0, 2 => 7.0), $this->stock(), 'nothing is booked before the answer');
		$this->answer($saved['stdout'], true);
		$this->assertSame(array(-2.0), $this->corrections(), 'stocklog gets the real change');
		$this->assertEquals(array(1 => 3.0, 2 => 7.0), $this->stock());
	}

	public function testWithTheQuestionARaiseNextToAnEmptyFieldIsAsked(): void
	{
		$this->confirmOn();
		$saved = $this->saveCard(array(1 => '12', 2 => ''));

		$this->assertSame('12 -> 19', self::asks($saved['stdout']), 'lager 1 goes up by 7, and that is asked');
		$this->answer($saved['stdout'], false);
		$this->assertSame(array(), $this->corrections(), 'Afbryd logs nothing');
		$this->assertEquals(array(1 => 5.0, 2 => 7.0), $this->stock(), 'and books nothing');
	}

	public function testWithTheQuestionTextInTheFirstFieldKeepsThatWarehouse(): void
	{
		$this->confirmOn();
		$saved = $this->saveCard(array(1 => 'abc', 2 => '3'));

		$this->assertSame('12 -> 8', self::asks($saved['stdout']));
		$this->answer($saved['stdout'], true);
		$this->assertSame(array(-4.0), $this->corrections());
		$this->assertEquals(array(1 => 5.0, 2 => 3.0), $this->stock());
	}

	public function testAChangedNoteIsSavedAsWithANumberInEveryField(): void
	{
		$this->saveCard(array(1 => '3', 2 => ''), array('notes' => 'Note med tomt felt'));
		$withEmpty = self::one('SELECT notes FROM varer WHERE id = $1', array($this->itemId))['notes'];

		$this->saveCard(array(1 => '3', 2 => '7'), array('notes' => 'Note med tal'));
		$withNumbers = self::one('SELECT notes FROM varer WHERE id = $1', array($this->itemId))['notes'];

		$this->assertSame('Note med tomt felt', $withEmpty, 'the other fields of the card are saved');
		$this->assertSame('Note med tal', $withNumbers);
		$this->assertEquals(array(1 => 3.0, 2 => 7.0), $this->stock());
	}

	public function testStockArrivingWhileTheQuestionIsOpenIsKept(): void
	{
		$this->confirmOn();
		$saved = $this->saveCard(array(1 => '3', 2 => ''));
		$this->assertSame('12 -> 10', self::asks($saved['stdout']));

		$this->receive(2, 2);
		$this->answer($saved['stdout'], true);

		$this->assertEquals(array(1 => 3.0, 2 => 9.0), $this->stock(), 'OK books lager 1 only; the 2 that arrived on lager 2 stay');
		$this->assertSame(array(-2.0), $this->corrections(), 'one correction, the change asked about');
		$this->assertSame(array('rest' => 12.0, 'salesInWarehouse2' => 0), $this->batches(), 'the batches hold 12 and nothing is sold from lager 2');
	}

	public function testStockArrivingBeforeGemIsKept(): void
	{
		$this->confirmOn();
		$open = self::runChild('run_product_card_page.php', array(CharacterizationEnv::sessionId(), 'id=' . $this->itemId));
		$fields = PageForm::fields($open['stdout'], 'varekort');
		$this->receive(2, 2);
		$fields['ny_lagerbeh[1]'] = '3';
		$fields['ny_lagerbeh[2]'] = '';
		$fields['saveItem'] = 'Gem';
		$saved = self::runChild('run_product_card_page.php', array(CharacterizationEnv::sessionId(), 'id=' . $this->itemId, http_build_query($fields)));
		$this->assertNoNewDiagnostics($saved['stderr']);
		$this->assertSame('12 -> 10', self::asks($saved['stdout']), 'the question is about the card as it was shown');

		$this->answer($saved['stdout'], true);

		$this->assertEquals(array(1 => 3.0, 2 => 9.0), $this->stock(), 'the receipt on lager 2 is kept');
		$this->assertSame(array(-2.0), $this->corrections());
		$this->assertSame(array('rest' => 12.0, 'salesInWarehouse2' => 0), $this->batches());
	}
}
