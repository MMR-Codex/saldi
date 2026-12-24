<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The duplicate filename collapse includes/opdat_5.0.php runs before pool_files_filename_uidx
 * (opdatPoolFilesDuplicateCollapseSql() in includes/opdat_func/poolFilesDuplicateCollapse.php).
 *
 * It used to keep the highest id, so a row the user had corrected in the pool (manually_edited) was deleted when a
 * later, uncorrected row had the same filename. It now keeps the manually edited row, then the most recently updated,
 * then the highest id. The step runs before includes/betweenUpdates.php, so a tenant can lack manually_edited or
 * updated; the collapse then uses only the columns that exist.
 *
 * The PostgreSQL tests run on a real Postgres with search_path set to pg_temp, so every table is a TEMP table and
 * nothing in the shared SQL fixture database (TestDatabase::sqlFixture()) is read or changed.
 * The MySQL test checks the statement it builds with doubles (CI has no MySQL server); where SALDI_CHAR_MYSQL_HOST,
 * _USER and _PASS (and optionally _SOCKET) name a MySQL or MariaDB server it also runs the statements there, in a
 * database of its own that it drops afterwards.
 *
 * History:
 * 20261224 CL/MMR Created (SST-1207).
 */
#[RunTestsInSeparateProcesses]
final class PoolFilesDuplicateCollapseTest extends TestCase
{
	private const ROOT = __DIR__ . '/../../..';

	/** @var \PgSql\Connection|null */
	private static $conn = null;

