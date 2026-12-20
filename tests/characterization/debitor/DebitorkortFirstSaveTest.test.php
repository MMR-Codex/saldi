<?php
// tests/characterization/debitor/DebitorkortFirstSaveTest.test.php
//
// The first customer card saved in a new company (debitor/debitorkort.php).
//
// The card keeps its customer statuses in grupper art 'DebInfo'. A new company has no such row: the first card that
// is opened creates it, draws no status fields, and Gem then stopped with «count(): Argument #1 ($value) must be of
// type Countable|array, null given» (status_id was not posted), so the customer was not created.
//
// Pins: with no DebInfo row a new customer is saved from the card without a PHP error, and a company that has
// statuses still keeps them when a card is saved.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261220 CL/MMR SST-1209 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class DebitorkortFirstSaveTest extends CharacterizationTestCase
{
	private const PAGE = 'debitor/debitorkort.php';

	/** @var list<array<string, mixed>> the DebInfo rows the class tenant had before a test */
	private array $debInfo = array();
	/** @var list<string> firmanavn of the customers a test made */
	private array $names = array();

	protected function setUp(): void
	{
		$this->debInfo = self::rows("SELECT beskrivelse, art, box1, box2, box3, box4 FROM grupper WHERE art = 'DebInfo'");
	}

	protected function tearDown(): void
	{
		foreach ($this->names as $name) {
			self::rows("DELETE FROM adresser WHERE firmanavn = $1 AND art = 'D'", array($name));
		}
		$this->names = array();
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");
		foreach ($this->debInfo as $row) {
			self::rows(
				'INSERT INTO grupper (beskrivelse, art, box1, box2, box3, box4) VALUES ($1, $2, $3, $4, $5, $6)',
				array($row['beskrivelse'], $row['art'], $row['box1'], $row['box2'], $row['box3'], $row['box4'])
			);
		}
	}

	/** @return array{html:string, alerts:list<string>, warnings:list<string>, posted:list<string>} */
	private function request(string $query, string $body): array
	{
		return $this->runChildJson('run_account_card_page.php', array(self::PAGE, $query, $body, CharacterizationEnv::sessionId()));
	}

	/**
	 * Opens an empty card, fills in a new customer's name and saves it with Gem/opdatér (the card gives the account number).
	 *
	 * @return array{html:string, alerts:list<string>, warnings:list<string>, posted:list<string>}
	 */
	private function createCustomer(string $name): array
	{
		$name .= ' ' . bin2hex(random_bytes(3));
		$this->names[] = $name;
		$card = $this->request('', '');
		$fields = PageForm::fields($card['html'], 'debitorkort');
		$fields['firmanavn'] = $name;
		$fields['submit'] = 'Gem/opdatér';
		$saved = $this->request('', http_build_query($fields));
		$this->assertDoesNotMatchRegularExpression('/Fatal error|TypeError|count\(\)/', $saved['html'] . implode("\n", $saved['warnings']), 'Gem runs without a PHP error');
		return $saved + array('name' => $name);
	}

	public function test_the_first_customer_in_a_company_without_statuses_is_saved(): void
	{
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");

		$saved = $this->createCustomer('Første kunde SST');

		$this->assertNotNull(
			self::one("SELECT id FROM adresser WHERE firmanavn = $1 AND art = 'D'", array($saved['name'])),
			'the customer is created'
		);
	}

	public function test_a_company_with_statuses_keeps_them(): void
	{
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");
		self::rows("INSERT INTO grupper (beskrivelse, art, box3, box4) VALUES ('Div DebitorInfo', 'DebInfo', $1, $2)", array("1\t2", "Aktiv\tPassiv"));

		$saved = $this->createCustomer('Kunde med status SST');

		$this->assertNotNull(self::one("SELECT id FROM adresser WHERE firmanavn = $1 AND art = 'D'", array($saved['name'])), 'the customer is created');
		$row = self::one("SELECT box3, box4 FROM grupper WHERE art = 'DebInfo'");
		$this->assertSame("1\t2", $row['box3'], 'the status ids are kept');
		$this->assertSame("Aktiv\tPassiv", $row['box4'], 'the status names are kept');
	}
}
