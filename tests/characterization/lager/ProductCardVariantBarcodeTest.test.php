<?php
// tests/characterization/lager/ProductCardVariantBarcodeTest.test.php
//
// Lager > Varekort, the variant barcodes. Adding a variant («Stregkode for valgte varianter», var_type_stregk)
// checked the barcode only against the same item's variants, so a barcode another item's variant already had was
// saved a second time, and a scan then found either item. The barcode also went into the SQL as typed: an apostrophe
// gave an SQL error and nothing was saved, and so did an apostrophe in an existing variant's barcode
// (variant_vare_stregkode).
//
// Pins: a new variant's barcode is refused when any item's variant has it (the rule an existing variant's barcode
// already follows), the same item's variant type or barcode is still refused, a new barcode is saved, and a barcode
// with an apostrophe is saved exactly as typed, both for a new and for an existing variant, without an SQL error.
// The page runs in a child process (support/run_product_card_page.php) against the class's own tenant: the card is
// opened, its form is posted back with Gem the way a browser posts it, and variant_varer is read afterwards.
//
// History:
// 20261224 CL/MMR SST-1242 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class ProductCardVariantBarcodeTest extends CharacterizationTestCase
{
	private int $itemA = 0;
	private int $itemB = 0;
	private int $variantGroup = 0;
	/** @var list<int> variant types (variant_typer) of the test's variant group */
	private array $types = array();
	/** @var list<int> the warehouse groups (grupper art 'LG') this test added */
	private array $warehouses = array();

	protected function setUp(): void
	{
		// The existing variant's barcode is saved in the loop over the warehouses, so the card needs one.
		if (self::one("SELECT id FROM grupper WHERE art = 'LG' AND kodenr = '1'") === null) {
			$row = self::one(
				"INSERT INTO grupper (beskrivelse, art, kodenr, fiscal_year) VALUES ('Hovedlager', 'LG', '1', $1) RETURNING id",
				array(self::$regnaar)
			);
			$this->warehouses[] = (int)$row['id'];
		}
		$group = self::one("INSERT INTO varianter (beskrivelse) VALUES ('Størrelse') RETURNING id");
		$this->variantGroup = (int)$group['id'];
		foreach (array('S', 'M', 'L') as $size) {
			$type = self::one('INSERT INTO variant_typer (variant_id, beskrivelse) VALUES ($1, $2) RETURNING id', array($this->variantGroup, $size));
			$this->types[] = (int)$type['id'];
		}
		$this->itemA = self::$fx->item()['id'];
		$this->itemB = self::$fx->item()['id'];
		// Item A already has variant S with barcode 5790000000017.
		self::addVariant($this->itemA, $this->types[0], '5790000000017');
	}

	protected function tearDown(): void
	{
		foreach (array($this->itemA, $this->itemB) as $item) {
			self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', array($item));
			self::rows('DELETE FROM variant_varer WHERE vare_id = $1', array($item));
			self::rows('DELETE FROM varer WHERE id = $1', array($item));
		}
		self::rows('DELETE FROM variant_typer WHERE variant_id = $1', array($this->variantGroup));
		self::rows('DELETE FROM varianter WHERE id = $1', array($this->variantGroup));
		foreach ($this->warehouses as $id) {
			self::rows('DELETE FROM grupper WHERE id = $1', array($id));
		}
		$this->warehouses = array();
		$this->types = array();
	}

	private static function addVariant(int $item, int $type, string $barcode): int
	{
		$row = self::one(
			"INSERT INTO variant_varer (vare_id, variant_type, variant_stregkode, variant_beholdning) VALUES ($1, $2, $3, 0) RETURNING id",
			array($item, (string)$type, $barcode)
		);
		self::rows("INSERT INTO lagerstatus (vare_id, variant_id, lager, beholdning) VALUES ($1, $2, 1, 0)", array($item, (int)$row['id']));
		return (int)$row['id'];
	}

	/**
	 * Opens item B's card, changes these form fields and saves it with Gem.
	 *
	 * @param array<string, string> $change form field => value
	 * @return array{exit: int, stdout: string, stderr: string} the save request, as runChild() returns it
	 */
	private function saveItemB(array $change): array
	{
		$open = self::runChild('run_product_card_page.php', array(CharacterizationEnv::sessionId(), 'id=' . $this->itemB));
		$this->assertStringContainsString("name=\"var_type_stregk\"", $open['stdout'], 'the card offers a new variant');
		$fields = PageForm::fields($open['stdout'], 'varekort');
		$fields = array_merge($fields, $change);
		$fields['saveItem'] = 'Gem';
		return self::runChild(
			'run_product_card_page.php',
			array(CharacterizationEnv::sessionId(), 'id=' . $this->itemB, http_build_query($fields))
		);
	}

	/** @return list<string> item B's variant barcodes */
	private function barcodesOfB(): array
	{
		$rows = self::rows('SELECT variant_stregkode FROM variant_varer WHERE vare_id = $1 ORDER BY id', array($this->itemB));
		return array_map(static fn(array $r): string => (string)$r['variant_stregkode'], $rows);
	}

	private function assertNoSqlError(array $res): void
	{
		$this->assertDoesNotMatchRegularExpression('/syntax error|Query failed|Fatal error|unterminated quoted/i', $res['stderr'] . $res['stdout'], 'no SQL or PHP error');
	}

	public function testANewVariantCannotTakeABarcodeAnotherItemsVariantHas(): void
	{
		// Before the fix: only item B's own variants were checked, so B got a second variant with A's barcode.
		$res = $this->saveItemB(array('var_type[0]' => (string)$this->types[1], 'var_type_stregk' => '5790000000017'));
		$this->assertNoSqlError($res);
		$this->assertSame(array(), $this->barcodesOfB());
		$this->assertStringContainsString('5790000000017 eller variant', $res['stdout'], 'the user is told the barcode is in use');
		$count = self::one("SELECT count(*) AS n FROM variant_varer WHERE variant_stregkode = '5790000000017'");
		$this->assertSame(1, (int)$count['n']);
	}

	public function testANewBarcodeIsSaved(): void
	{
		$res = $this->saveItemB(array('var_type[0]' => (string)$this->types[1], 'var_type_stregk' => '5790000000024'));
		$this->assertNoSqlError($res);
		$this->assertSame(array('5790000000024'), $this->barcodesOfB());
		$row = self::one('SELECT variant_type FROM variant_varer WHERE vare_id = $1', array($this->itemB));
		$this->assertSame((string)$this->types[1], (string)$row['variant_type']);
		$stock = self::one('SELECT count(*) AS n FROM lagerstatus WHERE vare_id = $1 AND variant_id > 0', array($this->itemB));
		$this->assertSame(1, (int)$stock['n'], 'the new variant gets its stock row');
	}

	public function testTheSameItemsVariantTypeOrBarcodeIsStillRefused(): void
	{
		self::addVariant($this->itemB, $this->types[1], '5790000000031');
		$res = $this->saveItemB(array('var_type[0]' => (string)$this->types[1], 'var_type_stregk' => '5790000000048'));
		$this->assertNoSqlError($res);
		$res = $this->saveItemB(array('var_type[0]' => (string)$this->types[2], 'var_type_stregk' => '5790000000031'));
		$this->assertNoSqlError($res);
		$this->assertSame(array('5790000000031'), $this->barcodesOfB());
	}

	public function testANewVariantsBarcodeWithAnApostropheIsSavedAsTyped(): void
	{
		// Before the fix: the apostrophe ended the SQL string, the insert failed and nothing was saved.
		$res = $this->saveItemB(array('var_type[0]' => (string)$this->types[1], 'var_type_stregk' => "AB'12"));
		$this->assertNoSqlError($res);
		$this->assertSame(array("AB'12"), $this->barcodesOfB());
	}

	public function testAnExistingVariantsBarcodeWithAnApostropheIsSavedAsTyped(): void
	{
		$variant = self::addVariant($this->itemB, $this->types[1], '5790000000055');
		$open = self::runChild('run_product_card_page.php', array(CharacterizationEnv::sessionId(), 'id=' . $this->itemB));
		$fields = PageForm::fields($open['stdout'], 'varekort');
		$key = array_search((string)$variant, $fields, true);
		$this->assertIsString($key, 'the card lists the variant');
		$barcodeField = str_replace('variant_vare_id', 'variant_vare_stregkode', $key);
		$this->assertArrayHasKey($barcodeField, $fields);
		$res = $this->saveItemB(array($barcodeField => "CD'34"));
		$this->assertNoSqlError($res);
		$this->assertSame(array("CD'34"), $this->barcodesOfB());
	}

	public function testAnExistingVariantStillCannotTakeAnotherItemsBarcode(): void
	{
		$variant = self::addVariant($this->itemB, $this->types[1], '5790000000062');
		$open = self::runChild('run_product_card_page.php', array(CharacterizationEnv::sessionId(), 'id=' . $this->itemB));
		$fields = PageForm::fields($open['stdout'], 'varekort');
		$key = array_search((string)$variant, $fields, true);
		$this->assertIsString($key, 'the card lists the variant');
		$res = $this->saveItemB(array(str_replace('variant_vare_id', 'variant_vare_stregkode', $key) => '5790000000017'));
		$this->assertNoSqlError($res);
		$this->assertSame(array('5790000000062'), $this->barcodesOfB());
	}
}
