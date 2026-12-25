<?php
// tests/characterization/lager/ProductCardNewVariantTest.test.php
//
// Lager > Varekort, a new variant («Stregkode for valgte varianter»). Saving it read $variantsum, which nothing sets,
// so every new variant gave the warning «Undefined variable $variantsum» (lager/varekort.php). The value it chose,
// $var_type_beh, was not used: the variant is inserted with stock 0.
//
// Pins: a new variant of two variant types is saved with its types joined by a tab (variant_type VARCHAR(100), as
// includes/opdat_4.0.php makes it on an updated ledger), its barcode and a stock row, and saving it raises no PHP
// warning about $variantsum.
// The page runs in a child process (support/run_product_card_page.php) against the class's own tenant: the card is
// opened, its form is posted back with Gem the way a browser posts it, and variant_varer is read afterwards.
//
// temp/ is left as it was found (support/RepoTempSnapshot.php).
//
// History:
// 20261225 CL/MMR SST-1253 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';
require_once __DIR__ . '/../support/RepoTempSnapshot.php';

final class ProductCardNewVariantTest extends CharacterizationTestCase
{
	private int $item = 0;
	/** @var list<int> */
	private array $groups = array();
	/** @var list<int> one variant type (variant_typer) per group */
	private array $types = array();
	/** temp/<db>/ must exist: Gem opens temp/<db>/rest_api.log for the shop sync */
	private static ?RepoTempSnapshot $temp = null;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$temp = RepoTempSnapshot::take(array(CharacterizationEnv::testDb()));
		// As includes/opdat_4.0.php leaves it on an updated ledger: a variant of two types is stored as "id<TAB>id".
		self::rows('ALTER TABLE variant_varer ALTER COLUMN variant_type TYPE VARCHAR(100)');
	}

	public static function tearDownAfterClass(): void
	{
		if (self::$temp !== null) {
			self::$temp->restore(); // the logs, images and navigation file the card made under temp/
			self::$temp = null;
		}
		parent::tearDownAfterClass();
	}

	protected function setUp(): void
	{
		foreach (array('Størrelse' => 'M', 'Farve' => 'Rød') as $group => $type) {
			$g = (int) self::one('INSERT INTO varianter (beskrivelse) VALUES ($1) RETURNING id', array($group))['id'];
			$this->groups[] = $g;
			$this->types[] = (int) self::one('INSERT INTO variant_typer (variant_id, beskrivelse) VALUES ($1, $2) RETURNING id', array($g, $type))['id'];
		}
		$this->item = self::$fx->item()['id'];
	}

	protected function tearDown(): void
	{
		self::rows('DELETE FROM lagerstatus WHERE vare_id = $1', array($this->item));
		self::rows('DELETE FROM variant_varer WHERE vare_id = $1', array($this->item));
		self::rows('DELETE FROM varer WHERE id = $1', array($this->item));
		foreach ($this->groups as $g) {
			self::rows('DELETE FROM variant_typer WHERE variant_id = $1', array($g));
			self::rows('DELETE FROM varianter WHERE id = $1', array($g));
		}
		$this->groups = array();
		$this->types = array();
	}

	public function testANewVariantIsSavedWithoutAWarning(): void
	{
		$open = self::runChild('run_product_card_page.php', array(CharacterizationEnv::sessionId(), 'id=' . $this->item));
		$this->assertStringContainsString('name="var_type_stregk"', $open['stdout'], 'the card offers a new variant');
		$fields = PageForm::fields($open['stdout'], 'varekort');
		$fields['var_type'] = array((string) $this->types[0], (string) $this->types[1]);
		$fields['var_type_stregk'] = '5790000088011';
		$fields['saveItem'] = 'Gem';
		$res = self::runChild(
			'run_product_card_page.php',
			array(CharacterizationEnv::sessionId(), 'id=' . $this->item, http_build_query($fields))
		);

		$this->assertStringNotContainsString('$variantsum', $res['stderr'], 'saving a new variant reads no unset variable');
		$this->assertDoesNotMatchRegularExpression('/Query failed|syntax error/i', $res['stderr'] . $res['stdout'], 'no SQL error');
		$rows = self::rows('SELECT id, variant_type, variant_stregkode, variant_beholdning FROM variant_varer WHERE vare_id = $1', array($this->item));
		$this->assertCount(1, $rows);
		$this->assertSame($this->types[0] . "\t" . $this->types[1], (string) $rows[0]['variant_type']);
		$this->assertSame('5790000088011', (string) $rows[0]['variant_stregkode']);
		$this->assertEquals(0, (float) $rows[0]['variant_beholdning'], 'a new variant starts with stock 0');
		$stock = self::one('SELECT count(*) AS n FROM lagerstatus WHERE vare_id = $1 AND variant_id = $2', array($this->item, (int) $rows[0]['id']));
		$this->assertSame(1, (int) $stock['n'], 'the new variant gets its stock row');
	}
}