	private static function bootPostgres(): void
	{
		if (!extension_loaded('pgsql')) {
			self::markTestSkipped('the pgsql extension is required to run the collapse.');
		}
		require_once __DIR__ . '/../support/database/TestDatabase.php';
		$reason = TestDatabase::unavailableReason();
		if ($reason !== null) {
			self::markTestSkipped($reason);
		}
		$conn = TestDatabase::connect(TestDatabase::sqlFixture(static::class)->name());
		self::$conn = $conn;
		$GLOBALS['__pfdc_conn'] = $conn;
		eval('
			function db_select($q, $where = "", $global = false) {
				$r = pg_query($GLOBALS["__pfdc_conn"], $q);
				if ($r === false) {
					throw new \RuntimeException(pg_last_error($GLOBALS["__pfdc_conn"]) . " in: " . $q);
				}
				return $r;
			}
			function db_fetch_array($r) { return pg_fetch_array($r); }
		');
		require_once self::ROOT . '/includes/opdat_func/poolFilesDuplicateCollapse.php';

		self::pg("SET search_path TO pg_temp");
		self::pg("CREATE TEMP TABLE poolfilesduplicatecollapse_probe (id integer)");
		self::assertStringStartsWith('pg_temp', (string) pg_fetch_result(pg_query($conn, "SELECT current_schema()"), 0, 0));
	}

	private static function pg(string $sql): void
	{
		if (pg_query(self::$conn, $sql) === false) {
			throw new \RuntimeException(pg_last_error(self::$conn) . ' in: ' . $sql);
		}
	}

	/**
	 * Creates pool_files with only the columns given besides id and filename, as an older tenant can have it, and inserts the rows.
	 *
	 * @param string[] $columns Extra column definitions, e.g. 'manually_edited boolean NOT NULL DEFAULT false'.
	 * @param string[] $rows    VALUES tuples in the order id, filename, then the extra columns.
	 */
	private static function pgTable(array $columns, array $rows): void
	{
		self::pg('CREATE TABLE pool_files (id integer PRIMARY KEY, filename varchar(255)' . ($columns ? ', ' . implode(', ', $columns) : '') . ')');
		self::pg('INSERT INTO pool_files VALUES ' . implode(', ', $rows));
	}

	/** @return int[] The ids left in pool_files, ascending. */
	private static function pgIds(): array
	{
		return array_map('intval', pg_fetch_all_columns(pg_query(self::$conn, 'SELECT id FROM pool_files ORDER BY id')));
	}

	/** Runs the collapse and then the unique index includes/opdat_5.0.php creates right after it. */
	private static function pgCollapse(): void
	{
		self::pg(opdatPoolFilesDuplicateCollapseSql('postgresql'));
		self::pg('CREATE UNIQUE INDEX IF NOT EXISTS pool_files_filename_uidx ON pool_files (filename)');
	}

	public function test_the_manually_edited_row_is_kept_even_with_the_lower_id(): void
	{
		self::bootPostgres();
		self::pgTable(['manually_edited boolean NOT NULL DEFAULT false', 'updated timestamp'], [
			"(1, 'nets.pdf', true, '2026-12-01 10:00')",   // corrected by the user
			"(2, 'nets.pdf', false, '2026-12-05 10:00')",  // a later, uncorrected row with the same name
			"(3, 'meta.pdf', false, '2026-12-01 10:00')",
		]);

		self::pgCollapse();

		self::assertSame([1, 3], self::pgIds(), 'the corrected row survives, the other file is untouched');
	}

	public function test_without_a_manual_edit_the_most_recently_updated_row_is_kept_then_the_highest_id(): void
	{
		self::bootPostgres();
		self::pgTable(['manually_edited boolean NOT NULL DEFAULT false', 'updated timestamp'], [
			"(1, 'a.pdf', false, '2026-12-05 10:00')",
			"(2, 'a.pdf', false, '2026-12-01 10:00')",
			"(3, 'b.pdf', false, NULL)",
			"(4, 'b.pdf', false, '2026-12-01 10:00')",
			"(5, 'c.pdf', false, '2026-12-01 10:00')",
			"(6, 'c.pdf', false, '2026-12-01 10:00')",
		]);

		self::pgCollapse();

		self::assertSame([1, 4, 6], self::pgIds(), 'newest updated wins, NULL updated loses, a tie keeps the highest id');
	}

	public function test_a_tenant_without_manually_edited_uses_updated_then_id(): void
	{
		self::bootPostgres();
		self::pgTable(['updated timestamp'], [
			"(1, 'a.pdf', '2026-12-05 10:00')",
			"(2, 'a.pdf', '2026-12-01 10:00')",
		]);

		self::pgCollapse();

		self::assertSame([1], self::pgIds());
	}

	public function test_a_tenant_without_either_column_keeps_the_highest_id_as_before(): void
	{
		self::bootPostgres();
		self::pgTable([], ["(1, 'a.pdf')", "(2, 'a.pdf')", "(3, 'a.pdf')", "(4, NULL)", "(5, NULL)"]);

		self::pgCollapse();

		self::assertSame([3, 4, 5], self::pgIds(), 'rows without a filename are never deleted');
	}

	public function test_a_tenant_without_updated_uses_manually_edited_then_id(): void
	{
		self::bootPostgres();
		self::pgTable(['manually_edited boolean NOT NULL DEFAULT false'], [
			"(1, 'a.pdf', true)",
			"(2, 'a.pdf', false)",
			"(3, 'b.pdf', false)",
			"(4, 'b.pdf', false)",
		]);

		self::pgCollapse();

		self::assertSame([1, 4], self::pgIds());
	}

	public function test_opdat_5_0_runs_this_collapse_before_the_unique_index(): void
	{
		$source = str_replace("\r\n", "\n", (string) file_get_contents(self::ROOT . '/includes/opdat_5.0.php'));
		self::assertStringContainsString(
			"include_once(__DIR__ . \"/opdat_func/poolFilesDuplicateCollapse.php\");\n"
			. "\t\t\t\tdb_modify(opdatPoolFilesDuplicateCollapseSql(\$db_type), __FILE__ . \" linje \" . __LINE__);\n"
			. "\t\t\t\tdb_modify(\$pool_files_index, __FILE__ . \" linje \" . __LINE__);",
			$source
		);
		self::assertStringNotContainsString('a.id < b.id', $source, 'the old collapse that kept the highest id is gone');
	}

	public function test_mysql_ranks_rows_the_same_way(): void
	{
		$GLOBALS['__pfdc_columns'] = [];
		eval('
			function db_select($q, $where = "", $global = false) {
				if (!str_contains($q, "table_schema = DATABASE()")) {
					throw new \RuntimeException("not scoped to the current database: " . $q);
				}
				if (isset($GLOBALS["__pfdc_mysql"])) {
					return $GLOBALS["__pfdc_mysql"]->query($q); // the real server below; mysqli throws on an error
				}
				foreach ($GLOBALS["__pfdc_columns"] as $column) {
					if (str_contains($q, "column_name = \'$column\'")) {
						return new ArrayIterator([["present" => 1]]);
					}
				}
				return new ArrayIterator([]);
			}
			function db_fetch_array($r) {
				if ($r instanceof \mysqli_result) {
					return $r->fetch_assoc() ?: false;
				}
				$row = $r->current();
				$r->next();
				return $row ?: false;
			}
		');
		require_once self::ROOT . '/includes/opdat_func/poolFilesDuplicateCollapse.php';

		$GLOBALS['__pfdc_columns'] = [];
		self::assertSame('DELETE a FROM pool_files a JOIN pool_files b ON a.filename = b.filename AND (b.id > a.id)', opdatPoolFilesDuplicateCollapseSql('mysqli'));
		$GLOBALS['__pfdc_columns'] = ['manually_edited', 'updated'];
		$full = opdatPoolFilesDuplicateCollapseSql('mysql');
		self::assertSame(
			'DELETE a FROM pool_files a JOIN pool_files b ON a.filename = b.filename AND ((b.manually_edited IS TRUE) > (a.manually_edited IS TRUE)'
			. ' OR ((b.manually_edited IS TRUE) = (a.manually_edited IS TRUE) AND ((b.updated IS NOT NULL AND a.updated IS NULL)'
			. ' OR b.updated > a.updated OR (b.updated <=> a.updated AND b.id > a.id))))',
			$full
		);

		$host = getenv('SALDI_CHAR_MYSQL_HOST');
		if (!$host || !extension_loaded('mysqli')) {
			return; // the statements above are what a MySQL tenant runs; a real server checks them where one is named
		}
		$socket = getenv('SALDI_CHAR_MYSQL_SOCKET') ?: null;
		mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
		$mysql = new mysqli($host, (string) getenv('SALDI_CHAR_MYSQL_USER'), (string) getenv('SALDI_CHAR_MYSQL_PASS'), '', 0, $socket);
		$database = 'pfdc_' . bin2hex(random_bytes(6));
		$mysql->query("CREATE DATABASE $database");
		try {
			$mysql->select_db($database);
			// From here db_select() asks the real server, so the column check reads this database's information_schema.
			$GLOBALS['__pfdc_mysql'] = $mysql;
			$run = static function (array $columns, array $rows) use ($mysql): array {
				$mysql->query('DROP TABLE IF EXISTS pool_files');
				$mysql->query('CREATE TABLE pool_files (id int PRIMARY KEY, filename varchar(255)' . ($columns ? ', ' . implode(', ', $columns) : '') . ')');
				$mysql->query('INSERT INTO pool_files VALUES ' . implode(', ', $rows));
				$mysql->query(opdatPoolFilesDuplicateCollapseSql('mysqli'));
				$mysql->query('CREATE UNIQUE INDEX pool_files_filename_uidx ON pool_files (filename)');
				return array_map('intval', array_column($mysql->query('SELECT id FROM pool_files ORDER BY id')->fetch_all(MYSQLI_ASSOC), 'id'));
			};

			self::assertSame([1, 3], $run(['manually_edited BOOLEAN NOT NULL DEFAULT false', 'updated timestamp NULL DEFAULT NULL'], [
				"(1, 'nets.pdf', true, '2026-12-01 10:00')",
				"(2, 'nets.pdf', false, '2026-12-05 10:00')",
				"(3, 'meta.pdf', false, '2026-12-01 10:00')",
			]), 'the corrected row survives');
			self::assertSame([1, 4, 6], $run(['manually_edited BOOLEAN NOT NULL DEFAULT false', 'updated timestamp NULL DEFAULT NULL'], [
				"(1, 'a.pdf', false, '2026-12-05 10:00')",
				"(2, 'a.pdf', false, '2026-12-01 10:00')",
				"(3, 'b.pdf', false, NULL)",
				"(4, 'b.pdf', false, '2026-12-01 10:00')",
				"(5, 'c.pdf', false, '2026-12-01 10:00')",
				"(6, 'c.pdf', false, '2026-12-01 10:00')",
			]), 'newest updated wins, NULL updated loses, a tie keeps the highest id');
			self::assertSame([1], $run(['updated timestamp NULL DEFAULT NULL'], ["(1, 'a.pdf', '2026-12-05 10:00')", "(2, 'a.pdf', '2026-12-01 10:00')"]));
			self::assertSame([1, 4], $run(['manually_edited BOOLEAN NOT NULL DEFAULT false'], ["(1, 'a.pdf', true)", "(2, 'a.pdf', false)", "(3, 'b.pdf', false)", "(4, 'b.pdf', false)"]));
			self::assertSame([3, 4, 5], $run([], ["(1, 'a.pdf')", "(2, 'a.pdf')", "(3, 'a.pdf')", "(4, NULL)", "(5, NULL)"]), 'rows without a filename are never deleted');
		} finally {
			$mysql->query("DROP DATABASE IF EXISTS $database");
			$mysql->close();
		}
	}
}
