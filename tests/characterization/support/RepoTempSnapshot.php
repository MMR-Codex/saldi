<?php
// tests/characterization/support/RepoTempSnapshot.php
//
// The page scripts write into temp/ in the repository root (the export file, temp/<db>/ logs such as rest_api.log,
// .ht_select.log and .ht_online.log, the navigation file nav_<session>.json). temp/ is not in git, so a clean checkout
// has none, and a page that fopen()s a log there fails without it.
//
// take() notes every path under temp/ that exists, then makes temp/ and the given folders under it. restore() removes
// every path that was not there before, deepest first, and temp/ itself when the snapshot made it. Files that were
// there before are kept (a page may have appended to a log). Nothing is suppressed: a path that cannot be removed is
// reported by PHP.
//
// History:
// 20261225 CL/MMR SST-1253 Created for VariantExportTest, RentalOrderVariantTextTest and ProductCardNewVariantTest.

final class RepoTempSnapshot
{
	/** @var array<string, true> paths under temp/ before the test */
	private array $before = array();
	private bool $madeRoot = false;

	private function __construct(private string $root)
	{
	}

	/**
	 * @param list<string> $folders folders under temp/ the pages need, e.g. the tenant's database name
	 */
	public static function take(array $folders): self
	{
		$snapshot = new self(CharacterizationEnv::repoRoot() . '/temp');
		if (is_dir($snapshot->root)) {
			foreach ($snapshot->paths() as $path) {
				$snapshot->before[$path] = true;
			}
		} else {
			mkdir($snapshot->root, 0700);
			$snapshot->madeRoot = true;
		}
		foreach ($folders as $folder) {
			if (!preg_match('/^[A-Za-z0-9_]+$/', $folder)) {
				throw new RuntimeException("unsafe temp folder name: $folder");
			}
			if (!is_dir($snapshot->root . '/' . $folder)) {
				mkdir($snapshot->root . '/' . $folder, 0700);
			}
		}
		return $snapshot;
	}

	public function restore(): void
	{
		if (!is_dir($this->root)) {
			return;
		}
		foreach ($this->paths() as $path) { // children before their folder
			if (isset($this->before[$path])) {
				continue;
			}
			if (is_dir($path) && !is_link($path)) {
				rmdir($path);
			} else {
				unlink($path);
			}
		}
		if ($this->madeRoot) {
			rmdir($this->root);
		}
	}

	/** @return list<string> every path under temp/, deepest first */
	private function paths(): array
	{
		$out = array();
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($items as $item) {
			$out[] = $item->getPathname();
		}
		return $out;
	}
}
