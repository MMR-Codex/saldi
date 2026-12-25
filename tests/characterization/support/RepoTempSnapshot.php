<?php
// tests/characterization/support/RepoTempSnapshot.php
//
// The page scripts write into temp/ in the repository root: temp/<db>/ (logs such as rest_api.log, .ht_select.log,
// .ht_modify.log, barcode images), the navigation file temp/nav_<session>.json, and the shared logs temp/.ht_*.log and
// temp/<master db>/.ht_*.log. temp/ is not in git, so a clean checkout has none, and a page that fopen()s a log in
// temp/<db>/ fails without it.
//
// take() makes temp/ and temp/<test db>/ when they are missing and notes which of the paths below existed. restore()
// removes only what this test owns, and only when take() did not find it:
// - temp/<test db>/ with everything in it: the database is this class's own (its name carries the test database's
//   UUID), so nothing else writes there;
// - temp/nav_<session>.json of the test session;
// - when take() made temp/ itself (a checkout without temp/): the shared logs .ht_select.log, .ht_online.log and
//   .ht_modify.log in temp/ and temp/<master db>/ that the requests created, then temp/<master db>/ and temp/ if they
//   are empty. Anything else is left, also a file another process or tenant writes while the test runs.
// Nothing is suppressed: a path that cannot be removed is reported by PHP.
//
// History:
// 20261225 CL/MMR SST-1253 Created for VariantExportTest, RentalOrderVariantTextTest and ProductCardNewVariantTest.

final class RepoTempSnapshot
{
	private const SHARED_LOGS = array('.ht_select.log', '.ht_online.log', '.ht_modify.log');

	private string $root;
	private bool $madeRoot = false;
	private bool $madeDbDir = false;
	private bool $hadNavFile = false;
	private bool $hadMasterDir = false;
	/** @var array<string, bool> shared log path => existed at take() */
	private array $hadSharedLog = array();

	private function __construct(string $root)
	{
		$this->root = $root;
	}

	/**
	 * @param string|null $root the temp/ folder; null = temp/ in the repository root (RepoTempSnapshotTest passes its own)
	 */
	public static function take(?string $root = null): self
	{
		$snapshot = new self($root ?? CharacterizationEnv::repoRoot() . '/temp');
		foreach (array(CharacterizationEnv::testDb(), CharacterizationEnv::masterDb()) as $db) {
			if (!preg_match('/^[A-Za-z0-9_]+$/', $db)) {
				throw new RuntimeException("unsafe temp folder name: $db");
			}
		}
		if (!is_dir($snapshot->root)) {
			mkdir($snapshot->root, 0700);
			$snapshot->madeRoot = true;
		}
		$snapshot->hadNavFile = file_exists($snapshot->navFile());
		$snapshot->hadMasterDir = is_dir($snapshot->masterDir());
		foreach ($snapshot->sharedLogs() as $log) {
			$snapshot->hadSharedLog[$log] = file_exists($log);
		}
		if (!is_dir($snapshot->dbDir())) {
			mkdir($snapshot->dbDir(), 0700);
			$snapshot->madeDbDir = true;
		}
		return $snapshot;
	}

	public function restore(): void
	{
		if ($this->madeDbDir && is_dir($this->dbDir())) {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($this->dbDir(), FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ($items as $item) {
				if ($item->isDir() && !$item->isLink()) {
					rmdir($item->getPathname());
				} else {
					unlink($item->getPathname());
				}
			}
			rmdir($this->dbDir());
		}
		if (!$this->hadNavFile && file_exists($this->navFile())) {
			unlink($this->navFile());
		}
		if (!$this->madeRoot) {
			return; // the checkout's own temp/: its shared logs are not this test's
		}
		foreach ($this->hadSharedLog as $log => $existed) {
			if (!$existed && file_exists($log)) {
				unlink($log);
			}
		}
		foreach (array($this->hadMasterDir ? null : $this->masterDir(), $this->root) as $dir) {
			if ($dir !== null && is_dir($dir) && count((array) scandir($dir)) === 2) { // only . and ..: nothing else wrote there
				rmdir($dir);
			}
		}
	}

	private function dbDir(): string
	{
		return $this->root . '/' . CharacterizationEnv::testDb();
	}

	private function masterDir(): string
	{
		return $this->root . '/' . CharacterizationEnv::masterDb();
	}

	/** includes/stdFunc/navStack.php: temp/nav_<session id>.json */
	private function navFile(): string
	{
		return $this->root . '/nav_' . preg_replace('/[^a-zA-Z0-9]/', '', CharacterizationEnv::sessionId()) . '.json';
	}

	/** @return list<string> */
	private function sharedLogs(): array
	{
		$out = array();
		foreach (array($this->root, $this->masterDir()) as $dir) {
			foreach (self::SHARED_LOGS as $name) {
				$out[] = $dir . '/' . $name;
			}
		}
		return $out;
	}
}
