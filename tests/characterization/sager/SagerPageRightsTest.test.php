<?php
// tests/characterization/sager/SagerPageRightsTest.test.php
//
// SST-945: a Montør (a Stillads user group with only the Login right, 10000000) sees only Løn in the top bar, but the
// pages behind the other tabs did not check the rights themselves. Typing the address opened the Dagbog with every
// note, the whole customer list, every employee with name and address, the user groups' rights editor, the planning
// chart and the offer templates, and template_list.php?delete=<id> deleted a template on a plain GET.
//
// Pins: each page opens for the rights the menus link to it with, and refuses everybody else with HTTP 403 and the
// standard no-access text, without its content. A template is deleted only by a POST with the session's token from
// a user with the case right. The pages run in a child process (support/run_sager_page.php) against the class's own
// tenant, as the test session's user with a Sager user group (support/SagerRightsFixture.php); skips cleanly when the
// database stack is not reachable.
//
// History:
// 20261223 CL/MMR SST-945 Created.
//                 Codex round 1: a delete posted without a case id returns to the list without a warning, and the template pages raise no warning at all.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';
require_once __DIR__ . '/../support/SagerRightsFixture.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class SagerPageRightsTest extends CharacterizationTestCase
{
	/** Login only: the Montør group from the ticket. */
	private const MONTOR = '10000000';
	private const CASES = '10100000';
	private const EMPLOYEES = '10010000';
	private const CUSTOMERS = '10001000';
	private const NOTES = '10000100';
	private const REFUSED = 'Du har ikke adgang til denne funktion';

	private static ?SagerRightsFixture $rights = null;
	/** @var array<string, list<int>> rows this class created, per table. */
	private static array $created = array('noter' => array(), 'adresser' => array(), 'ansatte' => array(), 'sagstekster' => array());
	private static int $template = 0;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		CharacterizationEnv::resyncSequences(self::$tenant);
		self::$rights = new SagerRightsFixture(self::$tenant, self::MONTOR);
		$note = self::one("INSERT INTO noter (notat, beskrivelse, hvem, assign_to, assign_id, status) VALUES ('Tekst', 'Notat SST945', 'kollega', 'sager', 0, 1) RETURNING id");
		self::$created['noter'][] = (int)$note['id'];
		$customer = self::one("INSERT INTO adresser (firmanavn, art, kontonr) VALUES ('Kunde SST945', 'D', 'sst945d') RETURNING id");
		self::$created['adresser'][] = (int)$customer['id'];
		$own = self::one("SELECT id FROM adresser WHERE art = 'S' ORDER BY id LIMIT 1");
		if ($own === null) {
			$own = self::one("INSERT INTO adresser (firmanavn, art, kontonr) VALUES ('Egen virksomhed', 'S', 'sst945s') RETURNING id");
			self::$created['adresser'][] = (int)$own['id'];
		}
		$employee = self::one("INSERT INTO ansatte (konto_id, navn, lukket, slutdate) VALUES ($1, 'Medarbejder SST945', '', '9999-12-31') RETURNING id", array((int)$own['id']));
		self::$created['ansatte'][] = (int)$employee['id'];
		self::$template = self::newTemplate();
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$tenant) && self::$tenant) {
			if (self::$rights !== null) {
				self::$rights->remove();
			}
			foreach (self::$created as $table => $ids) {
				foreach ($ids as $id) {
					self::rows("DELETE FROM $table WHERE id = $1", array($id));
				}
			}
		}
		self::$rights = null;
		self::$created = array('noter' => array(), 'adresser' => array(), 'ansatte' => array(), 'sagstekster' => array());
		parent::tearDownAfterClass();
	}

	private static function newTemplate(): int
	{
		$row = self::one("INSERT INTO sagstekster (beskrivelse, tekst) VALUES ('Skabelon SST945', 'Skabelontekst') RETURNING id");
		self::$created['sagstekster'][] = (int)$row['id'];
		return (int)$row['id'];
	}

	private static function templateExists(int $id): bool
	{
		return self::one('SELECT id FROM sagstekster WHERE id = $1', array($id)) !== null;
	}

	/**
	 * Open a page as the session user.
	 *
	 * @return array{status: int|false, html: string, warnings: list<string>}
	 */
	private function open(string $page, string $query, string $body = ''): array
	{
		$query = str_replace('{template}', (string)self::$template, $query);
		$result = $this->runChildJson('run_sager_page.php', array($query, CharacterizationEnv::sessionId(), $body, $page));
		$own = array_filter($result['warnings'], static fn(string $w): bool => str_contains($w, 'sagerPageAccess.php')
			|| str_contains($w, 'sager/template_list.php') || str_contains($w, 'sager/template_form.php'));
		$this->assertSame(array(), array_values($own), 'no warning from the rights check or the template pages');
		return $result;
	}

	private function assertRefused(array $result, string $marker, string $what): void
	{
		$this->assertSame(403, $result['status'], "$what: HTTP 403");
		$this->assertStringContainsString(self::REFUSED, $result['html'], "$what: the standard no-access text");
		$this->assertStringNotContainsString($marker, $result['html'], "$what: none of the page's content");
	}

	private function assertOpens(array $result, string $marker, string $what): void
	{
		$this->assertNotSame(403, $result['status'], "$what: not refused");
		$this->assertStringNotContainsString(self::REFUSED, $result['html'], "$what: no refusal");
		$this->assertStringContainsString($marker, $result['html'], "$what: the page's content is shown");
	}

	/**
	 * Each page, a text only its content shows, the rights that open it and rights that do not.
	 *
	 * @return array<string, array{string, string, string, list<string>, list<string>}>
	 */
	public static function pages(): array
	{
		return array(
			'Dagbog' => array('sager/notat.php', 'funktion=noteliste', 'Notat SST945', array(self::NOTES, self::CASES), array(self::CUSTOMERS, self::EMPLOYEES)),
			'Kunder' => array('sager/kunder.php', 'funktion=kundeliste', 'Kunde SST945', array(self::CUSTOMERS, self::CASES), array(self::NOTES, self::EMPLOYEES)),
			'Ansatte' => array('sager/ansatte.php', 'funktion=ansatliste', 'Medarbejder SST945', array(self::EMPLOYEES), array(self::CASES, self::CUSTOMERS, self::NOTES)),
			'Brugergrupper' => array('sager/ansatte.php', 'funktion=brugergrupper', 'Gruppe SST945', array(self::EMPLOYEES), array(self::CASES)),
			'Planlægning: sager' => array('sager/planlaeg_sager.php', '', 'ajax_planlaeg_sager.php', array(self::CASES), array(self::NOTES, self::CUSTOMERS, self::EMPLOYEES)),
			'Skabeloner' => array('sager/template_list.php', 'sag_id=0', 'Skabelon SST945', array(self::CASES), array(self::NOTES, self::CUSTOMERS, self::EMPLOYEES)),
			'Ret skabelon' => array('sager/template_form.php', 'edit={template}&sag_id=0', 'Skabelontekst', array(self::CASES), array(self::NOTES, self::CUSTOMERS, self::EMPLOYEES)),
		);
	}

	/**
	 * @param list<string> $opening
	 * @param list<string> $closed
	 */
	#[DataProvider('pages')]
	public function testAMontorIsRefused(string $page, string $query, string $marker, array $opening, array $closed): void
	{
		self::$rights->set(self::MONTOR);
		$this->assertRefused($this->open($page, $query), $marker, 'Montør');
	}

	/**
	 * A user without an employee group (no Sager rights at all) is refused the same way.
	 *
	 * @param list<string> $opening
	 * @param list<string> $closed
	 */
	#[DataProvider('pages')]
	public function testAGroupWithoutRightsIsRefused(string $page, string $query, string $marker, array $opening, array $closed): void
	{
		self::$rights->set(null);
		$this->assertRefused($this->open($page, $query), $marker, 'no rights');
	}

	/**
	 * @param list<string> $opening
	 * @param list<string> $closed
	 */
	#[DataProvider('pages')]
	public function testTheRightsTheMenusLinkWithOpenThePage(string $page, string $query, string $marker, array $opening, array $closed): void
	{
		foreach ($opening as $rights) {
			self::$rights->set($rights);
			$this->assertOpens($this->open($page, $query), $marker, "rights $rights");
		}
		self::$rights->set('11111111');
		$this->assertOpens($this->open($page, $query), $marker, 'all rights');
	}

	/**
	 * @param list<string> $opening
	 * @param list<string> $closed
	 */
	#[DataProvider('pages')]
	public function testOtherRightsDoNotOpenThePage(string $page, string $query, string $marker, array $opening, array $closed): void
	{
		foreach ($closed as $rights) {
			self::$rights->set($rights);
			$this->assertRefused($this->open($page, $query), $marker, "rights $rights");
		}
	}

	/** The session's token, read from the delete form the list prints for a user with the case right. */
	private function token(): string
	{
		self::$rights->set(self::CASES);
		$html = $this->open('sager/template_list.php', 'sag_id=0')['html'];
		$this->assertSame(1, preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $html, $m), 'the delete form carries the token');
		return $m[1];
	}

	public function testTheOldDeleteLinkDeletesNothing(): void
	{
		$id = self::newTemplate();
		self::$rights->set(self::CASES);
		$this->open('sager/template_list.php', 'delete=' . $id);
		$this->assertTrue(self::templateExists($id), 'a GET does not delete');

		self::$rights->set(self::MONTOR);
		$this->open('sager/template_list.php', 'delete=' . $id);
		$this->assertTrue(self::templateExists($id), 'nor for a Montør');
	}

	public function testTheListDeletesByAPostWithTheToken(): void
	{
		$id = self::newTemplate();
		$token = $this->token();
		$html = $this->open('sager/template_list.php', 'sag_id=0')['html'];
		$this->assertStringContainsString('name="delete" value="' . $id . '"', $html, 'the template has a delete button');
		$this->assertStringNotContainsString('template_list.php?delete=', $html, 'and no delete link');

		$refused = $this->open('sager/template_list.php', 'sag_id=0', http_build_query(array('delete' => $id)));
		$this->assertSame(403, $refused['status'], 'a POST without the token is refused');
		$this->assertTrue(self::templateExists($id), 'and deletes nothing');

		$this->open('sager/template_list.php', 'sag_id=0', http_build_query(array('delete' => $id, 'csrf_token' => $token)));
		$this->assertFalse(self::templateExists($id), 'a POST with the token deletes the template');
	}

	public function testADeletePostedWithoutACaseIdDeletesAndRaisesNoWarning(): void
	{
		$id = self::newTemplate();
		$token = $this->token();
		$this->open('sager/template_list.php', '', http_build_query(array('delete' => $id, 'csrf_token' => $token)));
		$this->assertFalse(self::templateExists($id), 'the template is deleted');
		$this->assertTrue(self::templateExists(self::$template), 'and only that one');
	}

	public function testAMontorCannotDeleteEvenWithTheToken(): void
	{
		$id = self::newTemplate();
		$token = $this->token();
		self::$rights->set(self::MONTOR);
		$result = $this->open('sager/template_list.php', 'sag_id=0', http_build_query(array('delete' => $id, 'csrf_token' => $token)));
		$this->assertSame(403, $result['status'], 'the Montør is refused');
		$this->assertTrue(self::templateExists($id), 'and the template stays');
	}
}
