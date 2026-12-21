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
// a status does not clear it; a status can be added (also with an apostrophe), selected and renamed; with more than one
// DebInfo row (two cards opened at once in a new company) an added status is on every row, so the card shows it whichever
// row it reads; two users adding a status at the same time get one id each.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261220 CL/MMR SST-1209 Created.
//                 Codex round 1: a card opened before another card added a status keeps that status; add, select and rename are pinned.
//                 Codex round 2: both save orders, an old form after another writer's status, exact id/name pairs.
//                 Codex round 3: no status is saved when the status row has gone; two adds waiting on the row get one id each.
// 20261221 CL/MMR SST-1209 Review (PR #1561): with two DebInfo rows an added status is written to both.
//                 Codex round 5: rows that differ are merged, in both row orders; a status only on the higher row can be renamed; an id with two names writes nothing and says so.
//                 Codex round 6: an id repeated within one row is merged the same way (blank name filled, exact repeat kept once, two names refused).
//                 The two cards adding at the same time are two users saving two existing customers, so only the row lock makes one wait for the other (a new customer's save already waits on the customer-number lock, and one session's requests on the session file).

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/PageForm.php';

final class DebitorkortFirstSaveTest extends CharacterizationTestCase
{
	private const PAGE = 'debitor/debitorkort.php';

