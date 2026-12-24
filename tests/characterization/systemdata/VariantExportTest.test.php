<?php
// tests/characterization/systemdata/VariantExportTest.test.php
//
// Indstillinger > Import & eksport > Eksporter variantvarer (systemdata/exporter_variantvarer.php).
//
// Before the export, the page looked for the columns variant_salgspris, variant_kostpris and variant_vejlpris in
// pg_attribute by the table's relfilenode, and added a column it did not find. pg_attribute is keyed by the table's
// oid, and the two differ once the table has been rewritten: includes/opdat_4.0.php does that on every updated
// ledger when it makes variant_type VARCHAR(100). The page then found none of the columns, ALTER TABLE ... ADD failed
// on a column that exists, and the export stopped with an SQL error instead of writing the file.
//
// The three columns are part of the table on every ledger (includes/opretfunc.php, includes/opdat_4.0.php), so the
// page no longer changes the table. Pins: on a ledger where variant_varer was rewritten, the export runs without an
// SQL error, writes the variant line with its prices and with each of its variant types in its own column (types
// joined by a tab), and leaves the table's columns as they were.
//
// History:
// 20261225 CL/MMR SST-1253 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class VariantExportTest extends CharacterizationTestCase
{
	/** temp/ in the repository root, where the page writes variantvarer.csv */
	private static string $tempDir = '';
	private static bool $madeTempDir = false;
	/** what temp/variantvarer.csv held before this class, or null for no file */
	private static ?string $previousExport = null;

	/** @var array{item: array{id: int, varenr: string}, groups: list<int>, types: array<string, int>} */
	private static array $fixture = array();

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$tempDir = CharacterizationEnv::repoRoot() . '/temp';
		if (!is_dir(self::$tempDir)) {
			mkdir(self::$tempDir, 0700);
			self::$madeTempDir = true;
		}
		$file = self::exportFile();
		self::$previousExport = is_file($file) ? (string) file_get_contents($file) : null;

		// As includes/opdat_4.0.php does on an updated ledger: the type change rewrites the table.
		self::rows('ALTER TABLE variant_varer ALTER COLUMN variant_type TYPE VARCHAR(100)');

		$types = array();
		$groups = array();
		foreach (array('Størrelse' => 'Medium', 'Farve' => 'Signalrød') as $group => $type) {
			$g = (int) self::one('INSERT INTO varianter (beskrivelse) VALUES ($1) RETURNING id', array($group))['id'];
			$groups[] = $g;
			$types[$type] = (int) self::one('INSERT INTO variant_typer (variant_id, beskrivelse) VALUES ($1, $2) RETURNING id', array($g, $type))['id'];
		}
		$item = self::$fx->item(array('beskrivelse' => 'Variantjakke'));
		self::rows(
			'INSERT INTO variant_varer (vare_id, variant_type, variant_stregkode, variant_beholdning, variant_kostpris, variant_salgspris, variant_vejlpris)
			 VALUES ($1, $2, $3, 0, 40, 99.5, 120)',
			array($item['id'], $types['Medium'] . "\t" . $types['Signalrød'], '5790000099017')
		);
		self::$fixture = array('item' => array('id' => (int) $item['id'], 'varenr' => (string) $item['varenr']), 'groups' => $groups, 'types' => $types);
	}

	public static function tearDownAfterClass(): void
	{
		$file = self::exportFile();
		if (self::$previousExport === null) {
			if (is_file($file)) {
				unlink($file);
			}
		} else {
			file_put_contents($file, self::$previousExport);
		}
		if (self::$madeTempDir) {
			// Only what a run leaves here: the export and the database's own log folder, both made by this class.
			$dbDir = self::$tempDir . '/' . CharacterizationEnv::testDb();
			if (is_dir($dbDir)) {
				foreach (array_diff((array) scandir($dbDir), array('.', '..')) as $name) {
					unlink($dbDir . '/' . $name);
				}
				rmdir($dbDir);
			}
			@rmdir(self::$tempDir);
		}
		parent::tearDownAfterClass();
	}

	private static function exportFile(): string
	{
		return self::$tempDir . '/variantvarer.csv';
	}

	/** @return list<string> the table's live columns */
	private static function columns(): array
	{
		$rows = self::rows("SELECT attname FROM pg_attribute WHERE attrelid = 'variant_varer'::regclass AND attnum > 0 AND NOT attisdropped ORDER BY attnum");
		return array_map(static fn(array $r): string => (string) $r['attname'], $rows);
	}

	public function testTheExportRunsOnALedgerWhereTheTableWasRewritten(): void
	{
		$moved = self::one("SELECT oid::bigint AS oid, relfilenode::bigint AS node FROM pg_class WHERE relname = 'variant_varer'");
		$this->assertNotSame($moved['oid'], $moved['node'], 'the fixture rewrote the table, as an updated ledger has it; otherwise this test proves nothing');
		$columns = self::columns();

		$res = $this->runChildJson('run_exporter_variantvarer_page.php', array('', '', CharacterizationEnv::sessionId()));

		$this->assertSame(array(), array_values(array_filter($res['warnings'], static fn(string $w): bool => str_contains($w, 'Query failed'))), 'no SQL error');
		$this->assertStringNotContainsString('Uforudset hændelse', $res['html'], 'the user gets no error box');
		$this->assertSame($columns, self::columns(), 'the export does not change the table');
		$this->assertFileExists(self::exportFile());
		$csv = mb_convert_encoding((string) file_get_contents(self::exportFile()), 'UTF-8', 'ISO-8859-1');
		$lines = array_values(array_filter(explode("\r\n", $csv), static fn(string $l): bool => $l !== ''));
		$this->assertStringStartsWith("varenr\tbeskrivelse\tstregkode\tkostpris\tsalgspris\tvejl.pris", $lines[0]);
		$line = null;
		foreach ($lines as $l) {
			if (str_starts_with($l, '"' . self::$fixture['item']['varenr'] . '"')) {
				$line = $l;
			}
		}
		$this->assertNotNull($line, 'the variant is exported');
		$fields = explode("\t", $line);
		$this->assertSame(array('40,00', '99,50', '120,00'), array_slice($fields, 3, 3), 'its prices');
		// One column per variant group, in the order the page lists the groups (varianter), each with this variant's type.
		$header = explode("\t", $lines[0]);
		$groupColumn = array_flip(array_slice($header, 6));
		$this->assertSame('"Medium"', $fields[6 + $groupColumn['Størrelse']]);
		$this->assertSame('"Signalrød"', $fields[6 + $groupColumn['Farve']]);
	}
}
