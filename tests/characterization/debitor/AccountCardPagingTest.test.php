<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * Debitor > Rapporter > Kontokort with the standard menu (S), which shows the report in pages («Linjer pr. side»,
 * includes/rapportfunc.php kontokort()). The posts before the report's from-date are not rows of their own: they make
 * up the opening balance (Primosaldo) above the first post in the period.
 *
 * kontokort() counted every post up to the to-date, also those before the from-date, when it worked out the number of
 * rows and pages. An account with 55 posts before the period and 2 in it showed «1-50 af 57» and offered a second page,
 * and the second page skipped the account and showed nothing; an account after it in a range came out again.
 *
 * Pins: the row count and the pages count the posts in the period only; every post in the period is on exactly one
 * page, also over a range of accounts where the first account has posts before the period.
 * The page runs as a child process (support/run_openpost_report.php).
 *
 * History:
 * 20261225 CL/MMR SST-1330 Created.
 */
final class AccountCardPagingTest extends CharacterizationTestCase
{
	/** A debtor with $before posts before 2026-06-01 and $in posts on 2026-06-15, named after its account number. */
	private function debtorWithPosts(string $kontonr, int $before, int $in): void
	{
		$d = self::$fx->debtor(['kontonr' => $kontonr, 'firmanavn' => "Sider $kontonr"]);
		$insert = "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, forfaldsdate, valuta, valutakurs, projekt, kladde_id, refnr)
			SELECT $1, $2, 'F' || g, 10, $3 || g, '0', $4::date - g, $4::date - g, 'DKK', 100, '', 0, 0 FROM generate_series(1, $5) g";
		if ($before > 0) {
			self::rows($insert, [$d['id'], $kontonr, "Før $kontonr nr. ", '2026-06-01', $before]);
		}
		$insert = "INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, forfaldsdate, valuta, valutakurs, projekt, kladde_id, refnr)
			SELECT $1, $2, 'P' || g, 10, $3 || g, '0', $4::date, $4::date, 'DKK', 100, '', 0, 0 FROM generate_series(1, $5) g ORDER BY g";
		self::rows($insert, [$d['id'], $kontonr, "I perioden $kontonr nr. ", '2026-06-15', $in]);
	}

	/**
	 * Page $page of the account card for these accounts in June 2026, 50 rows a page, with the standard menu: the
	 * footer's row status («1-50 af 57») and the texts of the post rows on the page.
	 *
	 * @return array{status: string, rows: list<string>, next: bool}
	 */
	private function page(string $from, string $to, int $page): array
	{
		$request = json_encode(['get' => [
			'rapportart' => 'kontokort', 'konto_fra' => $from, 'konto_til' => $to, 'dato_fra' => '01-06-2026', 'dato_til' => '30-06-2026',
			'submit' => 'ok', 'kk_per_page' => '50', 'kk_page' => (string)$page,
		]]);
		// the user's menu setting (grupper USET box3) is made on the user's first page; 'S' is what a new user gets
		if (!self::one("SELECT id FROM grupper WHERE art = 'USET'")) {
			self::runChild('run_openpost_report.php', [CharacterizationEnv::sessionId(), $request]);
		}
		self::rows("UPDATE grupper SET box3 = 'S' WHERE art = 'USET'");
		$res = self::runChild('run_openpost_report.php', [CharacterizationEnv::sessionId(), $request]);
		$this->assertStringNotContainsString('db_select failed', $res['stderr'], 'no database error');
		$dom = new DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="UTF-8">' . $res['stdout']);
		libxml_clear_errors();
		$xp = new DOMXPath($dom);
		$status = $xp->query("//span[@id='kkPageStatus']")->item(0);
		$this->assertNotNull($status, 'the page has the footer with the row status');
		$rows = [];
		foreach ($xp->query("//tr[contains(@class, 'kk-data-row')]") as $tr) {
			$cells = $tr->getElementsByTagName('td');
			$text = $cells->length > 3 ? trim($cells->item(3)->textContent) : '';
			if (str_starts_with($text, 'I perioden') || str_starts_with($text, 'Før')) {
				$rows[] = $text;
			}
		}
		$next = false;
		foreach ($xp->query("//span[@id='kkNavButtons']//a") as $a) {
			if (str_contains($a->getAttribute('href'), 'kk_page=' . ($page + 1))) {
				$next = true;
			}
		}
		return ['status' => trim($status->textContent), 'rows' => $rows, 'next' => $next];
	}

	public function test_posts_before_the_period_are_not_counted_as_rows(): void
	{
		$this->debtorWithPosts('88101', 55, 2);

		$first = $this->page('88101', '88101', 1);

		$this->assertSame('1-2 af 2', $first['status'], 'the period has 2 posts; the 55 before it are the opening balance');
		$this->assertSame(['I perioden 88101 nr. 1', 'I perioden 88101 nr. 2'], $first['rows']);
		$this->assertFalse($first['next'], 'there is no second page');
	}

	public function test_every_post_in_the_period_is_on_exactly_one_page_over_a_range(): void
	{
		$this->debtorWithPosts('88201', 60, 10);
		$this->debtorWithPosts('88202', 0, 60);

		$first = $this->page('88201', '88202', 1);
		$second = $this->page('88201', '88202', 2);

		$this->assertSame('1-50 af 70', $first['status']);
		$this->assertSame('51-70 af 70', $second['status']);
		$expected = [];
		for ($n = 1; $n <= 10; $n++) {
			$expected[] = "I perioden 88201 nr. $n";
		}
		for ($n = 1; $n <= 60; $n++) {
			$expected[] = "I perioden 88202 nr. $n";
		}
		$this->assertSame($expected, array_merge($first['rows'], $second['rows']), 'each post in the period once, in order, over the two pages');
		$this->assertFalse($second['next'], 'there is no third page');
	}
}
