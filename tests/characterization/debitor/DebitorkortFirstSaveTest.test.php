<?php
// tests/characterization/debitor/DebitorkortFirstSaveTest.test.php
//
// The first customer card saved in a new company (debitor/debitorkort.php).
//
// The card keeps its customer statuses in grupper art 'DebInfo'. A new company has no such row: the first card that
// is opened creates it, draws no status fields, and Gem then stopped with «count(): Argument #1 ($value) must be of
// type Countable|array, null given» (status_id was not posted), so the customer was not created.
//
// Pins: with no DebInfo row a new customer is saved from the card without a PHP error or a warning about the status
// fields and gets an account number; a company that has statuses keeps them; a card opened before another card added
// a status does not clear it; a status can be added (also with an apostrophe), selected and renamed.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261220 CL/MMR SST-1209 Created.
//                 Codex round 1: a card opened before another card added a status keeps that status; add, select and rename are pinned.
//                 Codex round 2: both save orders, an old form after another writer's status, exact id/name pairs.
//                 Codex round 3: no status is saved when the status row has gone; two adds waiting on the row get one id each.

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
	 * The fields of an empty card, as a browser would post them.
	 *
	 * @return array<string, string>
	 */
	private function openEmptyCard(): array
	{
		return PageForm::fields($this->request('', '')['html'], 'debitorkort');
	}

	/**
	 * Fills in a new customer's name on a card's fields and saves it with Gem/opdatér (the card gives the account
	 * number).
	 *
	 * @param array<string, string>|null $fields an opened card's fields, or NULL to open an empty card now
	 * @param array<string, string> $extra other fields to post, e.g. ny_status
	 * @return array{html:string, alerts:list<string>, warnings:list<string>, posted:list<string>, name:string, kontonr:string}
	 */
	private function createCustomer(string $name, ?array $fields = null, array $extra = array()): array
	{
		$name .= ' ' . bin2hex(random_bytes(3));
		$this->names[] = $name;
		$fields = $fields ?? $this->openEmptyCard();
		$fields['firmanavn'] = $name;
		$fields['submit'] = 'Gem/opdatér';
		$saved = $this->request('', http_build_query(array_merge($fields, $extra)));
		$this->assertDoesNotMatchRegularExpression('/Fatal error|TypeError|count\(\)/', $saved['html'] . implode("\n", $saved['warnings']), 'Gem runs without a PHP error');
		$this->assertSame(array(), preg_grep('/status_id|status_beskrivelse|rename_status|ny_status/', $saved['warnings']), 'no warning about the status fields');
		$row = self::one("SELECT kontonr FROM adresser WHERE firmanavn = $1 AND art = 'D'", array($name));
		$this->assertNotNull($row, 'the customer is created');
		$this->assertNotSame('', trim((string) $row['kontonr']), 'with an account number');
		return $saved + array('name' => $name, 'kontonr' => (string) $row['kontonr']);
	}

	/** @return array{box3: ?string, box4: ?string} the stored status ids and names */
	private static function statuses(): array
	{
		$row = self::one("SELECT box3, box4 FROM grupper WHERE art = 'DebInfo'");
		return array('box3' => $row['box3'] ?? null, 'box4' => $row['box4'] ?? null);
	}

	private static function customerStatus(string $name): string
	{
		return (string) self::one("SELECT status FROM adresser WHERE firmanavn = $1 AND art = 'D'", array($name))['status'];
	}

	private static function withStatuses(string $ids, string $names): void
	{
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");
		self::rows("INSERT INTO grupper (beskrivelse, art, box3, box4) VALUES ('Div DebitorInfo', 'DebInfo', $1, $2)", array($ids, $names));
	}

	public function test_the_first_customer_in_a_company_without_statuses_is_saved(): void
	{
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");

		$this->createCustomer('Første kunde SST');
	}

	public function test_a_company_with_statuses_keeps_them(): void
	{
		self::withStatuses("1\t2", "Aktiv\tPassiv");

		$this->createCustomer('Kunde med status SST');

		$this->assertSame(array('box3' => "1\t2", 'box4' => "Aktiv\tPassiv"), self::statuses(), 'the statuses are kept');
	}

	public function test_a_card_opened_before_another_added_a_status_keeps_that_status(): void
	{
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");
		$cardA = $this->openEmptyCard(); // makes the DebInfo row; A draws no status fields
		$cardB = $this->openEmptyCard(); // B draws the (empty) status list
		$b = $this->createCustomer('Kunde B SST', $cardB, array('ny_status' => 'TestNy'));
		$this->assertSame(array('box3' => '1', 'box4' => 'TestNy'), self::statuses(), 'B added exactly one status');
		$this->assertSame('1', self::customerStatus($b['name']));

		$this->createCustomer('Kunde A SST', $cardA);

		$this->assertSame(array('box3' => '1', 'box4' => 'TestNy'), self::statuses(), 'saving A leaves the statuses as B left them');
	}

	public function test_a_card_saved_after_the_first_card_added_a_status_keeps_that_status(): void
	{
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");
		$cardA = $this->openEmptyCard();
		$cardB = $this->openEmptyCard();
		$a = $this->createCustomer('Kunde A SST', $cardA, array('ny_status' => 'TestNy'));
		$this->assertSame(array('box3' => '1', 'box4' => 'TestNy'), self::statuses(), 'A, the first card, added the status');

		$this->createCustomer('Kunde B SST', $cardB);

		$this->assertSame(array('box3' => '1', 'box4' => 'TestNy'), self::statuses(), "B's ordinary Gem leaves it");
		$this->assertSame('1', self::customerStatus($a['name']), "A's status still exists");
	}

	public function test_an_old_form_keeps_a_status_added_and_given_to_a_customer_since(): void
	{
		self::withStatuses('1', "Test's");
		$card = $this->openEmptyCard();
		// another writer adds Passiv and gives it to a customer after the card was opened
		self::rows("UPDATE grupper SET box3 = $1, box4 = $2 WHERE art = 'DebInfo'", array("1\t2", "Test's\tPassiv"));
		$other = self::$fx->debtor();
		self::rows("UPDATE adresser SET status = '2' WHERE id = $1", array($other['id']));

		$this->createCustomer('Gammel formular SST', $card);

		$this->assertSame(array('box3' => "1\t2", 'box4' => "Test's\tPassiv"), self::statuses(), 'the old form writes no statuses');
		self::rows('DELETE FROM adresser WHERE id = $1', array($other['id']));
	}

	public function test_the_first_card_can_add_a_status(): void
	{
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");

		$saved = $this->createCustomer('Ny status SST', null, array('ny_status' => "Kunde's egen"));

		$this->assertSame(array('box3' => '1', 'box4' => "Kunde's egen"), self::statuses(), 'the new status is stored once, with its apostrophe');
		$this->assertSame('1', self::customerStatus($saved['name']), 'and given to the customer');
	}

	public function test_a_second_status_gets_the_next_id(): void
	{
		self::withStatuses("1\t2", "Aktiv\tPassiv");

		$saved = $this->createCustomer('Tredje status SST', null, array('ny_status' => 'Ny'));

		$this->assertSame(array('box3' => "1\t2\t3", 'box4' => "Aktiv\tPassiv\tNy"), self::statuses());
		$this->assertSame('3', self::customerStatus($saved['name']));
	}

	public function test_a_status_can_be_selected(): void
	{
		self::withStatuses("1\t2", "Aktiv\tPassiv");

		$saved = $this->createCustomer('Valgt status SST', null, array('status' => '2'));

		$this->assertSame('2', self::customerStatus($saved['name']));
		$this->assertSame(array('box3' => "1\t2", 'box4' => "Aktiv\tPassiv"), self::statuses());
	}

	public function test_a_status_can_be_renamed(): void
	{
		self::withStatuses("1\t2", "Aktiv\tPassiv");

		$this->createCustomer('Omdøbt status SST', null, array('rename_status' => '2', 'ny_status' => "Pas'siv"));

		$this->assertSame(array('box3' => "1\t2", 'box4' => "Aktiv\tPas'siv"), self::statuses());
	}

	public function test_a_status_is_not_saved_when_the_status_row_has_gone(): void
	{
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");
		$card = $this->openEmptyCard(); // makes the DebInfo row
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");

		$saved = $this->createCustomer('Uden statusliste SST', $card, array('ny_status' => 'Alpha'));

		$this->assertSame(0, (int) self::one("SELECT count(*) AS n FROM grupper WHERE art = 'DebInfo'")['n'], 'the save makes no status row of its own');
		$this->assertContains('Statussen er ikke gemt, fordi listen over statusser ikke kunne findes. Åbn kortet igen, og prøv igen.', $saved['alerts'], 'the user is asked to open the card again');
		$this->assertContains(self::customerStatus($saved['name']), array('', '0'), 'the customer gets no status');
	}

	public function test_two_cards_adding_a_status_at_the_same_time_get_one_each(): void
	{
		self::withStatuses('', '');
		$cardA = $this->openEmptyCard();
		$cardB = $this->openEmptyCard();
		$nameA = 'Samtidig A SST ' . bin2hex(random_bytes(3));
		$nameB = 'Samtidig B SST ' . bin2hex(random_bytes(3));
		$this->names[] = $nameA;
		$this->names[] = $nameB;

		// Another connection holds the status row while both saves start, so both wait for it
		$lock = CharacterizationEnv::connect(CharacterizationEnv::testDb());
		pg_query($lock, 'BEGIN');
		pg_query($lock, "SELECT id FROM grupper WHERE art = 'DebInfo' FOR UPDATE");
		$runs = array();
		foreach (array(array($cardA, $nameA, 'Alpha'), array($cardB, $nameB, 'Beta')) as [$fields, $name, $status]) {
			$fields['firmanavn'] = $name;
			$fields['submit'] = 'Gem/opdatér';
			$fields['ny_status'] = $status;
			$runs[] = $this->startRequest(http_build_query($fields));
		}
		usleep(1500000);
		pg_query($lock, 'COMMIT');
		pg_close($lock);
		foreach ($runs as $run) {
			$this->assertSame(0, $this->finishRequest($run), 'each save finishes');
		}

		$this->assertSame(1, (int) self::one("SELECT count(*) AS n FROM grupper WHERE art = 'DebInfo'")['n'], 'still one status row');
		$pairs = array_combine(explode("\t", (string) self::statuses()['box3']), explode("\t", (string) self::statuses()['box4']));
		ksort($pairs);
		$this->assertSame(array(1, 2), array_keys($pairs), 'two different ids');
		$this->assertEqualsCanonicalizing(array('Alpha', 'Beta'), array_values($pairs), 'both names kept');
		$this->assertSame('Alpha', $pairs[(int) self::customerStatus($nameA)], "A's status is Alpha");
		$this->assertSame('Beta', $pairs[(int) self::customerStatus($nameB)], "B's status is Beta");
	}

	/** @return array{proc: resource, pipes: array<int, resource>} a POST of the card started in its own process */
	private function startRequest(string $body): array
	{
		$runner = CharacterizationEnv::repoRoot() . '/tests/characterization/support/run_account_card_page.php';
		$proc = proc_open(
			array(PHP_BINARY, $runner, self::PAGE, '', $body, CharacterizationEnv::sessionId()),
			array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
			$pipes
		);
		$this->assertIsResource($proc);
		return array('proc' => $proc, 'pipes' => $pipes);
	}

	/** @param array{proc: resource, pipes: array<int, resource>} $run @return int the exit code */
	private function finishRequest(array $run): int
	{
		$stdout = stream_get_contents($run['pipes'][1]);
		$stderr = stream_get_contents($run['pipes'][2]);
		fclose($run['pipes'][1]);
		fclose($run['pipes'][2]);
		$exit = proc_close($run['proc']);
		$this->assertDoesNotMatchRegularExpression('/Fatal error|TypeError/', $stdout . $stderr);
		return $exit;
	}
}