	/** @var list<array<string, mixed>> the DebInfo rows the class tenant had before a test */
	private array $debInfo = array();
	/** @var list<string> firmanavn of the customers a test made */
	private array $names = array();
	/** @var bool whether a test seeded a second user's session */
	private bool $sessionB = false;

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
		if ($this->sessionB) {
			$master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
			CharacterizationEnv::rows($master, 'DELETE FROM online WHERE session_id = $1', array(self::sessionB()));
			pg_close($master);
			$this->sessionB = false;
		}
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");
		foreach ($this->debInfo as $row) {
			self::rows(
				'INSERT INTO grupper (beskrivelse, art, box1, box2, box3, box4) VALUES ($1, $2, $3, $4, $5, $6)',
				array($row['beskrivelse'], $row['art'], $row['box1'], $row['box2'], $row['box3'], $row['box4'])
			);
		}
	}

	/** @return array{html:string, alerts:list<string>, warnings:list<string>, posted:list<string>} */
	private function request(string $query, string $body, ?string $session = null): array
	{
		return $this->runChildJson('run_account_card_page.php', array(self::PAGE, $query, $body, $session ?? CharacterizationEnv::sessionId()));
	}

	/** A second user's session, B's: two requests of one session would wait for each other at session_start(). */
	private function secondSession(): string
	{
		$master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
		try {
			CharacterizationEnv::rows($master, 'DELETE FROM online WHERE session_id = $1', array(self::sessionB()));
			CharacterizationEnv::rows(
				$master,
				'INSERT INTO online (session_id, brugernavn, db, dbuser, rettigheder, regnskabsaar, logtime, revisor, language_id)
				 SELECT $1, brugernavn, db, dbuser, rettigheder, regnskabsaar, $2, revisor, language_id FROM online WHERE session_id = $3',
				array(self::sessionB(), (string) time(), CharacterizationEnv::sessionId())
			);
			$this->sessionB = true;
		} finally {
			pg_close($master);
		}
		return self::sessionB();
	}

	private static function sessionB(): string
	{
		return md5(CharacterizationEnv::sessionId() . ':SST-1209:B');
	}

	/**
	 * The fields of an empty card, as a browser would post them.
	 *
	 * @return array<string, string>
	 */
	private function openEmptyCard(?string $session = null, string $query = ''): array
	{
		return PageForm::fields($this->request($query, '', $session)['html'], 'debitorkort');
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

	/**
	 * Replaces the DebInfo rows with these, made in this order (so with rising ids).
	 *
	 * @param list<array{0: string, 1: string}> $rows box3, box4 per row
	 */
	private static function withStatusRows(array $rows): void
	{
		self::rows("DELETE FROM grupper WHERE art = 'DebInfo'");
		foreach ($rows as [$ids, $names]) {
			self::rows("INSERT INTO grupper (beskrivelse, art, box3, box4) VALUES ('Div DebitorInfo', 'DebInfo', $1, $2)", array($ids, $names));
		}
	}

	/** @return list<array{box3: ?string, box4: ?string}> every DebInfo row, in id order */
	private static function statusRows(): array
	{
		return self::rows("SELECT box3, box4 FROM grupper WHERE art = 'DebInfo' ORDER BY id");
	}

	/**
	 * The statuses a newly opened card offers, id => name, from its hidden status fields.
	 *
	 * @return array<string, string>
	 */
	private function cardStatuses(): array
	{
		$fields = $this->openEmptyCard();
		$statuses = array();
		for ($x = 0; isset($fields["status_id[$x]"]); $x++) {
			if ($fields["status_id[$x]"] !== '') {
				$statuses[$fields["status_id[$x]"]] = $fields["status_beskrivelse[$x]"] ?? '';
			}
		}
		return $statuses;
	}

	/** An existing customer with this status; deleted in tearDown. @return string its firmanavn */
	private function customerWithStatus(string $status): string
	{
		$name = 'Eksisterende SST ' . bin2hex(random_bytes(3));
		$this->names[] = $name;
		$id = self::$fx->debtor(array('firmanavn' => $name))['id'];
		self::rows('UPDATE adresser SET status = $1 WHERE id = $2', array($status, $id));
		return $name;
	}

	/**
	 * Adds VIP on a company whose DebInfo rows are $rows and an existing customer has status 1; every row then holds
	 * $box3/$box4, the new customer gets $newId and the existing customer keeps 1 with its name.
	 *
	 * @param list<array{0: string, 1: string}> $rows
	 */
	private function assertAddKeepsEveryRowsStatuses(array $rows, string $box3, string $box4, string $newId): void
	{
		self::withStatusRows($rows);
		$existing = $this->customerWithStatus('1');

		$saved = $this->createCustomer('Flettet status SST', null, array('ny_status' => 'VIP'));

		$this->assertSame(array(), preg_grep('/Statussen/', $saved['alerts']), 'no status message');
		$expected = array_fill(0, count($rows), array('box3' => $box3, 'box4' => $box4));
		$this->assertSame($expected, self::statusRows(), 'every row holds the statuses of all rows and the new one');
		$this->assertSame($newId, self::customerStatus($saved['name']), 'the new customer gets the next free id');
		$this->assertSame('1', self::customerStatus($existing), 'the existing customer keeps its status id');
		$this->assertSame(
			array_combine(explode("\t", $box3), explode("\t", $box4)),
			$this->cardStatuses(),
			'a card opened afterwards offers them all'
		);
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

	public function test_an_added_status_is_on_every_status_row(): void
	{
		// two cards opened at the same time in a new company can each make a DebInfo row
		self::withStatuses('', '');
		self::rows("INSERT INTO grupper (beskrivelse, art, box3, box4) VALUES ('Div DebitorInfo', 'DebInfo', '', '')");

		$saved = $this->createCustomer('To statusrækker SST', null, array('ny_status' => 'VIP'));

		$this->assertSame(
			array(array('box3' => '1', 'box4' => 'VIP'), array('box3' => '1', 'box4' => 'VIP')),
			self::rows("SELECT box3, box4 FROM grupper WHERE art = 'DebInfo' ORDER BY id"),
			'both status rows have the new status'
		);
		$this->assertSame('1', self::customerStatus($saved['name']), 'and the customer has it');
		$this->assertSame(2, (int) self::one("SELECT count(*) AS n FROM grupper WHERE art = 'DebInfo'")['n'], 'the save makes no row of its own');

		$next = $this->createCustomer('To statusrækker igen SST', null, array('ny_status' => 'Guld'));

		$this->assertSame(
			array(array('box3' => "1\t2", 'box4' => "VIP\tGuld"), array('box3' => "1\t2", 'box4' => "VIP\tGuld")),
			self::rows("SELECT box3, box4 FROM grupper WHERE art = 'DebInfo' ORDER BY id"),
			'the next status gets the next id on both rows'
		);
		$this->assertSame('2', self::customerStatus($next['name']));
	}

	public function test_an_added_status_keeps_the_statuses_of_a_lower_row(): void
	{
		$this->assertAddKeepsEveryRowsStatuses(array(array('1', 'Aktiv'), array('', '')), "1\t2", "Aktiv\tVIP", '2');
	}

	public function test_an_added_status_keeps_the_statuses_of_a_higher_row(): void
	{
		$this->assertAddKeepsEveryRowsStatuses(array(array('', ''), array('1', 'Aktiv')), "1\t2", "Aktiv\tVIP", '2');
	}

	public function test_an_added_status_keeps_the_statuses_of_both_rows(): void
	{
		$this->assertAddKeepsEveryRowsStatuses(array(array('1', 'Aktiv'), array("1\t2", "Aktiv\tPassiv")), "1\t2\t3", "Aktiv\tPassiv\tVIP", '3');
	}

	public function test_a_status_only_on_the_higher_row_can_be_renamed(): void
	{
		self::withStatusRows(array(array('', ''), array("1\t2", "Aktiv\tPassiv")));

		$saved = $this->createCustomer('Omdøbt højere række SST', null, array('rename_status' => '2', 'ny_status' => "Pas'siv"));

		$this->assertSame(array(), preg_grep('/Statussen/', $saved['alerts']), 'no status message');
		$this->assertSame(
			array(array('box3' => "1\t2", 'box4' => "Aktiv\tPas'siv"), array('box3' => "1\t2", 'box4' => "Aktiv\tPas'siv")),
			self::statusRows()
		);
	}

	/**
	 * With these DebInfo rows (one id with two names) neither an add nor a rename writes anything: the rows stay as
	 * they were, the card says why, the new customer gets no status and an existing customer keeps its own.
	 *
	 * @param list<array{0: string, 1: string}> $rows
	 */
	private function assertTwoNamesAreNotGuessed(array $rows): void
	{
		self::withStatusRows($rows);
		$before = self::statusRows();
		$existing = $this->customerWithStatus('1');
		$message = 'Statussen er ikke gemt, fordi en af firmaets statusser er gemt med to forskellige navne. Kontakt support.';

		$saved = $this->createCustomer('Navnekonflikt SST', null, array('ny_status' => 'VIP'));

		$this->assertSame($before, self::statusRows(), 'the rows are left as they were');
		$this->assertContains($message, $saved['alerts'], 'the user is told');
		$this->assertContains(self::customerStatus($saved['name']), array('', '0'), 'the new customer gets no status');
		$this->assertSame('1', self::customerStatus($existing), 'the existing customer keeps its status');

		$renamed = $this->createCustomer('Navnekonflikt omdøb SST', null, array('rename_status' => '1', 'ny_status' => 'Ny'));

		$this->assertContains($message, $renamed['alerts'], 'a rename is refused too');
		$this->assertSame($before, self::statusRows());
	}

	public function test_a_status_with_two_names_on_two_rows_is_not_guessed(): void
	{
		$this->assertTwoNamesAreNotGuessed(array(array('1', 'Andet'), array('1', 'Aktiv')));
	}

	public function test_a_status_with_two_names_in_one_row_is_not_guessed(): void
	{
		$this->assertTwoNamesAreNotGuessed(array(array("1\t1", "Aktiv\tAndet")));
	}

	public function test_a_status_with_two_names_in_the_second_row_is_not_guessed(): void
	{
		$this->assertTwoNamesAreNotGuessed(array(array('1', 'Aktiv'), array("1\t1", "Aktiv\tAndet")));
	}

	public function test_a_repeated_status_with_a_blank_name_keeps_its_name(): void
	{
		$this->assertAddKeepsEveryRowsStatuses(array(array("1\t1", "\tAktiv")), "1\t2", "Aktiv\tVIP", '2');
	}

	public function test_a_repeated_status_with_its_name_first_keeps_it(): void
	{
		$this->assertAddKeepsEveryRowsStatuses(array(array("1\t1", "Aktiv\t")), "1\t2", "Aktiv\tVIP", '2');
	}

	public function test_an_exactly_repeated_status_is_kept_once(): void
	{
		$this->assertAddKeepsEveryRowsStatuses(array(array("1\t1", "Aktiv\tAktiv")), "1\t2", "Aktiv\tVIP", '2');
	}

	public function test_two_cards_adding_a_status_at_the_same_time_get_one_each(): void
	{
		self::withStatuses('', '');
		// Two users each save an existing customer: a new customer's save would already wait on the customer-number
		// lock, and two requests of one session on the session file, so here only the status row lock can order them.
		$nameA = 'Samtidig A SST ' . bin2hex(random_bytes(3));
		$nameB = 'Samtidig B SST ' . bin2hex(random_bytes(3));
		$this->names[] = $nameA;
		$this->names[] = $nameB;
		$idA = self::$fx->debtor(array('firmanavn' => $nameA))['id'];
		$idB = self::$fx->debtor(array('firmanavn' => $nameB))['id'];
		// as the card stores them (opening a customer without a type sets it, and that would make the opened card stale)
		self::rows("UPDATE adresser SET kontotype = 'erhverv' WHERE id IN ($1, $2)", array($idA, $idB));
		$sessionB = $this->secondSession();
		$cardA = $this->openEmptyCard(null, "id=$idA");
		$cardB = $this->openEmptyCard($sessionB, "id=$idB");
		$this->assertSame($nameA, $cardA['firmanavn'] ?? null, "A's card is open");
		$this->assertSame($nameB, $cardB['firmanavn'] ?? null, "B's card is open");

		// Another connection holds the status row while both saves start, so both wait for it
		$lock = CharacterizationEnv::connect(CharacterizationEnv::testDb());
		pg_query($lock, 'BEGIN');
		pg_query($lock, "SELECT id FROM grupper WHERE art = 'DebInfo' FOR UPDATE");
		$runs = array();
		$cards = array(
			array($cardA, $idA, 'Alpha', CharacterizationEnv::sessionId()),
			array($cardB, $idB, 'Beta', $sessionB),
		);
		foreach ($cards as [$fields, $id, $status, $session]) {
			$fields['submit'] = 'Gem/opdatér';
			$fields['ny_status'] = $status;
			$runs[] = $this->startRequest("id=$id", http_build_query($fields), $session);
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
	private function startRequest(string $query, string $body, string $session): array
	{
		$runner = CharacterizationEnv::repoRoot() . '/tests/characterization/support/run_account_card_page.php';
		$proc = proc_open(
			array(PHP_BINARY, $runner, self::PAGE, $query, $body, $session),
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
