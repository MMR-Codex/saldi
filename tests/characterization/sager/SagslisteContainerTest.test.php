<?php
// tests/characterization/sager/SagslisteContainerTest.test.php
//
// SST-1043: Sager » Sagsliste and the copy-quote case list (Kopi til sag) are paged in the database. The Stillads look
// (javascript/stillads.js, css/stillads.css) finds each list by its container id paging_container: the quick search
// filters the rows in .paging_content, the list tools move «Slet sortering» and the line count into the pager row, and
// the head of the list sticks while the rows scroll. The page's own pajinate init (sager.php head) must not page these
// server-paged lists a second time.
//
// Pins: each list prints one #paging_container with the class sagsliste_sider, directly inside .maincontent, with the
// rows (.contentkundesager / .contentkunde holding ul.paging_content) as its direct child and server page links; the
// pajinate init skips .sagsliste_sider. The sort links and the left menu's status links escape vis, sort and nysort,
// and the copy-quote list prints ordre_id as a number. Runs the page in a child process (support/run_sager_page.php)
// against the class's own tenant and skips cleanly when the database stack is not reachable.
//
// History:
// 20261223 CL/MMR SST-1043 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class SagslisteContainerTest extends CharacterizationTestCase
{
	private const CASES = 60;
	private const INJECT = 'x"onmouseover="alert(1)';

	/** @var array<string, list<int>> rows this class created, per table. */
	private static array $created = array('sager' => array(), 'ansatte' => array(), 'grupper' => array(), 'brugere' => array());
	/** @var array<string, mixed>|null the chartest user's row before the class changed it */
	private static ?array $user = null;
	private static int $firstCase = 0;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		// The seeded online row has revisor = false, which pgsql returns as 'f', so includes/online.php takes the session
		// for an auditor and gives it no case rights. NULL makes it the chartest user's own session.
		self::onlineRevisor(null);
		// the case pages open for a user whose employee group has position 2 of the case rights (grupper.box2)
		$group = self::one("INSERT INTO grupper (beskrivelse, art, kodenr, box2) VALUES ('SST1043 sager', 'SST1043', '1043', '11111111111111111111') RETURNING id");
		self::$created['grupper'][] = (int)$group['id'];
		$employee = self::one("INSERT INTO ansatte (navn, gruppe) VALUES ('SST1043 Ansat', $1) RETURNING id", array((int)$group['id']));
		self::$created['ansatte'][] = (int)$employee['id'];
		self::$user = self::one("SELECT id, ansat_id FROM brugere WHERE brugernavn = 'chartest'");
		if (self::$user) {
			self::rows("UPDATE brugere SET ansat_id = $1 WHERE id = $2", array((int)$employee['id'], (int)self::$user['id']));
		} else {
			$user = self::one("INSERT INTO brugere (brugernavn, ansat_id) VALUES ('chartest', $1) RETURNING id", array((int)$employee['id']));
			self::$created['brugere'][] = (int)$user['id'];
		}
		for ($i = 1; $i <= self::CASES; $i++) {
			$sag = self::one("INSERT INTO sager (sagsnr, firmanavn, udf_addr1, udf_postnr, udf_bynavn, ref, status) VALUES ($1, $2, 'Stilladsvej 1', '4000', 'Roskilde', 'SST1043 Ansat', 'Tilbud') RETURNING id",
				array(43000 + $i, "Kunde $i ApS"));
			self::$created['sager'][] = (int)$sag['id'];
		}
		self::$firstCase = self::$created['sager'][0];
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$tenant) && self::$tenant) {
			self::onlineRevisor(false);
			if (self::$user) {
				self::rows("UPDATE brugere SET ansat_id = $1 WHERE id = $2", array(self::$user['ansat_id'], (int)self::$user['id']));
			}
			foreach (self::$created as $table => $ids) {
				foreach ($ids as $id) {
					self::rows("DELETE FROM $table WHERE id = $1", array($id));
				}
			}
		}
		self::$created = array('sager' => array(), 'ansatte' => array(), 'grupper' => array(), 'brugere' => array());
		self::$user = null;
		parent::tearDownAfterClass();
	}

	/** Sets revisor on this class's own session row in the master database. */
	private static function onlineRevisor(?bool $revisor): void
	{
		$master = CharacterizationEnv::connect(CharacterizationEnv::masterDb());
		try {
			CharacterizationEnv::rows($master, 'UPDATE online SET revisor = $1 WHERE session_id = $2',
				array($revisor === null ? null : ($revisor ? 't' : 'f'), CharacterizationEnv::sessionId()));
		} finally {
			pg_close($master);
		}
	}

	/** @return array{status: int|false, html: string, warnings: list<string>} */
	private function open(array $query): array
	{
		return $this->runChildJson('run_sager_page.php', array(http_build_query($query), CharacterizationEnv::sessionId(), '', 'sager/sager.php'));
	}

	private static function dom(string $html): DOMXPath
	{
		$doc = new DOMDocument();
		libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
		libxml_clear_errors();
		return new DOMXPath($doc);
	}

	/** The container the Stillads script looks up by id, as it needs it. */
	private function assertStilladsContainer(string $html, string $rowsClass): DOMXPath
	{
		$xp = self::dom($html);
		$containers = $xp->query('//*[@id="paging_container"]');
		$this->assertSame(1, $containers->length, 'one #paging_container: ' . substr(strip_tags($html), -400));
		$pager = $containers->item(0);
		$this->assertContains('sagsliste_sider', explode(' ', (string)$pager->getAttribute('class')), 'the marker class keeps the page\'s pajinate off');
		$this->assertContains('maincontent', explode(' ', (string)$pager->parentNode->getAttribute('class')), 'directly inside .maincontent (listTools, freezeHead)');
		$this->assertSame(1, $xp->query('./div[contains(concat(" ", @class, " "), " ' . $rowsClass . ' ")]/ul[contains(@class, "paging_content")]', $pager)->length, 'rows are a direct child (freezeHead, liveFilter)');
		$this->assertSame(50, $xp->query('.//ul[contains(@class, "paging_content")]/li', $pager)->length, 'the first page holds 50 rows');
		$this->assertSame(1, $xp->query('./div[contains(@class, "info_text")]', $pager)->length, 'the counter is a direct child (listTools)');
		$this->assertGreaterThan(0, $xp->query('.//div[contains(@class, "page_navigation")]//a[contains(@href, "side=2")]', $pager)->length, 'server page links');
		$this->assertStringContainsString("$('#paging_container').not('.sagsliste_sider').pajinate(", $html, 'the pajinate init skips the server-paged list');
		$this->assertSame(0, $xp->query('//*[@id="sagsliste_sider"]')->length, 'the old id is gone');
		return $xp;
	}

	/** No element in the scope (the content area, or the copy-quote left menu's status filters) got an attribute from a request value. */
	private function assertNoInjectedAttribute(DOMXPath $xp, string $scope): void
	{
		$this->assertGreaterThan(0, $xp->query($scope)->length, "scope $scope is on the page");
		$this->assertSame(0, $xp->query("$scope/descendant-or-self::*[@onmouseover]")->length, "a request value did not add an attribute in $scope");
	}

	public function testTheCaseListKeepsTheStilladsContainer(): void
	{
		$result = $this->open(array('funktion' => 'sagsliste', 'unsetsort' => 'unset'));
		$this->assertStilladsContainer($result['html'], 'contentkundesager');
		$this->assertStringContainsString('Viser 1-50 af ' . self::CASES, $result['html']);
	}

	public function testTheCopyQuoteListKeepsTheStilladsContainer(): void
	{
		$result = $this->open(array('funktion' => 'kopi_ordre', 'returside' => 'ordre', 'sag_id' => self::$firstCase, 'ordre_id' => 7, 'konto_id' => 3, 'unsetsort' => 'unset'));
		$this->assertStilladsContainer($result['html'], 'contentkunde');
	}

	public function testTheCaseListSortLinksEscapeTheRequest(): void
	{
		$result = $this->open(array('funktion' => 'sagsliste', 'vis' => self::INJECT, 'nysort' => self::INJECT, 'sort' => 'y'));
		$xp = self::dom($result['html']);
		$this->assertNoInjectedAttribute($xp, '//div[contains(@class, "maincontent")]');
		$links = $xp->query('//ul[@id="sort"]//a[contains(@href, "nysort=sagsnr")]');
		$this->assertSame(1, $links->length);
		$this->assertStringContainsString('vis=' . urlencode(self::INJECT) . '&', $links->item(0)->getAttribute('href'));
	}

	public function testTheCopyQuoteListEscapesTheRequestAndPrintsOrdreIdAsANumber(): void
	{
		// ' 7' is the number 7 to PostgreSQL too: the page's breadcrumb (outside this list) also looks the quote up by it
		$result = $this->open(array('funktion' => 'kopi_ordre', 'returside' => 'ordre', 'sag_id' => self::$firstCase, 'ordre_id' => ' 7',
			'konto_id' => 3, 'vis' => self::INJECT, 'nysort' => self::INJECT, 'sort' => self::INJECT));
		$xp = self::dom($result['html']);
		$this->assertNoInjectedAttribute($xp, '//div[contains(@class, "maincontent")]');
		$this->assertNoInjectedAttribute($xp, '//div[contains(@class, "leftmenu")]//a[contains(@href, "funktion=kopi_ordre")]');

		$hidden = $xp->query('//input[@type="hidden"][@name="ordre_id"]');
		$this->assertSame(1, $hidden->length);
		$this->assertSame('7', $hidden->item(0)->getAttribute('value'));
		$copy = $xp->query('//ul[contains(@class, "paging_content")]/li/a');
		$this->assertGreaterThan(0, $copy->length);
		foreach ($copy as $a) {
			$this->assertStringContainsString('&ordre_id=7&', $a->getAttribute('href'));
		}

		// the left menu's status filters (sager/leftmenu.php) carry sort and nysort URL-encoded
		$menu = $xp->query('//div[contains(@class, "leftmenu")]//a[contains(@href, "funktion=kopi_ordre")]');
		$this->assertGreaterThan(0, $menu->length, 'the status filters are in the left menu');
		foreach ($menu as $a) {
			$this->assertStringContainsString('sort=' . urlencode(self::INJECT) . '&nysort=' . urlencode(self::INJECT) . '&', $a->getAttribute('href'));
		}
	}
}
