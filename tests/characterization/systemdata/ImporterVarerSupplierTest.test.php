<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

/**
 * Indstillinger » Importér varer with a column mapped as «leverandor» (the supplier's account number). A line whose
 * supplier cell is empty got a supplier anyway (systemdata/importer_varer.php): the supplier of the line before, or a
 * number left over from another cell, such as 12500 from a kostpris of 125,00, written to vare_lev as supplier id.
 *
 * Pins: an empty supplier cell gives the item no supplier line (vare_lev), also after a line with a supplier and after
 * a kostpris cell; a filled cell still links the supplier with the line's kostpris; an account number that is not a
 * supplier still links nothing. The page runs as a child process (support/run_importer_varer_page.php) with the form
 * its Importer button posts, against the class's own tenant.
 *
 * History:
 * 20261225 CL/MMR SST-1272 Created.
 */
final class ImporterVarerSupplierTest extends CharacterizationTestCase
{
	/** @var list<string> */
	private static array $files = [];

	public static function tearDownAfterClass(): void
	{
		foreach (self::$files as $file) {
			@unlink($file);
		}
		parent::tearDownAfterClass();
	}

	/** The seeded session: CharacterizationEnv::sessionId() on master, the SESSION_ID constant of the live branch's older harness. */
	private static function sessionId(): string
	{
		return method_exists(CharacterizationEnv::class, 'sessionId')
			? CharacterizationEnv::sessionId()
			: (string)constant(CharacterizationEnv::class . '::SESSION_ID');
	}

	/** A supplier (adresser art 'K') with this account number; returns its id. */
	private static function supplier(int $kontonr): int
	{
		$row = self::one(
			"INSERT INTO adresser (id, kontonr, firmanavn, art, gruppe) VALUES ($1, $2, $3, 'K', 1) RETURNING id",
			[CharacterizationEnv::nextId(self::$tenant, 'adresser'), $kontonr, "Leverandør $kontonr"]
		);
		return (int)$row['id'];
	}

	/** @param list<string> $lines */
	private static function csv(array $lines): string
	{
		$file = tempnam(sys_get_temp_dir(), 'vareimp');
		file_put_contents($file, implode("\r\n", $lines) . "\r\n");
		chmod($file, 0644);
		self::$files[] = $file;
		return $file;
	}

	/** @param list<string> $mapping */
	private function import(array $lines, array $mapping): void
	{
		CharacterizationEnv::resyncSequences(self::$tenant); // the fixtures insert explicit ids; the page's own inserts use the sequences
		$res = self::runChild('run_importer_varer_page.php', [self::csv($lines), self::sessionId(), implode(',', $mapping), 'all_products', 'UTF-8', '']);
		$this->assertStringContainsString('CHARTEST_PAGE_DONE', $res['stdout'], "the page ran to the end\nstderr: {$res['stderr']}");
		$this->assertStringNotContainsString('Query failed', $res['stderr'], 'every statement the import sent succeeded');
		$this->assertStringNotContainsString('Undefined variable $tmp', $res['stderr'], 'no PHP warning from the supplier cell');
	}

	/** @return list<array{lev_id: int, kostpris: float}> the item's supplier lines */
	private function supplierLines(string $varenr): array
	{
		$item = self::one('SELECT id FROM varer WHERE varenr = $1', [$varenr]);
		$this->assertNotNull($item, "the import created item $varenr");
		return array_map(
			static fn(array $r): array => ['lev_id' => (int)$r['lev_id'], 'kostpris' => (float)$r['kostpris']],
			self::rows('SELECT lev_id, kostpris FROM vare_lev WHERE vare_id = $1 ORDER BY id', [$item['id']])
		);
	}

	public function test_an_empty_supplier_cell_does_not_take_the_supplier_of_the_line_before(): void
	{
		$supplier = self::supplier(70001);
		$this->import(['SUP1;Vare med leverandør;70001', 'SUP2;Vare uden leverandør;'], ['varenr', 'beskrivelse', 'leverandor']);

		$this->assertSame([['lev_id' => $supplier, 'kostpris' => 0.0]], $this->supplierLines('SUP1'), 'a filled cell links the supplier');
		$this->assertSame([], $this->supplierLines('SUP2'), 'an empty cell gives the next item no supplier (it got the supplier of the line before)');
	}

	public function test_an_empty_supplier_cell_after_a_cost_price_links_no_supplier(): void
	{
		$this->import(['SUP3;Vare med kostpris;125,00;'], ['varenr', 'beskrivelse', 'kostpris', 'leverandor']);

		$this->assertSame([], $this->supplierLines('SUP3'), 'no supplier line (it linked supplier id 12500, the kostpris cell without its comma)');
		$this->assertSame(0, (int)self::one("SELECT count(*) AS n FROM vare_lev WHERE lev_id = 12500")['n'], 'no supplier line points at a made-up id');
	}

	public function test_a_filled_supplier_cell_links_the_supplier_with_the_cost_price(): void
	{
		$supplier = self::supplier(70002);
		$this->import(['SUP4;Vare med begge;125,00;70002', 'SUP5;Ukendt leverandør;80,00;79999'], ['varenr', 'beskrivelse', 'kostpris', 'leverandor']);

		$this->assertSame([['lev_id' => $supplier, 'kostpris' => 125.0]], $this->supplierLines('SUP4'), 'the supplier and the line\'s kostpris');
		$this->assertSame([], $this->supplierLines('SUP5'), 'an account number that is no supplier links nothing, as before');
	}
}
