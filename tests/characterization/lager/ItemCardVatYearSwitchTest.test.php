<?php
// tests/characterization/lager/ItemCardVatYearSwitchTest.test.php
//
// Lager > Varekort with «Vis priser med moms på varekort» (settings items/vatOnItemCard) on. The card adds the item
// group's VAT rate to Salgspris when it shows the card and takes it out again when Gem saves it. The rate comes from
// vatPercent() (lager/productCardIncludes/itemVat.php) and depends on the fiscal year, and includes/online.php reads
// the year from the session's `online` row on every request. A user who opened the card in one year and switched
// year in another tab before Gem got the price shown with one year's rate and saved with the other year's rate, so
// Gem without an edit changed the stored price (review of #1473/#1488, CodeRabbit itemVat.php:38).
//
// Pins: the form carries the year it showed its prices in (hidden field vatYear), and Gem takes the VAT out with that
// year's rate, so a year switch between showing and saving stores the price unchanged. A price typed with VAT is
// stored without it. The page runs in a child process (support/run_product_card_page.php) against the class's own
// tenant: the card is opened once, its form is posted back with Gem the way a browser posts it, and the price is
// read from varer.
//
// History:
// 20261223 CL/ASR Created.
// 20261224 CL/ASR The year-switch case sets the stored price to a sentinel before Gem, so a save that writes nothing fails (review, CodeRabbit).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class ItemCardVatYearSwitchTest extends CharacterizationTestCase
{
	private const GROUP = 9701;

	private int $itemId = 0;
	private int $otherYear = 0;
	/** @var list<int> the grupper rows this test added (the second fiscal year and the item group) */
	private array $added = array();

	protected function setUp(): void
	{
		// A second fiscal year after the installed one, as Regnskabsår > Ny creates it.
		$this->otherYear = self::$regnaar + 1;
		$row = self::one(
			"INSERT INTO grupper (beskrivelse, kode, kodenr, art, box1, box2, box3, box4, box5, fiscal_year)
			 SELECT beskrivelse, kode, $1, art, box1, (cast(box2 AS integer) + 1)::text, box3, (cast(box4 AS integer) + 1)::text, box5, fiscal_year
			 FROM grupper WHERE art = 'RA' AND kodenr = $2 RETURNING id",
			array((string)$this->otherYear, (string)self::$regnaar)
		);
		$this->added[] = (int)$row['id'];

		// The item group: on a sales account with 25 % VAT in the year in use, VAT-free (box7) in the other year.
		$item = self::$fx->item(array('stocked' => false, 'salgspris' => 100));
		$this->itemId = $item['id'];
		[$salesAccount, , $rate] = self::$fx->vatSalesAccount();
		$this->assertSame(25.0, $rate, 'the stock chart of accounts carries 25 % on its sales accounts');
		$template = self::one(
			"SELECT box1, box2, box3, box8 FROM grupper WHERE art = 'VG' AND kodenr = $1 AND fiscal_year = $2",
			array((string)$item['gruppe'], self::$regnaar)
		);
		foreach (array(self::$regnaar => '', $this->otherYear => 'on') as $year => $vatFree) {
			$row = self::one(
				"INSERT INTO grupper (beskrivelse, art, kodenr, box1, box2, box3, box4, box7, box8, fiscal_year)
				 VALUES ('Momsskift', 'VG', $1, $2, $3, $4, $5, $6, $7, $8) RETURNING id",
				array((string)self::GROUP, $template['box1'], $template['box2'], $template['box3'], (string)$salesAccount, $vatFree, $template['box8'], $year)
			);
			$this->added[] = (int)$row['id'];
		}
		self::rows('UPDATE varer SET gruppe = $1 WHERE id = $2', array(self::GROUP, $this->itemId));

		self::rows("DELETE FROM settings WHERE var_name = 'vatOnItemCard' AND var_grp = 'items'");
		self::rows("INSERT INTO settings (var_name, var_grp, var_value) VALUES ('vatOnItemCard', 'items', 'on')");
	}

	protected function tearDown(): void
	{
		self::rows("DELETE FROM settings WHERE var_name = 'vatOnItemCard' AND var_grp = 'items'");
		self::rows('DELETE FROM varer WHERE id = $1', array($this->itemId));
		foreach ($this->added as $id) {
			self::rows('DELETE FROM grupper WHERE id = $1', array($id));
		}
		$this->added = array();
	}

	/** @return array<string, string> the card's form fields, as the browser would post them back */
	private function openCard(): array
	{
		$open = self::runChild('run_product_card_page.php', array(CharacterizationEnv::sessionId(), 'id=' . $this->itemId));
		$this->assertNoNewDiagnostics($open['stderr']);
		return PageForm::fields($open['stdout'], 'varekort');
	}

	/** @param array<string, string> $fields */
	private function save(array $fields): void
	{
		$fields['saveItem'] = 'Gem';
		$saved = self::runChild(
			'run_product_card_page.php',
			array(CharacterizationEnv::sessionId(), 'id=' . $this->itemId, http_build_query($fields))
		);
		$this->assertNoNewDiagnostics($saved['stderr']);
	}

	/** No fatal error, and no warning from the VAT lookup (the legacy page has other, older warnings). */
	private function assertNoNewDiagnostics(string $stderr): void
	{
		$this->assertDoesNotMatchRegularExpression('/Fatal error|TypeError|itemVat\.php/', $stderr, 'no PHP error from the VAT lookup');
	}

	/** Runs $step with the session switched to $year, as Regnskabsår in another tab does, and switches back. */
	private function inYear(int $year, callable $step): void
	{
		$master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
		$session = array(CharacterizationEnv::sessionId(), CharacterizationEnv::testDb());
		$before = CharacterizationEnv::one($master, 'SELECT regnskabsaar FROM online WHERE session_id = $1 AND db = $2', $session)['regnskabsaar'];
		CharacterizationEnv::rows($master, 'UPDATE online SET regnskabsaar = $1 WHERE session_id = $2 AND db = $3', array_merge(array((string)$year), $session));
		try {
			$step();
		} finally {
			CharacterizationEnv::rows($master, 'UPDATE online SET regnskabsaar = $1 WHERE session_id = $2 AND db = $3', array_merge(array($before), $session));
			pg_close($master);
		}
	}

	private static function amount(string $shown): float
	{
		return (float)str_replace(',', '.', str_replace('.', '', $shown));
	}

	private function storedPrice(): float
	{
		return round((float)self::one('SELECT salgspris FROM varer WHERE id = $1', array($this->itemId))['salgspris'], 2);
	}

	public function testGemAfterAYearSwitchInAnotherTabStoresThePriceUnchanged(): void
	{
		$fields = $this->openCard();
		$this->assertSame(125.0, self::amount($fields['salgspris']), 'the card shows Salgspris with the 25 % of the year it is opened in');
		$this->assertSame((string)self::$regnaar, $fields['vatYear'] ?? null, 'the form carries the year it showed its prices in');

		// A sentinel, so a save that writes nothing leaves 99 and fails below.
		self::rows('UPDATE varer SET salgspris = 99 WHERE id = $1', array($this->itemId));
		// Before the fix Gem took the VAT out with the rate of the year now in use (VAT-free), so it stored 125.
		$this->inYear($this->otherYear, fn() => $this->save($fields));
		$this->assertSame(100.0, $this->storedPrice(), 'Gem without an edit stores the price the card was opened with');
	}

	public function testAPriceTypedWithVatIsStoredWithoutIt(): void
	{
		$fields = $this->openCard();
		$fields['salgspris'] = '250,00';
		$this->save($fields);
		$this->assertSame(200.0, $this->storedPrice());
	}

	public function testTheCardOpenedInTheOtherYearShowsAndSavesWithoutVat(): void
	{
		$this->inYear($this->otherYear, function (): void {
			$fields = $this->openCard();
			$this->assertSame(100.0, self::amount($fields['salgspris']), 'the group is VAT-free in that year');
			$this->assertSame((string)$this->otherYear, $fields['vatYear'] ?? null);
			$fields['salgspris'] = '150,00';
			$this->save($fields);
		});
		$this->assertSame(150.0, $this->storedPrice());
	}
}
