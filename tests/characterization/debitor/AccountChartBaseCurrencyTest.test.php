<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * The account card opened from the account number on Debitor > Rapporter > Åbne poster (debitor/rapport.php
 * rapportart=accountChart, includes/reportFunc/accountChart.php accountchart()).
 *
 * accountchart() wrote the base currency as '$baseCurrency' in single quotes, so it compared with the text
 * «$baseCurrency» and not with DKK. A post stored without a currency (as a reminder fee is) on a customer in DKK was
 * then taken for a post in another currency: its rate was looked up with an empty currency group, which is a database
 * error on PostgreSQL, and its text got « - (Omregnet fra DKK til ...0,00, kurs 0,00)». Over a range of accounts, the
 * currency group of an account in EUR was kept for the next account in DKK, and that account's DKK posts were shown
 * converted to EUR.
 *
 * Pins: a post without a currency on a customer in DKK is shown as it is, with no database error and no conversion
 * text and no currency regulation link, also when the fee is the account's whole balance, in every menu; an account in
 * EUR keeps its regulation link; over a range, a customer in DKK (a group with no currency) after a customer in EUR has its DKK amounts as they are, and the customer in
 * EUR keeps its own amounts.
 * The page runs as a child process (support/run_openpost_report.php).
 *
 * History:
 * 20261225 CL/MMR SST-1328 Created.
 * 20261225 CL/MMR SST-1328 Every menu, a small fee alone on a DKK customer, and an EUR account's regulation link (Codex round 1).
 */
final class AccountChartBaseCurrencyTest extends CharacterizationTestCase
{
	/** A new currency group with this code and rate, and a debtor group in it; returns the debtor group. */
	private function currencyDebtorGroup(string $code, float $rate): int
	{
		$vk = (int)self::one("SELECT coalesce(max(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'VK'")['k'];
		self::one("INSERT INTO grupper (beskrivelse, kodenr, kode, art, box1, box2, fiscal_year) VALUES ($1, $2, '', 'VK', $1, '', 0) RETURNING id", [$code, (string)$vk]);
		self::rows('INSERT INTO valuta (gruppe, valdate, kurs) VALUES ($1, $2, $3)', [$vk, '2020-01-01', $rate]);
		$dg = (int)self::one("SELECT coalesce(max(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'DG'")['k'];
		$base = self::one("SELECT box1, box2, fiscal_year FROM grupper WHERE art = 'DG' ORDER BY kodenr LIMIT 1");
		self::one(
			"INSERT INTO grupper (beskrivelse, kodenr, kode, art, box1, box2, box3, fiscal_year) VALUES ($5, $1, '', 'DG', $2, $3, $6, $4) RETURNING id",
			[(string)$dg, $base['box1'], $base['box2'], $base['fiscal_year'], "Kunder i $code", $code]
		);
		return $dg;
	}

	/** A new debtor group with no currency (box3 empty), as a group in the base currency is often set up. */
	private function groupWithoutCurrency(): int
	{
		$dg = (int)self::one("SELECT coalesce(max(kodenr::int), 0) + 1 AS k FROM grupper WHERE art = 'DG'")['k'];
		$base = self::one("SELECT box1, box2, fiscal_year FROM grupper WHERE art = 'DG' ORDER BY kodenr LIMIT 1");
		self::one(
			"INSERT INTO grupper (beskrivelse, kodenr, kode, art, box1, box2, box3, fiscal_year) VALUES ('Kunder uden valuta', $1, '', 'DG', $2, $3, '', $4) RETURNING id",
			[(string)$dg, $base['box1'], $base['box2'], $base['fiscal_year']]
		);
		return $dg;
	}

	/** A post on this customer today; $currency null stores no currency and no rate, as a reminder fee is stored. */
	private function post(array $debtor, string $text, float $amount, ?string $currency, ?float $rate): void
	{
		self::rows(
			"INSERT INTO openpost (konto_id, konto_nr, faktnr, amount, beskrivelse, udlignet, transdate, forfaldsdate, valuta, valutakurs, projekt, kladde_id, refnr)
			VALUES ($1, $2, $3, $4, $3, '0', CURRENT_DATE, CURRENT_DATE, $5, $6, '', 0, 0)",
			[$debtor['id'], $debtor['kontonr'], $text, $amount, $currency, $rate]
		);
	}

	/**
	 * The account card for these accounts as Åbne poster opens it: per post row (by its text, up to the first « - ")
	 * the full text, debet and saldo; the diff of each currency regulation (ret_valutadiff.php) link on the page.
	 *
	 * @return array{rows: array<string, array{tekst: string, debet: string, saldo: string}>, stderr: string, regulation: bool, diffs: list<string>}
	 */
	private function accountChart(string $from, string $to, string $menu = 'S'): array
	{
		$request = json_encode(['get' => ['rapportart' => 'accountChart', 'kilde' => 'show_all', 'konto_fra' => $from, 'konto_til' => $to]]);
		// the user's menu setting (grupper USET box3) is made on the user's first page; 'S' is what a new user gets
		if (!self::one("SELECT id FROM grupper WHERE art = 'USET'")) {
			self::runChild('run_openpost_report.php', [CharacterizationEnv::sessionId(), $request]);
		}
		self::rows("UPDATE grupper SET box3 = $1 WHERE art = 'USET'", [$menu]);
		$res = self::runChild('run_openpost_report.php', [CharacterizationEnv::sessionId(), $request]);
		$dom = new DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="UTF-8">' . $res['stdout']);
		libxml_clear_errors();
		$rows = [];
		foreach ((new DOMXPath($dom))->query('//tr[count(td) = 9]') as $tr) {
			$cells = array_map(static fn(DOMNode $td) => trim(str_replace("\u{a0}", ' ', $td->textContent)), iterator_to_array($tr->getElementsByTagName('td')));
			if (!preg_match('/^(Gebyr|Faktura) \w+/', $cells[3], $m)) {
				continue;
			}
			$rows[$m[0]] = ['tekst' => $cells[3], 'debet' => $cells[6], 'saldo' => $cells[8]];
		}
		$diffs = [];
		foreach ((new DOMXPath($dom))->query("//a[contains(@href, 'ret_valutadiff.php')]") as $a) {
			parse_str((string)parse_url(html_entity_decode($a->getAttribute('href')), PHP_URL_QUERY), $q);
			$diffs[] = (string)($q['diff'] ?? '');
		}
		return ['rows' => $rows, 'stderr' => $res['stderr'], 'regulation' => $diffs !== [], 'diffs' => $diffs];
	}

