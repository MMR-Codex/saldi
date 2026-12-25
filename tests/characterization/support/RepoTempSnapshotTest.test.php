<?php
// tests/characterization/support/RepoTempSnapshotTest.test.php
//
// RepoTempSnapshot (support/RepoTempSnapshot.php) cleans up after the page tests that write into temp/. It must remove
// only what the test owns: temp/<test db>/, the test session's navigation file and, on a checkout that had no temp/,
// the shared logs the requests created. A file another tenant or process writes into temp/ while the test runs, and
// every file that was there before, stay as they are.
//
// Each case works in its own folder under the system temp directory, never in the repository's temp/.
//
// History:
// 20261225 CL/MMR SST-1253 Created.

require_once __DIR__ . '/CharacterizationTestCase.php';
require_once __DIR__ . '/RepoTempSnapshot.php';

final class RepoTempSnapshotTest extends CharacterizationTestCase
{
	private string $base = '';

	protected function setUp(): void
	{
		$this->base = sys_get_temp_dir() . '/repotempsnapshot_' . bin2hex(random_bytes(6));
		mkdir($this->base, 0700);
	}

	protected function tearDown(): void
	{
		if ($this->base !== '' && is_dir($this->base)) {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($this->base, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ($items as $item) {
				$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
			}
			rmdir($this->base);
		}
	}

	private static function navName(): string
	{
		return 'nav_' . preg_replace('/[^a-zA-Z0-9]/', '', CharacterizationEnv::sessionId()) . '.json';
	}

	/** What a page request writes: the test database's logs, the navigation file and the shared logs. */
	private static function writeLikeAPage(string $root): void
	{
		$db = $root . '/' . CharacterizationEnv::testDb();
		file_put_contents($db . '/rest_api.log', "log\n");
		mkdir($db . '/sub');
		file_put_contents($db . '/sub/chartest1.svg', '<svg/>');
		file_put_contents($root . '/' . self::navName(), '[]');
		file_put_contents($root . '/.ht_select.log', "select\n", FILE_APPEND);
		file_put_contents($root . '/.ht_online.log', "online\n", FILE_APPEND);
		if (!is_dir($root . '/' . CharacterizationEnv::masterDb())) {
			mkdir($root . '/' . CharacterizationEnv::masterDb());
		}
		file_put_contents($root . '/' . CharacterizationEnv::masterDb() . '/.ht_select.log', "select\n", FILE_APPEND);
	}

	/** Another tenant's request, or another process, writing while the test runs. */
	private static function writeLikeAnotherTenant(string $root): string
	{
		if (!is_dir($root . '/tother_1')) {
			mkdir($root . '/tother_1');
		}
		file_put_contents($root . '/tother_1/parallel.csv', "theirs\n");
		return $root . '/tother_1/parallel.csv';
	}

	public function testACheckoutWithoutTempKeepsAFileAnotherTenantWroteMeanwhile(): void
	{
		$root = $this->base . '/temp';
		$snapshot = RepoTempSnapshot::take($root);
		$this->assertDirectoryExists($root . '/' . CharacterizationEnv::testDb(), 'take() makes the folder the pages need');
		self::writeLikeAPage($root);
		$theirs = self::writeLikeAnotherTenant($root);

		$snapshot->restore();

		$this->assertSame("theirs\n", file_get_contents($theirs), "another tenant's file is not touched");
		$this->assertDirectoryDoesNotExist($root . '/' . CharacterizationEnv::testDb());
		$this->assertFileDoesNotExist($root . '/' . self::navName());
		$this->assertFileDoesNotExist($root . '/.ht_select.log');
		$this->assertFileDoesNotExist($root . '/.ht_online.log');
		$this->assertDirectoryDoesNotExist($root . '/' . CharacterizationEnv::masterDb(), 'the master folder it made is empty again');
		$this->assertDirectoryExists($root, 'temp/ stays while another file is in it');
	}

	public function testACheckoutWithoutTempHasNoTempAfterwards(): void
	{
		$root = $this->base . '/temp';
		$snapshot = RepoTempSnapshot::take($root);
		self::writeLikeAPage($root);

		$snapshot->restore();

		$this->assertDirectoryDoesNotExist($root);
	}

	public function testASeededCheckoutKeepsWhatWasThereAndWhatOthersWrite(): void
	{
		$root = $this->base . '/temp';
		mkdir($root);
		file_put_contents($root . '/variantvarer.csv', "SEED\r\n");
		file_put_contents($root . '/keep.txt', "keep\n");
		file_put_contents($root . '/.ht_select.log', "old\n");
		mkdir($root . '/' . CharacterizationEnv::masterDb());
		$snapshot = RepoTempSnapshot::take($root);
		self::writeLikeAPage($root);
		$theirs = self::writeLikeAnotherTenant($root);

		$snapshot->restore();

		$this->assertSame("SEED\r\n", file_get_contents($root . '/variantvarer.csv'));
		$this->assertSame("keep\n", file_get_contents($root . '/keep.txt'));
		$this->assertSame("theirs\n", file_get_contents($theirs));
		$this->assertStringStartsWith("old\n", (string) file_get_contents($root . '/.ht_select.log'), 'a shared log that was there stays');
		$this->assertFileExists($root . '/.ht_online.log', "the checkout's own temp/: its shared logs are left");
		$this->assertDirectoryExists($root . '/' . CharacterizationEnv::masterDb());
		$this->assertDirectoryDoesNotExist($root . '/' . CharacterizationEnv::testDb(), "the test database's folder is the test's own");
		$this->assertFileDoesNotExist($root . '/' . self::navName());
	}

	public function testAFolderForTheTestDatabaseThatWasThereIsKept(): void
	{
		$root = $this->base . '/temp';
		mkdir($root);
		mkdir($root . '/' . CharacterizationEnv::testDb());
		file_put_contents($root . '/' . CharacterizationEnv::testDb() . '/before.log', "before\n");
		$snapshot = RepoTempSnapshot::take($root);
		self::writeLikeAPage($root);

		$snapshot->restore();

		$this->assertSame("before\n", file_get_contents($root . '/' . CharacterizationEnv::testDb() . '/before.log'));
	}
}