	/** @return array<string, array{bool, string}> the customer's group (the standard group, DKK, or a group with no currency) and the menu */
	public static function dkkGroups(): array
	{
		$cases = [];
		foreach (['standard menu' => 'S', 'classic menu' => '', 'top menu' => 'T'] as $menuName => $menu) {
			$cases["standard group, $menuName"] = [false, $menu];
			$cases["group without currency, $menuName"] = [true, $menu];
		}
		return $cases;
	}

	/** @return array<string, array{string}> the menu setting */
	public static function menus(): array
	{
		return ['standard menu' => ['S'], 'classic menu' => [''], 'top menu' => ['T']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dkkGroups')]
	public function test_a_post_without_a_currency_on_a_customer_in_dkk_is_shown_as_it_is(bool $noCurrency, string $menu): void
	{
		$c = self::$fx->debtor();
		if ($noCurrency) {
			self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$this->groupWithoutCurrency(), $c['id']]);
		}
		$this->post($c, 'Faktura A1', 1000, 'DKK', 100);
		$this->post($c, 'Gebyr A2', 100, null, null);

		$card = $this->accountChart($c['kontonr'], $c['kontonr'], $menu);

		$this->assertStringNotContainsString('db_select failed', $card['stderr'], 'no database error');
		$this->assertSame(
			['Faktura A1' => ['tekst' => 'Faktura A1', 'debet' => '1.000,00', 'saldo' => '1.000,00'], 'Gebyr A2' => ['tekst' => 'Gebyr A2', 'debet' => '100,00', 'saldo' => '1.100,00']],
			$card['rows'],
			'the fee is a DKK amount on a DKK customer: no conversion text'
		);
		$this->assertFalse($card['regulation'], 'a customer in DKK is offered no currency regulation');
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('menus')]
	public function test_a_customer_in_dkk_with_a_small_fee_only_is_offered_no_regulation(string $menu): void
	{
		$c = self::$fx->debtor(['kontonr' => '93106']);
		$this->post($c, 'Gebyr C1', 0.5, null, null);
		$next = self::$fx->debtor(['kontonr' => '93107']);
		$this->post($next, 'Faktura C2', 30, 'DKK', 100);

		$card = $this->accountChart('93106', '93107', $menu);

		$this->assertStringNotContainsString('db_select failed', $card['stderr'], 'no database error');
		$this->assertStringNotContainsString('TypeError', $card['stderr'], 'the page does not stop');
		$this->assertSame(['tekst' => 'Gebyr C1', 'debet' => '0,50', 'saldo' => '0,50'], $card['rows']['Gebyr C1'] ?? null, 'the fee with its balance');
		$this->assertSame(['tekst' => 'Faktura C2', 'debet' => '30,00', 'saldo' => '30,00'], $card['rows']['Faktura C2'] ?? null, 'the next account is shown in full');
		$this->assertSame([], $card['diffs'], 'a customer in DKK is offered no currency regulation');
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('menus')]
	public function test_a_customer_in_eur_keeps_its_regulation_link(string $menu): void
	{
		$eur = self::$fx->debtor(['kontonr' => '93108']);
		self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$this->currencyDebtorGroup('EURD' . $menu, 745), $eur['id']]);
		$this->post($eur, 'Faktura D1', 100, 'EURD' . $menu, 700);

		$card = $this->accountChart('93108', '93108', $menu);

		$this->assertStringNotContainsString('db_select failed', $card['stderr'], 'no database error');
		$this->assertSame('100,00', $card['rows']['Faktura D1']['saldo'] ?? null, 'the EUR balance');
		$this->assertSame(['45'], $card['diffs'], '100 EUR booked at 700 and worth 745 today: a regulation of 45 kr.');
	}

	public function test_a_customer_in_dkk_after_a_customer_in_eur_keeps_its_dkk_amounts(): void
	{
		$eur = self::$fx->debtor(['kontonr' => '93101']);
		self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$this->currencyDebtorGroup('EURB', 745), $eur['id']]);
		$this->post($eur, 'Faktura B1', 100, 'EURB', 745);
		$dkk = self::$fx->debtor(['kontonr' => '93102']);
		self::rows('UPDATE adresser SET gruppe = $1 WHERE id = $2', [$this->groupWithoutCurrency(), $dkk['id']]);
		$this->post($dkk, 'Faktura B2', 745, 'DKK', 100);

		$card = $this->accountChart('93101', '93102');

		$this->assertStringNotContainsString('db_select failed', $card['stderr'], 'no database error');
		$this->assertSame('100,00', $card['rows']['Faktura B1']['debet'] ?? null, 'the EUR customer keeps its EUR amount');
		$this->assertSame(['tekst' => 'Faktura B2', 'debet' => '745,00', 'saldo' => '745,00'], $card['rows']['Faktura B2'] ?? null, 'the DKK customer is not converted with the rate of the account before it');
	}
}
