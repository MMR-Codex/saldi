<?php

declare(strict_types=1);

namespace BilagFileHandlingFixture {

	/** Thrown where the page ends the request (exit), so the test can go on. */
	final class Finished extends \RuntimeException {}

	/** What the page functions did that the test checks afterwards. */
	final class State
	{
		/** @var string[] Every command line the page handed to system()/exec()/shell_exec()/passthru(). */
		public static array $shell = array();
		/** @var string[] Every write query. */
		public static array $writes = array();
		/** grupper.box6 for art='bilag': 'on' = vouchers kept by Saldi, '' = the customer's own FTP. */
		public static string $box6 = 'on';
		/** @var array<int, string[]> The command lists handed to ncftpRun(); no FTP server is contacted. */
		public static array $ftp = array();
	}

	// Shell calls are recorded, never run.
	function system($command, &$code = null)
	{
		State::$shell[] = (string) $command;
		$code = 0;
		return '';
	}
	function exec($command, &$output = null, &$code = null)
	{
		State::$shell[] = (string) $command;
		$output = array();
		$code = 0;
		return '';
	}
	function shell_exec($command)
	{
		State::$shell[] = (string) $command;
		return '';
	}
	function passthru($command, &$code = null)
	{
		State::$shell[] = (string) $command;
		$code = 0;
		return null;
	}
	// Image tools are recorded, never run.
	// External FTP: the commands are recorded and the file a «get» asks for is written into the work folder.
	function ncftpRun($host, $user, $pass, $commands, $workDir, $logFile, $appendLog = false)
	{
		State::$ftp[] = $commands;
		foreach ($commands as $command) {
			if (strpos($command, 'get ') === 0) file_put_contents($workDir . '/' . substr($command, 4), '%PDF-1.4 from ftp');
		}
		return true;
	}

	function db_select($sql, $where) { return (string) $sql; }
	function db_fetch_array($sql)
	{
		if (strpos((string) $sql, "from grupper where art='bilag'") !== false) {
			return array('box1' => 'ftp.example.invalid', 'box2' => 'ftpuser', 'box3' => 'ftpsecret', 'box4' => 'kassebilag', 'box5' => 'dokumenter', 'box6' => State::$box6, 'box7' => '');
		}
		if (strpos((string) $sql, 'max(bilag)') !== false) return array('bilag' => 0);
		if (strpos((string) $sql, 'select bogfort') !== false) return array('bogfort' => '-');
		if (strpos((string) $sql, 'select dokument') !== false) return array('dokument' => '');
		if (strpos((string) $sql, 'select id from kassekladde') !== false) {
			// Row 3 is found only by a lookup with the voucher number, timestamp and journal of the last insert.
			$inserts = preg_grep('/^insert into kassekladde \\(bilag,beskrivelse,kladde_id\\)/', State::$writes);
			if (!$inserts || !preg_match("/values \\('([^']*)','([^']*)','([^']*)'\\)/", (string) end($inserts), $v)) return false;
			$match = strpos((string) $sql, "bilag='$v[1]'") !== false && strpos((string) $sql, "beskrivelse='$v[2]'") !== false && strpos((string) $sql, "kladde_id='$v[3]'") !== false;
			return $match ? array('id' => 3) : false;
		}
		return array('bilag' => 0, 'transdate' => '2026-12-04', 'beskrivelse' => '', 'd_type' => 'F', 'debet' => 0, 'k_type' => 'F', 'kredit' => 0, 'faktura' => '', 'amount' => 0, 'kladde_id' => 9);
	}
	function db_modify($sql, $where)
	{
		State::$writes[] = (string) $sql;
		return true;
	}
	function db_escape_string($value) { return str_replace("'", "''", (string) $value); }
	function findtekst($key, $language) { return 'tekst ' . $key; }
	function dkdato($date) { return (string) $date; }
	function usdate($date) { return (string) $date; }
	function dkdecimal($value) { return (string) $value; }
	function usdecimal($value) { return (string) $value; }
	function alert($text) {}
	function tekstboks($text) { return ''; }

	/**
	 * Loads the named functions of includes/bilag.php into this namespace, with exit turned into Finished and
	 * __DIR__ turned into the page's own folder.
	 *
	 * @param string $file The page file.
	 * @param string[] $names The functions to load.
	 * @return void
	 */
	function load(string $file, array $names): void
	{
		$tokens = token_get_all((string) file_get_contents($file));
		$dir = var_export(dirname((string) realpath($file)), true);
		$count = count($tokens);
		for ($i = 0; $i < $count; $i++) {
			if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
			$j = $i + 1;
			while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
			if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || !in_array($tokens[$j][1], $names, true)) continue;
			$source = '';
			$depth = 0;
			$opened = false;
			for ($k = $i; $k < $count; $k++) {
				$text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
				if (is_array($tokens[$k]) && $tokens[$k][0] === T_EXIT) $text = 'throw new Finished()';
				if (is_array($tokens[$k]) && $tokens[$k][0] === T_DIR) $text = $dir;
				$source .= $text;
				if ($text === '{' || (is_array($tokens[$k]) && in_array($tokens[$k][0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
					$depth++;
					$opened = true;
				} elseif ($text === '}') {
					$depth--;
					if ($opened && $depth === 0) break;
				}
			}
			eval('namespace ' . __NAMESPACE__ . '; ' . $source);
			$i = $k;
		}
	}
}

namespace {

	use BilagFileHandlingFixture\Finished;
	use BilagFileHandlingFixture\State;
	use PHPUnit\Framework\Attributes\DataProvider;
	use PHPUnit\Framework\TestCase;

	require_once __DIR__ . '/../../includes/std_func.php';
	if (is_file(__DIR__ . '/../../includes/bilagFileFunc.php')) {
		require_once __DIR__ . '/../../includes/bilagFileFunc.php';
	}

	/**
	 * SST-1080: the old voucher pool page (includes/bilag.php, «Kassebilag») handles the pool folder with PHP
	 * file functions only. Its functions run here against a synthetic folder tree in a temp folder, with every
	 * shell call recorded instead of run: a file name from the request never reaches a command line, «Slet»
	 * only removes a file of this regnskab's pool (and its .desc), and the other pool actions work as before.
	 *
	 * History:
	 * 20261204 CL/MMR Created (SST-1080).
	 * 20261207 CL/MMR Slet and Ret filnavn with a different name in the address than in the form; a refused Ret filnavn.
	 *                 Indsæt and its own .desc; the new-line lookup must match the insert; the CSRF check is read from code only (SST-1080).
	 *                 An image is not converted onto an existing pdf or a name taken by a link (SST-1080).
	 * 20261210 CL/MMR vis_bilag keeps a name with ", $ or ` for the copy, also from external FTP (stub ncftpRun()); __DIR__ in the loaded functions is includes/ (SST-1080).
	 * 20261211 CL/MMR A pool request for another kilde is refused (bilagPoolRefused()) before any action; the temp copy removes a dangling link (SST-1080).
	 *                 The temp copy also clears hidden names and is not written when its name cannot be cleared or the folder is a link (SST-1080).
	 *                 A read-only temp folder: no copy, nothing changed, no PHP warning (checked with a scoped handler, no @) (SST-1080).
	 * 20261214 CL/MMR The read-only temp folder part runs only where chmod 0555 makes the folder unwritable; root in the CI container still writes there (SST-1080).
	 * 20261219 CL/MMR The fake convert writes to its last argument (pdf: prefix) and can fail in several ways (convert-mode); a failed conversion keeps the image byte for byte and leaves no pdf,
	 *                 a pdf that appears during the conversion is kept, a large image is shrunk by convert (no mogrify), and the Bilagspulje uses the same helper (SST-1085).
	 *                 The one-line stubs with several statements are split, one statement per line (php-statements guardrail from master).
	 *                 Codex round 1: the fake convert writes a pdf a reader opens (wholePdf()); a pdf that only looks like one (unreadable) and an image
	 *                 replaced during the conversion (swap) keep the image; the pdf check walks xref, trailer, catalogue and page tree; only a taken name is silent (SST-1085).
	 *                 Codex round 2: wholePdf() draws an image on every page; bin/gs is the real Ghostscript when there is one; wrong generations, a missing page,
	 *                 an image that cannot be drawn and a page that draws nothing keep the image; a whole multi-page pdf converts only when gs confirms it (SST-1085).
	 * 20261223 CL/MMR Codex round 3: convert gets -compress (JPEG for a jpg, Zip otherwise); image data that stops early (Flate or JPEG, also with fitted /Length,
	 *                 zero padding or an EOI after the cut), an encoding or colour space the check does not decode, an inline image and an image outside the
	 *                 table keep the image; whole Flate and JPEG data still convert; the JPEG and ASCII85 decoders and ICC profiles are checked directly (SST-1085).
	 * 20261224 CL/MMR Codex round 4: a page that draws only a text label (also on the second page), a draw turned into a comment, a box painted over the image or an image
	 *                 shrunk to a dot keeps the image; the page content is read token by token (testThePageContentMustDrawAnImage) (SST-1085).
	 *                 Codex round 5: a crop box that hides the image (also on page 2 only, or inherited from the tree), an annotation, optional content, a flattening
	 *                 /Decode and a colour-key mask keep the image (SST-1085).
	 */
	final class bilagFileHandling extends TestCase
	{
		private const DB = 'bilagtest';

		/** Whether bin/gs is the real Ghostscript (/usr/bin/gs) rather than the stand-in (SST-1085). */
		private static bool $realGs = false;

		private static bool $loaded = false;
		/** Voucher number and focus field the page passes on in its links (bilag and fokus from the request). */
		private string $bilag = '';
		private string $fokus = '';
		private string $root = '';
		private string $cwd = '';
		/** @var array<string, mixed> */
		private array $savedGlobals = array();

		public static function setUpBeforeClass(): void
		{
			if (!self::$loaded) {
				\BilagFileHandlingFixture\load(__DIR__ . '/../../includes/bilag.php', array('upload', 'upload_bilag', 'vis_bilag', 'gennemse'));
				self::$loaded = true;
			}
		}

		protected function setUp(): void
		{
			State::$shell = State::$writes = State::$ftp = array();
			State::$box6 = 'on';
			$this->root = sys_get_temp_dir() . '/bilagFileHandling_' . bin2hex(random_bytes(4));
			foreach (array('includes', 'documents/' . self::DB . '/pulje', 'documents/naboregnskab/pulje', 'temp/' . self::DB, 'outside') as $dir) {
				mkdir($this->root . '/' . $dir, 0777, true);
			}
			file_put_contents($this->root . '/outside/keep.txt', 'not part of any pool');
			file_put_contents($this->root . '/documents/naboregnskab/pulje/nabo.pdf', '%PDF-1.4 other regnskab');
			$this->cwd = (string) getcwd();
			chdir($this->root . '/includes');
			foreach (array('db', 'exec_path', 'bruger_id', 'sprog_id', 'charset') as $name) {
				$this->savedGlobals[$name] = $GLOBALS[$name] ?? null;
			}
			$GLOBALS['db'] = self::DB;
			// Fake mogrify/convert: write their arguments (one per line) next to themselves. convert writes to its last
			// argument (without a pdf: prefix): a small whole pdf when the file "convert-works" is there, else what the
			// file "convert-mode" says (SST-1085: partial = a cut-off pdf and status 1, truncated = a cut-off pdf and
			// status 0, notpdf = other bytes and status 0, unreadable = header, page token and %%EOF but no xref or
			// trailer, status 0, fail = nothing and status 1, race:<name> = another pdf appears under <name> while convert
			// runs, then a whole pdf, swap = the image is replaced by another file (rename) while convert runs, then a
			// whole pdf). Without either it writes nothing and ends with status 0. A whole pdf is bin/whole.pdf (wholePdf()).
			mkdir($this->root . '/bin');
			file_put_contents($this->root . '/bin/whole.pdf', self::wholePdf());
			foreach (array('mogrify', 'convert') as $tool) {
				$script = "#!/bin/sh\ndir=\$(dirname \"\$0\")\nfor a in \"\$@\"; do printf '%s\\n' \"\$a\"; done >> \"\$dir/$tool.args\"\n";
				if ($tool === 'convert') {
					$script .= "for last in \"\$@\"; do :; done\nout=\${last#pdf:}\nmode=''\n[ -f \"\$dir/convert-mode\" ] && mode=\$(cat \"\$dir/convert-mode\")\n[ -f \"\$dir/convert-works\" ] && mode=works\n"
						. "whole() { cat \"\$dir/whole.pdf\" > \"\$out\"; }\n"
						. "case \"\$mode\" in\n"
						. "works) whole; exit 0 ;;\n"
						. "partial) printf '%%PDF-1.4\\n1 0 obj\\n<< /Type /Page >>\\nstream cut off here' > \"\$out\"; exit 1 ;;\n"
						. "truncated) printf '%%PDF-1.4\\n1 0 obj\\n<< /Type /Page >>\\nstream cut off here' > \"\$out\"; exit 0 ;;\n"
						. "notpdf) printf 'GIF89a not a pdf at all, but long enough to pass a size test' > \"\$out\"; exit 0 ;;\n"
						. "unreadable) printf '%%PDF-1.4\\n1 0 obj\\n<< /Type /Page >>\\nendobj\\n%%%%EOF\\n' > \"\$out\"; exit 0 ;;\n"
						. "swap) printf 'another image' > \"\$dir/swap.tmp\"; mv \"\$dir/swap.tmp\" \"\$1\"; whole; exit 0 ;;\n"
						. "fail) exit 1 ;;\n"
						. "race:*) printf '%%PDF-1.4 written by another request\\n' > \"\$(dirname \"\$out\")/\${mode#race:}\"; whole; exit 0 ;;\n"
						. "esac\nexit 0\n";
				}
				file_put_contents($this->root . '/bin/' . $tool, $script);
				chmod($this->root . '/bin/' . $tool, 0755);
			}
			// SST-1085: the pdf check draws the pages with Ghostscript from exec_path. The real gs when there is one (the
			// Docker image has it); otherwise a stand-in that only reports one drawn page per /Type /Page.
			self::$realGs = is_executable('/usr/bin/gs');
			if (self::$realGs) {
				symlink('/usr/bin/gs', $this->root . '/bin/gs');
			} else {
				file_put_contents($this->root . '/bin/gs', "#!/bin/sh\nfor last in \"\$@\"; do :; done\ngrep -a -o '/Type /Page[^s]' \"\$last\" | while read -r page; do echo '%%BoundingBox: 0 0 20 20' >&2; done\nexit 0\n");
				chmod($this->root . '/bin/gs', 0755);
			}
			$GLOBALS['exec_path'] = $this->root . '/bin';
			$GLOBALS['bruger_id'] = 1;
			$GLOBALS['sprog_id'] = 1;
			$GLOBALS['charset'] = 'UTF-8';
			$_GET = $_POST = $_SESSION = array();
			$_SESSION['csrf_token'] = 'synthetic-token';
			$_SERVER['SERVER_NAME'] = 'localhost';
			$_SERVER['PHP_SELF'] = '/saldi/includes/bilag.php';
			$_SERVER['HTTPS'] = '';
		}

		protected function tearDown(): void
		{
			chdir($this->cwd);
			foreach ($this->savedGlobals as $name => $value) {
				$GLOBALS[$name] = $value;
			}
			$_GET = $_POST = $_SESSION = array();
			if ($this->root === '' || !is_dir($this->root)) return;
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ($items as $item) {
				($item->isDir() && !$item->isLink()) ? rmdir($item->getPathname()) : unlink($item->getPathname());
			}
			rmdir($this->root);
		}

		private function pool(string $name = ''): string
		{
			return $this->root . '/documents/' . self::DB . '/pulje' . ($name !== '' ? '/' . $name : '');
		}

		/** Runs a page function until it ends the request, and returns what it printed. */
		private function runPage(callable $call): string
		{
			ob_start();
			try {
				$call();
			} catch (Finished $e) {
			} finally {
				$output = (string) ob_get_clean();
			}
			return $output;
		}

		private function browse(string $puljefil = ''): string
		{
			return $this->runPage(function () use ($puljefil) {
				\BilagFileHandlingFixture\gennemse(9, 'kassekladde', 0, $this->bilag, $this->fokus, '', $puljefil, 'documents', bilagPostedFields($_POST));
			});
		}

		private function assertNoShell(): void
		{
			$this->assertSame(array(), State::$shell, 'no command line is built: ' . implode(' | ', State::$shell));
		}

		private function assertOutsideUntouched(): void
		{
			$this->assertFileExists($this->root . '/outside/keep.txt');
			$this->assertFileExists($this->root . '/documents/naboregnskab/pulje/nabo.pdf');
		}

		public function testSletRemovesThePoolFileAndItsDesc(): void
		{
			file_put_contents($this->pool('faktura_1.pdf'), '%PDF-1.4');
			file_put_contents($this->pool('faktura_1.desc'), "bilag: 4\n");
			file_put_contents($this->pool('faktura_2.pdf'), '%PDF-1.4');
			$_POST = array('unlink' => 'Slet', 'puljefil' => 'faktura_1.pdf', 'unlinkFile' => '../documents/' . self::DB . '/pulje/faktura_1.pdf', 'descfil' => '../documents/' . self::DB . '/pulje/faktura_1..desc', 'csrf_token' => 'synthetic-token');
			$this->browse('faktura_1.pdf');
			$this->assertNoShell();
			$this->assertFileDoesNotExist($this->pool('faktura_1.pdf'));
			$this->assertFileDoesNotExist($this->pool('faktura_1.desc'));
			$this->assertFileExists($this->pool('faktura_2.pdf'));
		}

		/** @return array<string, array{array<string, string>}> */
		public static function sletOutsideThePool(): array
		{
			return array(
				'relative path in every field' => array(array('puljefil' => '../outside/keep.txt', 'unlinkFile' => '../outside/keep.txt', 'descfil' => '../../outside/keep.txt')),
				'other regnskab' => array(array('puljefil' => '../naboregnskab/pulje/nabo.pdf', 'unlinkFile' => '../documents/naboregnskab/pulje/nabo.pdf', 'descfil' => '../../naboregnskab/pulje/nabo.pdf')),
				'absolute path, no puljefil' => array(array('unlinkFile' => '{root}/outside/keep.txt')),
			);
		}

		/**
		 * @param array<string, string> $fields
		 */
		#[DataProvider('sletOutsideThePool')]
		public function testSletOnlyReachesThisRegnskabsPool(array $fields): void
		{
			file_put_contents($this->pool('faktura_1.pdf'), '%PDF-1.4');
			foreach ($fields as $key => $value) {
				$fields[$key] = str_replace('{root}', $this->root, $value);
			}
			$_POST = array('unlink' => 'Slet', 'csrf_token' => 'synthetic-token') + $fields;
			$this->browse();
			$this->assertNoShell();
			$this->assertOutsideUntouched();
			$this->assertFileExists($this->pool('faktura_1.pdf'));
		}

		public function testGennemseCopiesTheChosenFileWithoutAShell(): void
		{
			file_put_contents($this->pool("kunde's_faktura;2.pdf"), '%PDF-1.4');
			$output = $this->browse("kunde's_faktura;2.pdf");
			$this->assertNoShell();
			$this->assertFileExists($this->root . '/temp/' . self::DB . "/pulje/kunde's_faktura;2.pdf");
			$this->assertStringContainsString('name="csrf_token" value="synthetic-token"', $output);
		}

		public function testGennemseRefusesAPuljefilOutsideThePool(): void
		{
			file_put_contents($this->pool('faktura_1.pdf'), '%PDF-1.4');
			$this->browse('../../../outside/keep.txt');
			$this->assertNoShell();
			$this->assertOutsideUntouched();
			$this->assertFileDoesNotExist($this->root . '/temp/' . self::DB . '/pulje/keep.txt');
		}

		public function testGennemseRenamesFileNamesWithoutAShell(): void
		{
			file_put_contents($this->pool('kvittering æ (1).pdf'), '%PDF-1.4');
			file_put_contents($this->pool('scan'), '%PDF-1.4');
			$this->browse('scan');
			$this->assertNoShell();
			$this->assertFileExists($this->pool('scan.pdf'));
			$this->assertFileExists($this->pool('kvittering_æ_(1).pdf'));
			$this->browse('kvittering_æ_(1).pdf');
			$this->assertNoShell();
			$this->assertFileExists($this->pool('kvittering_ae__1_.pdf'));
		}

		public function testGennemseConvertsImagesWithArgumentsNotACommandLine(): void
		{
			touch($this->root . '/bin/convert-works');
			file_put_contents($this->pool("foto 'a'.jpg"), 'jpeg bytes');
			$output = $this->browse("foto_'a'.jpg");
			$this->assertNoShell();
			$pool = '../documents/' . self::DB . '/pulje';
			$this->assertMatchesRegularExpression('#^' . preg_quote("$pool/foto_'a'.jpg\n-compress\nJPEG\npdf:$pool/.", '#') . '[0-9a-f]{16}\.convert\n$#', (string) file_get_contents($this->root . '/bin/convert.args'));
			$this->assertFileExists($this->pool("foto_'a'.pdf"));
			$this->assertFileDoesNotExist($this->pool("foto_'a'.jpg"));
			$this->assertStringContainsString('name="puljefil" value="foto_&#039;a&#039;.pdf"', $output);
		}

		public function testAConversionWithoutOutputKeepsTheImage(): void
		{
			file_put_contents($this->pool('scan.jpg'), 'jpeg bytes');
			$output = $this->browse('scan.jpg');
			$this->assertFileExists($this->root . '/bin/convert.args');
			$this->assertFileExists($this->pool('scan.jpg'));
			$this->assertFileDoesNotExist($this->pool('scan.pdf'));
			$this->assertStringContainsString('name="puljefil" value="scan.jpg"', $output);
		}

		public function testALargeImageIsShrunkWithArguments(): void
		{
			touch($this->root . '/bin/convert-works');
			file_put_contents($this->pool('stor.jpg'), str_repeat('jpeg bytes ', 60000));
			$this->browse('stor.jpg');
			$pool = '../documents/' . self::DB . '/pulje';
			// SST-1085: convert shrinks while it converts; mogrify never changes the original in place.
			$this->assertFileDoesNotExist($this->root . '/bin/mogrify.args');
			$this->assertMatchesRegularExpression('#^' . preg_quote("$pool/stor.jpg\n-resize\n76%\n-compress\nJPEG\npdf:$pool/.", '#') . '[0-9a-f]{16}\.convert\n$#', (string) file_get_contents($this->root . '/bin/convert.args'));
			$this->assertFileExists($this->pool('stor.pdf'));
			$this->assertFileDoesNotExist($this->pool('stor.jpg'));
		}

		/** @return array<string, array{string, bool}> */
		public static function failedConversions(): array
		{
			return array(
				'cut-off pdf, status 1' => array('partial', false),
				'cut-off pdf, status 0' => array('truncated', false),
				'not a pdf, status 0' => array('notpdf', false),
				'nothing, status 1' => array('fail', false),
				'header, page and %%EOF but no xref, status 0' => array('unreadable', false),
				'header, page and %%EOF but no xref, status 0, large image' => array('unreadable', true),
				'cut-off pdf, status 1, large image' => array('partial', true),
				'nothing, status 1, large image' => array('fail', true),
			);
		}

		/**
		 * SST-1085: a conversion that fails (status not 0, or no whole pdf) leaves the image byte for byte as it was,
		 * leaves no pdf and no temporary file, and the page shows the image without reloading.
		 */
		#[DataProvider('failedConversions')]
		public function testAFailedConversionKeepsTheImageAndLeavesNoPdf(string $mode, bool $large): void
		{
			file_put_contents($this->root . '/bin/convert-mode', $mode);
			$bytes = $large ? str_repeat('jpeg bytes ', 60000) : 'jpeg bytes';
			file_put_contents($this->pool('scan.jpg'), $bytes);
			$output = $this->browse('scan.jpg');
			$this->assertFileExists($this->root . '/bin/convert.args');
			$this->assertFileDoesNotExist($this->root . '/bin/mogrify.args');
			$this->assertSame($bytes, file_get_contents($this->pool('scan.jpg')));
			$this->assertSame(array('scan.jpg'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertStringContainsString('name="puljefil" value="scan.jpg"', $output);
			$this->assertStringNotContainsString('http-equiv="refresh"', $output);
		}

		/**
		 * SST-1085: a pdf with the same name that appears while convert runs (another request) is kept, and so is the
		 * image; the new pdf is not published over it.
		 */
		public function testAPdfThatAppearsDuringTheConversionIsNotReplaced(): void
		{
			file_put_contents($this->root . '/bin/convert-mode', 'race:scan.pdf');
			file_put_contents($this->pool('scan.jpg'), 'jpeg bytes');
			$output = $this->browse('scan.jpg');
			$this->assertSame('jpeg bytes', file_get_contents($this->pool('scan.jpg')));
			$this->assertSame("%PDF-1.4 written by another request\n", file_get_contents($this->pool('scan.pdf')));
			$this->assertSame(array('scan.jpg', 'scan.pdf'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertStringNotContainsString('http-equiv="refresh"', $output);
		}

		/** SST-1085: a successful conversion works as before: the checked pdf is in the pool, the image and the temporary file are gone. */
		public function testASuccessfulConversionLeavesOnlyThePdf(): void
		{
			touch($this->root . '/bin/convert-works');
			file_put_contents($this->pool('scan.png'), 'png bytes');
			$output = $this->browse('scan.png');
			$this->assertSame(array('scan.pdf'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertStringStartsWith('%PDF-1.4', (string) file_get_contents($this->pool('scan.pdf')));
			$this->assertStringContainsString('http-equiv="refresh"', $output);
		}

		/**
		 * SST-1085: the same helper for the Bilagspulje (includes/docsIncludes/docPool.php), called directly: the pool
		 * is given as the page gives it ("<docFolder>/<db>/pulje"), and an existing pdf keeps both files unchanged even
		 * when the conversion would succeed.
		 */
		public function testConvertImageHelperRefusesAnExistingPdfAndChecksTheResult(): void
		{
			$this->assertTrue(function_exists('bilagPoolConvertImage'), 'includes/bilagFileFunc.php defines bilagPoolConvertImage()');
			$pool = '../documents/' . self::DB . '/pulje';
			touch($this->root . '/bin/convert-works');
			file_put_contents($this->pool('a.jpg'), 'jpeg a');
			file_put_contents($this->pool('a.pdf'), '%PDF-1.4 the existing one');
			$this->assertSame('', bilagPoolConvertImage($pool, 'a.jpg', $GLOBALS['exec_path']));
			$this->assertSame('jpeg a', file_get_contents($this->pool('a.jpg')));
			$this->assertSame('%PDF-1.4 the existing one', file_get_contents($this->pool('a.pdf')));
			$this->assertFileDoesNotExist($this->root . '/bin/convert.args', 'convert does not run when the pdf name is taken');
			unlink($this->root . '/bin/convert-works');
			file_put_contents($this->root . '/bin/convert-mode', 'truncated');
			file_put_contents($this->pool('b.tif'), 'tiff b');
			$this->assertSame('', bilagPoolConvertImage($pool, 'b.tif', $GLOBALS['exec_path']));
			$this->assertSame('tiff b', file_get_contents($this->pool('b.tif')));
			$this->assertFileDoesNotExist($this->pool('b.pdf'));
			file_put_contents($this->root . '/bin/convert-mode', 'works');
			$this->assertSame('b.pdf', bilagPoolConvertImage($pool, 'b.tif', $GLOBALS['exec_path']));
			$this->assertFileDoesNotExist($this->pool('b.tif'));
			$this->assertSame(array('a.jpg', 'a.pdf', 'b.pdf'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertSame('', bilagPoolConvertImage($pool, 'b.pdf', $GLOBALS['exec_path']), 'a pdf is not converted');
			$this->assertSame('', bilagPoolConvertImage($pool, '../outside/keep.txt', $GLOBALS['exec_path']), 'a path is refused');
		}

		/** SST-1085: the Bilagspulje converts through the same helper and no longer runs mogrify or convert itself. */
		public function testTheBilagspuljeConvertsThroughTheHelper(): void
		{
			$source = (string) file_get_contents(__DIR__ . '/../../includes/docsIncludes/docPool.php');
			$this->assertStringContainsString('bilagPoolConvertImage(dirname($fullName), basename($fullName), $exec_path)', $source);
			$this->assertStringContainsString('require_once __DIR__ . "/../bilagFileFunc.php";', $source);
			$this->assertDoesNotMatchRegularExpression('#exec\("\$exec_path/(mogrify|convert)#', $source);
		}

		/**
		 * SST-1085 (Codex round 1): a file with %PDF-, a page token and %%EOF but no cross-reference table or trailer is
		 * not a pdf a reader can open; the image stays, on the old page and through the helper the Bilagspulje calls.
		 */
		public function testAPdfThatOnlyLooksLikeOneKeepsTheImage(): void
		{
			file_put_contents($this->root . '/bin/convert-mode', 'unreadable');
			file_put_contents($this->pool('scan.png'), 'png bytes');
			$output = $this->browse('scan.png');
			$this->assertSame(array('scan.png'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertSame('png bytes', file_get_contents($this->pool('scan.png')));
			$this->assertStringNotContainsString('http-equiv="refresh"', $output);
			$pool = '../documents/' . self::DB . '/pulje';
			$this->assertSame('', bilagPoolConvertImage($pool, 'scan.png', $GLOBALS['exec_path']));
			$this->assertSame(array('scan.png'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
		}

		/**
		 * SST-1085 (Codex round 1): an image replaced by another file while convert runs (another request renames a new
		 * scan.png into the pool) is not removed, and the pdf of the old image is not published; no hidden file is left.
		 */
		public function testAnImageReplacedDuringTheConversionIsKept(): void
		{
			file_put_contents($this->root . '/bin/convert-mode', 'swap');
			file_put_contents($this->pool('scan.png'), 'png bytes');
			$output = $this->browse('scan.png');
			$this->assertSame(array('scan.png'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertSame('another image', file_get_contents($this->pool('scan.png')));
			$this->assertStringNotContainsString('http-equiv="refresh"', $output);
			$pool = '../documents/' . self::DB . '/pulje';
			$this->assertSame('', bilagPoolConvertImage($pool, 'scan.png', $GLOBALS['exec_path']));
			$this->assertSame(array('scan.png'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertSame('another image', file_get_contents($this->pool('scan.png')));
		}

		/** SST-1085 (Codex round 1): the pdf check reads the file as a reader does: xref, trailer, catalogue, page tree and a page. */
		public function testThePdfCheckFollowsTheCrossReferenceTable(): void
		{
			$check = function (string $bytes): bool {
				file_put_contents($this->root . '/check.pdf', $bytes);
				return bilagPdfLooksComplete($this->root . '/check.pdf', $GLOBALS['exec_path']);
			};
			$whole = self::wholePdf();
			$this->assertTrue($check($whole), 'a whole one-page pdf');
			$this->assertTrue($check(self::wholePdf(3)), 'a whole three-page pdf');
			$this->assertSame(3, bilagPdfPages($this->root . '/check.pdf'));
			$this->assertFalse($check("%PDF-1.4\n1 0 obj\n<< /Type /Page >>\nendobj\n%%EOF\n"), 'no xref and no trailer');
			$this->assertFalse($check(substr($whole, 0, -40)), 'cut off before the end');
			$this->assertFalse($check(self::wholePdf(0)), 'a page tree without pages');
			$this->assertFalse($check(preg_replace('/startxref\n\d+/', "startxref\n9", $whole)), 'startxref points at no xref');
			$this->assertFalse($check(str_replace('/Root 1 0 R', '/Root 7 0 R', $whole)), 'the root is not in the table');
			$this->assertFalse($check(str_replace('/Type /Catalog', '/Type /Catalogue', $whole)), 'the root is no catalogue');
		}

		/** @return array<string, array{string, bool}> Name => [the pdf convert writes, whether it needs the real gs]. */
		public static function malformedPdfs(): array
		{
			$whole = self::wholePdf();
			$two = self::wholePdf(2);
			return array(
				'root reference with another generation' => array(str_replace('/Root 1 0 R', '/Root 1 1 R', $whole), false),
				'page tree reference with another generation' => array(str_replace('/Pages 2 0 R', '/Pages 2 1 R', $whole), false),
				'second page missing' => array(str_replace('/Kids [6 0 R 7 0 R]', '/Kids [6 0 R 9 0 R]', $two), false),
				'page tree counts more pages than it has' => array(str_replace('/Count 2', '/Count 3', $two), false),
				'image reference is a number' => array(str_replace('/Im0 3 0 R', '/Im0 30000', $whole), true),
				'image data damaged' => array(self::wholePdf(1, 'x' . str_repeat("\x13\x37", 6)), true),
				'page draws nothing' => array(str_replace('/Contents 4 0 R', '/Contents [ ] ', $whole), true),
			);
		}

		/**
		 * SST-1085 (Codex round 2): a pdf with wrong references, a missing page, an image that cannot be drawn or a page
		 * that draws nothing keeps the image byte for byte, on the old page and through the helper the Bilagspulje calls:
		 * no pdf, no hidden file, no reload.
		 */
		#[DataProvider('malformedPdfs')]
		public function testAPdfThatDoesNotDrawEveryPageKeepsTheImage(string $pdf, bool $needsGs): void
		{
			if ($needsGs && !self::$realGs) {
				$this->markTestSkipped('needs Ghostscript (/usr/bin/gs) to draw the pages');
			}
			file_put_contents($this->root . '/bin/whole.pdf', $pdf);
			touch($this->root . '/bin/convert-works');
			file_put_contents($this->pool('scan.png'), 'png bytes');
			$output = $this->browse('scan.png');
			$this->assertSame(array('scan.png'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertSame('png bytes', file_get_contents($this->pool('scan.png')));
			$this->assertStringNotContainsString('http-equiv="refresh"', $output);
			$pool = '../documents/' . self::DB . '/pulje';
			$this->assertSame('', bilagPoolConvertImage($pool, 'scan.png', $GLOBALS['exec_path']));
			$this->assertSame(array('scan.png'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
		}

		/** SST-1085 (Codex round 2): a whole pdf of several pages (a multi-page tif) replaces the image; without gs nothing is trusted. */
		public function testAWholeMultiPagePdfReplacesTheImageOnlyWhenGsConfirmsIt(): void
		{
			file_put_contents($this->root . '/bin/whole.pdf', self::wholePdf(2));
			touch($this->root . '/bin/convert-works');
			file_put_contents($this->pool('scan.tif'), 'tiff bytes');
			$pool = '../documents/' . self::DB . '/pulje';
			unlink($this->root . '/bin/gs');
			$this->assertSame('', bilagPoolConvertImage($pool, 'scan.tif', $GLOBALS['exec_path']), 'no gs: the image is kept');
			$this->assertSame(array('scan.tif'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			symlink(self::$realGs ? '/usr/bin/gs' : $this->root . '/bin/convert', $this->root . '/bin/gs');
			if (!self::$realGs) {
				return;
			}
			$this->assertSame('scan.pdf', bilagPoolConvertImage($pool, 'scan.tif', $GLOBALS['exec_path']));
			$this->assertSame(self::wholePdf(2), file_get_contents($this->pool('scan.pdf')));
			$this->assertSame(array('scan.pdf'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
		}

		/**
		 * SST-1085 (Codex round 1): publishing a pdf answers a taken name silently (another request was first), but any
		 * other failure, such as a folder that does not exist, still shows its warning.
		 */
		public function testPublishingIsSilentOnlyAboutATakenName(): void
		{
			$warnings = array();
			set_error_handler(function (int $errno, string $message) use (&$warnings): bool {
				$warnings[] = $message;
				return true;
			});
			try {
				file_put_contents($this->root . '/new.pdf', 'new');
				file_put_contents($this->root . '/taken.pdf', 'taken');
				$this->assertFalse(bilagPublishNewFile($this->root . '/new.pdf', $this->root . '/taken.pdf'));
				$this->assertFalse(bilagPublishNewFile($this->root . '/new.pdf', $this->root . '/missing/x.pdf'));
				$this->assertTrue(bilagPublishNewFile($this->root . '/new.pdf', $this->root . '/free.pdf'));
			} finally {
				restore_error_handler();
			}
			$this->assertSame('taken', file_get_contents($this->root . '/taken.pdf'));
			$this->assertSame('new', file_get_contents($this->root . '/free.pdf'));
			$this->assertCount(1, $warnings, 'only the missing folder gives a warning');
			$this->assertStringContainsString('No such file or directory', $warnings[0]);
		}

		/**
		 * A small pdf that a reader opens and that draws on every page, as convert writes it: catalogue, page tree with
		 * $pages pages, each page drawing one 2 x 2 grey image (Flate), a cross-reference table with the real offsets and
		 * a trailer. $imageStream replaces the image's compressed bytes (a damaged image). $options (SST-1085, Codex round
		 * 3): 'image' replaces the image's entries (size, colour space, filter), 'content' the page content, 'xobjects' the
		 * page's XObject entries, 'lastContents' the last page's /Contents reference (round 4), 'lastPage' and 'tree' more
		 * entries for the last page and the page tree (round 5), and 'extra' adds objects by number (numbers left out of
		 * the table are free entries).
		 *
		 * @param array{image?: string, content?: string, xobjects?: string, lastContents?: string, lastPage?: string, tree?: string, extra?: array<int, string>} $options
		 */
		private static function wholePdf(int $pages = 1, ?string $imageStream = null, array $options = array()): string
		{
			$image = $imageStream ?? (string) gzcompress("\x00\x80\x80\xff");
			$entries = $options['image'] ?? '/Width 2 /Height 2 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode';
			$content = $options['content'] ?? 'q 20 0 0 20 0 0 cm /Im0 Do Q';
			$kids = array();
			for ($page = 0; $page < $pages; $page++) {
				$kids[] = (6 + $page) . ' 0 R';
			}
			$objects = array(
				1 => '<< /Type /Catalog /Pages 2 0 R >>',
				2 => '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count $pages " . ($options['tree'] ?? '') . '>>',
				3 => "<< /Type /XObject /Subtype /Image $entries /Length " . strlen($image) . " >>\nstream\n$image\nendstream",
				4 => '<< /Length ' . strlen($content) . " >>\nstream\n$content\nendstream",
				5 => '<< /XObject << ' . ($options['xobjects'] ?? '/Im0 3 0 R') . ' >> >>',
			);
			for ($page = 0; $page < $pages; $page++) {
				$contents = ($page === $pages - 1) ? ($options['lastContents'] ?? '4 0 R') : '4 0 R';
				$entries = ($page === $pages - 1) ? ($options['lastPage'] ?? '') : '';
				$objects[6 + $page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 20 20] /Resources 5 0 R /Contents $contents $entries>>";
			}
			$objects += $options['extra'] ?? array();
			ksort($objects);
			$pdf = "%PDF-1.4\n";
			$offsets = array();
			foreach ($objects as $number => $body) {
				$offsets[$number] = strlen($pdf);
				$pdf .= "$number 0 obj\n$body\nendobj\n";
			}
			$size = max(array_keys($objects)) + 1;
			$xref = strlen($pdf);
			$pdf .= "xref\n0 $size\n0000000000 65535 f \n";
			for ($number = 1; $number < $size; $number++) {
				$pdf .= isset($offsets[$number]) ? sprintf("%010d 00000 n \n", $offsets[$number]) : "0000000000 00000 f \n";
			}
			return $pdf . "trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
		}

		/** A 48 x 32 colour JPEG as convert writes into a pdf (baseline, 4:2:0, here with a restart marker every 2 MCUs) (SST-1085). */
		private static function jpeg(): string
		{
			return (string) base64_decode(
				'/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAYEBQYFBAYGBQYHBwYIChAKCgkJChQODwwQFxQYGBcUFhYaHSUfGhsjHBYWICwgIyYnKSopGR8tMC0oMCUo'
				. 'KSj/2wBDAQcHBwoIChMKChMoGhYaKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCj/wAARCAAgADADASIAAhEB'
				. 'AxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS'
				. '0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKz'
				. 'tLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgEC'
				. 'BAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpj'
				. 'ZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6'
				. '/90ABAAC/9oADAMBAAIRAxEAPwCoWxKFLYGMe1E4GGAIz7c1aUI5KkDHuKrzQhEY8gYwK+UlFXVj1Y433TIlZgd/zFQMVVmdGTcQMnqc1o3ML+USpUgd'
				. 'sVizKwkO8HaOPauqnRujSniufVM//9Dh5pETC7clu9V5UTbk8gkdTk1FcFt4Lfw9uhNODb48cAgd68JU1Fe6z1pVGlozvpDgbgRnjOfWmsz7WJdW7EVH'
				. 'M6bd2eR16YNV2uBsKsW5OQMdK4abaWqPIR//0abkE4fJx6dqo3MQdWy3XtjNPmmZR8jnJGScDNU5biUqzdUHXPU189Tu1czlSqR96JlXluzs5U4IyOlZ'
				. 'gLq2JMYzg+9bzncjHgA8ZrGvVKkFGyceldNrKwqWJltLQ//Z'
			);
		}

		/** A 64 x 64 grey image, one shade per row, and its zlib data (SST-1085). @return array{0: string, 1: string} */
		private static function greyImage(): array
		{
			$raw = '';
			for ($row = 0; $row < 64; $row++) {
				$raw .= str_repeat(chr($row * 4), 64);
			}
			return array($raw, (string) gzcompress($raw));
		}

		/** @return array<string, array{string}> Name => the pdf convert writes. */
		public static function incompleteImageData(): array
		{
			list($raw, $flate) = self::greyImage();
			$grey = array('image' => '/Width 64 /Height 64 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode');
			$jpeg = self::jpeg();
			$half = intdiv(strlen($jpeg), 2);
			$rgb = array('image' => '/Width 48 /Height 32 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode');
			return array(
				'Flate data cut short, /Length and table fitted' => array(self::wholePdf(1, substr($flate, 0, intdiv(strlen($flate), 2)), $grey)),
				'Flate data cut short and padded with zero bytes' => array(self::wholePdf(1, str_pad(substr($flate, 0, intdiv(strlen($flate), 2)), strlen($flate), "\0"), $grey)),
				'Flate data whole, but only half the rows' => array(self::wholePdf(1, (string) gzcompress(substr($raw, 0, 2048)), $grey)),
				'Flate data with bytes after its end' => array(self::wholePdf(1, $flate . 'more', $grey)),
				'JPEG data cut short' => array(self::wholePdf(1, substr($jpeg, 0, $half), $rgb)),
				'JPEG data cut short, EOI added' => array(self::wholePdf(1, substr($jpeg, 0, $half) . "\xFF\xD9", $rgb)),
				'JPEG data cut short and padded with zero bytes' => array(self::wholePdf(1, str_pad(substr($jpeg, 0, $half), strlen($jpeg), "\0"), $rgb)),
				'JPEG frame of another width than the image' => array(self::wholePdf(1, $jpeg, array('image' => str_replace('/Width 48', '/Width 47', $rgb['image'])))),
				'an encoding the check does not decode (LZW)' => array(self::wholePdf(1, $flate, array('image' => str_replace('FlateDecode', 'LZWDecode', $grey['image'])))),
				'Flate with a predictor' => array(self::wholePdf(1, $flate, array('image' => $grey['image'] . ' /DecodeParms << /Predictor 15 /Columns 64 >>'))),
				'an inline image in the page content' => array(self::wholePdf(1, null, array('content' => "q 20 0 0 20 0 0 cm /Im0 Do Q BI /W 2 /H 2 /CS /G /BPC 8 ID \x00\x80\x80\xff EI"))),
				'the page names an image that is not in the table' => array(self::wholePdf(1, null, array('xobjects' => '/Im0 3 0 R /Im1 40 0 R'))),
				'the page names the image but draws only a text label' => array(self::wholePdf(1, null, array('content' => 'BT /F1 8 Tf 2 2 Td (Scan) Tj ET'))),
				'the draw instruction turned into a comment' => array(self::wholePdf(1, null, array('content' => "q 20 0 0 20 0 0 cm\n%Im0 Do\nQ"))),
				'a white box painted over the image' => array(self::wholePdf(1, null, array('content' => 'q 20 0 0 20 0 0 cm /Im0 Do Q 1 g 0 0 20 20 re f'))),
				'the image shrunk to a dot' => array(self::wholePdf(1, null, array('content' => 'q 0.01 0 0 0.01 0 0 cm /Im0 Do Q'))),
				'the second page of two draws only a text label' => array(self::wholePdf(2, null, array('lastContents' => '30 0 R', 'extra' => array(
					30 => "<< /Length 31 >>\nstream\nBT /F1 8 Tf 2 2 Td (Scan) Tj ET\nendstream",
				)))),
				'a crop box that hides the image' => array(self::wholePdf(1, null, array('content' => 'q 10 0 0 10 0 0 cm /Im0 Do Q', 'lastPage' => '/CropBox [10 10 20 20] '))),
				'a crop box on the second page only' => array(self::wholePdf(2, null, array('lastPage' => '/CropBox [0 0 20 5] '))),
				'a crop box the pages inherit from the tree' => array(self::wholePdf(1, null, array('tree' => '/CropBox [0 0 20 5] '))),
				'an annotation on the page' => array(self::wholePdf(1, null, array('lastPage' => '/Annots [ ] '))),
				'the image hidden as optional content' => array(self::wholePdf(1, null, array('image' => '/Width 2 /Height 2 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /OC 40 0 R'))),
				'a /Decode that flattens the image to white' => array(self::wholePdf(1, null, array('image' => '/Width 2 /Height 2 /ColorSpace /DeviceGray /BitsPerComponent 8 /Decode [1 1] /Filter /FlateDecode'))),
				'a colour-key mask' => array(self::wholePdf(1, null, array('image' => '/Width 2 /Height 2 /ColorSpace /DeviceGray /BitsPerComponent 8 /Mask [0 255] /Filter /FlateDecode'))),
			);
		}

		/**
		 * SST-1085 (Codex round 3): Ghostscript draws an image whose data stops early (the rows it got, the rest blank)
		 * and reports nothing. Image data that does not decode to its end, or that the check cannot decode, keeps the
		 * image byte for byte; so does a page that does not draw its image over the whole page (round 4: a text label
		 * gave gs a drawn area), on the old page and through the helper the Bilagspulje calls: no pdf, no hidden file, no
		 * reload. The structure and data checks run before gs, so no case here needs the real one.
		 */
		#[DataProvider('incompleteImageData')]
		public function testAPdfWhoseImageDataStopsEarlyKeepsTheImage(string $pdf): void
		{
			file_put_contents($this->root . '/bin/whole.pdf', $pdf);
			touch($this->root . '/bin/convert-works');
			file_put_contents($this->pool('scan.png'), 'png bytes');
			$output = $this->browse('scan.png');
			$this->assertSame(array('scan.png'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertSame('png bytes', file_get_contents($this->pool('scan.png')));
			$this->assertStringNotContainsString('http-equiv="refresh"', $output);
			$pool = '../documents/' . self::DB . '/pulje';
			$this->assertSame('', bilagPoolConvertImage($pool, 'scan.png', $GLOBALS['exec_path']));
			$this->assertSame(array('scan.png'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$read = bilagPdfRead($this->root . '/bin/whole.pdf');
			$this->assertTrue($read === null || !bilagPdfDataComplete($read['pdf'], $read['objects'], $read['pages']), 'refused before Ghostscript runs');
		}

		/** @return array<string, array{string}> Name => a pdf whose image data is whole. */
		public static function wholeImageData(): array
		{
			list(, $flate) = self::greyImage();
			return array(
				'Flate, 64 x 64 grey' => array(self::wholePdf(1, $flate, array('image' => '/Width 64 /Height 64 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter [ /FlateDecode ]'))),
				'JPEG, 48 x 32 colour with restart markers' => array(self::wholePdf(1, self::jpeg(), array('image' => '/Width 48 /Height 32 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter [ /DCTDecode ]'))),
			);
		}

		/** SST-1085 (Codex round 3): whole image data of both kinds convert writes still replaces the image, with the pdf byte for byte. */
		#[DataProvider('wholeImageData')]
		public function testWholeImageDataStillConverts(string $pdf): void
		{
			file_put_contents($this->root . '/bin/whole.pdf', $pdf);
			touch($this->root . '/bin/convert-works');
			file_put_contents($this->pool('scan.png'), 'png bytes');
			$output = $this->browse('scan.png');
			$this->assertSame(array('scan.pdf'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertSame($pdf, file_get_contents($this->pool('scan.pdf')));
			$this->assertStringContainsString('http-equiv="refresh"', $output);
		}

		/**
		 * SST-1085 (Codex round 4): the page content is read token by token. What convert writes draws (the image alone,
		 * or with a label as ImageMagick writes one); a draw that is missing, commented out, inside a string, without its
		 * cm, outside the page, shrunk to a dot or painted over, an image the page does not name, and unbalanced q do not.
		 */
		public function testThePageContentMustDrawAnImage(): void
		{
			$names = array('/Im0' => array(298, 421));
			$a4 = array(0.0, 0.0, 595.0, 842.0);
			$draws = function (string $content) use ($names, $a4): bool {
				return bilagPdfContentDrawsImage($content, $names, $a4);
			};
			$this->assertTrue($draws("q\n298 0 0 421 0 0 cm\n/Im0 Do\nQ\n\n"));
			$this->assertTrue($draws("q\nBT\n/F0 12 Tf\n0 434 Td\n(Scan 1) Tj\nET\n298.083 0 0 422.117 0 0 cm\n/Im0 Do\nQ\n"), 'with a label, as ImageMagick writes it');
			$this->assertTrue($draws("q 71.52 0 0 101.04 0 0 cm /Im0 Do Q"), 'a 300 dpi scan');
			$this->assertFalse($draws("q\nBT\n/F0 12 Tf\n0 434 Td\n(Scan 1) Tj\nET\n298 0 0 421 0 0 cm\n%Im0 Do\nQ\n"), 'commented out');
			$this->assertFalse($draws("q\nBT\n/F0 12 Tf\n0 434 Td\n(Scan 1) Tj\nET\n298 0 0 421 0 0 cm\n       \nQ\n"), 'missing');
			$this->assertFalse($draws("q BT /F0 12 Tf (q 298 0 0 421 0 0 cm /Im0 Do Q) Tj ET Q"), 'only inside a string');
			$this->assertFalse($draws("/Im0 Do"), 'without cm');
			$this->assertFalse($draws("q 298 0 0 421 400 0 cm /Im0 Do Q"), 'outside the page');
			$this->assertFalse($draws("q 0.5 0 0 0.5 0 0 cm /Im0 Do Q"), 'shrunk to a dot');
			$this->assertFalse($draws("q 298 0 0 421 0 0 cm /Im0 Do Q 1 g 0 0 595 842 re f"), 'painted over');
			$this->assertFalse($draws("q 298 0 0 421 0 0 cm /Im1 Do Q"), 'an image the page does not name');
			$this->assertFalse($draws("q 298 0 0 421 0 0 cm /Im0 Do"), 'unbalanced q');
			$this->assertFalse($draws("q 298 0.5 0 421 0 0 cm /Im0 Do Q"), 'skewed');
			$this->assertFalse($draws("q 298 0 0 421 0 0 cm /Im0 Do Q BT /F0 900 Tf 0 0 Td (X) Tj ET"), 'text painted over the image');
		}

		/**
		 * SST-1085 (Codex round 3): the decoders themselves. JPEG: whole data with restart markers, but not cut short, not
		 * with EOI after a cut, not for another size or number of components, not progressive. ASCII85 (convert's ICC
		 * profiles): z, a short last group and ~>; an ICC colour space counts the profile's /N, and a cut profile is refused.
		 */
		public function testTheImageDataDecodersReadToTheEnd(): void
		{
			$jpeg = self::jpeg();
			$this->assertTrue(bilagJpegComplete($jpeg, 48, 32, 3));
			$this->assertFalse(bilagJpegComplete(substr($jpeg, 0, -2), 48, 32, 3), 'no EOI');
			$this->assertFalse(bilagJpegComplete(substr($jpeg, 0, -40) . "\xFF\xD9", 48, 32, 3), 'the last MCUs missing');
			$this->assertFalse(bilagJpegComplete($jpeg . "\x00", 48, 32, 3), 'a byte after EOI');
			$this->assertFalse(bilagJpegComplete($jpeg, 48, 40, 3), 'another height');
			$this->assertFalse(bilagJpegComplete($jpeg, 48, 32, 1), 'another number of components');
			$this->assertFalse(bilagJpegComplete(preg_replace('/\xFF\xC0/', "\xFF\xC2", $jpeg, 1), 48, 32, 3), 'progressive');
			$this->assertSame('Man is ' . "\0\0\0\0" . ' profile', bilagAscii85("<~9jqo^BlbBs!!!!AE,ol/\nBl%>~>"));
			$this->assertSame("\0\0\0\0", bilagAscii85('z~>'));
			$this->assertNull(bilagAscii85('9jqo^Blb'), 'no ~>');
			$this->assertNull(bilagAscii85('9jqo^B~>'), 'a last group of one character');
			$this->assertNull(bilagAscii85('9jqo^vvvvv~>'), 'a character outside ! to u');
			$image = '/Width 2 /Height 2 /ColorSpace 20 0 R /BitsPerComponent 8 /Filter /FlateDecode';
			$profile = "<~9jqo^BlbBs!!!!AE,ol/Bl%>~>";
			foreach (array($profile => true, substr($profile, 0, 10) => false) as $data => $whole) {
				$pdf = self::wholePdf(1, (string) gzcompress(str_repeat("\x10\x20\x30", 4)), array('image' => $image, 'extra' => array(
					20 => '[/ICCBased 21 0 R]',
					21 => '<< /N 3 /Alternate /DeviceRGB /Filter /ASCII85Decode /Length ' . strlen($data) . " >>\nstream\n$data\nendstream",
				)));
				file_put_contents($this->root . '/check.pdf', $pdf);
				$read = bilagPdfRead($this->root . '/check.pdf');
				$this->assertNotNull($read);
				$this->assertSame($whole, bilagPdfDataComplete($read['pdf'], $read['objects'], $read['pages']));
			}
		}

		/** @return array<string, array{string[], string}> */
		public static function defaultChoices(): array
		{
			return array(
				'empty pool' => array(array(), ''),
				'only a folder' => array(array('mappe/'), ''),
				'folder, dot file and .desc beside a voucher' => array(array('mappe/', '.skjult.pdf', 'faktura_1.desc', 'faktura_1.pdf'), 'faktura_1.pdf'),
				'link to a file outside the pool beside a voucher' => array(array('@link.pdf', 'faktura_1.pdf'), 'faktura_1.pdf'),
			);
		}

		/**
		 * Without a valid choice the page shows a regular file of the pool, or none.
		 *
		 * @param string[] $entries Names to create: "x/" a folder, "@x" a link to outside/keep.txt, else a file.
		 */
		#[DataProvider('defaultChoices')]
		public function testTheDefaultChoiceIsARegularFileInThePool(array $entries, string $expected): void
		{
			foreach ($entries as $entry) {
				if (substr($entry, -1) === '/') mkdir($this->pool(rtrim($entry, '/')));
				elseif ($entry[0] === '@') symlink($this->root . '/outside/keep.txt', $this->pool(substr($entry, 1)));
				else file_put_contents($this->pool($entry), '%PDF-1.4');
			}
			$this->assertTrue(function_exists('bilagPoolSelect'), 'includes/bilagFileFunc.php defines bilagPoolSelect()');
			$this->assertSame($expected, bilagPoolSelect('../documents/' . self::DB . '/pulje', ''));
			$this->assertSame($expected, bilagPoolSelect('../documents/' . self::DB . '/pulje', '../../../outside/keep.txt'));
			$output = $this->browse('../../../outside/keep.txt');
			if ($expected === '') {
				$this->assertStringNotContainsString('name="gennemse"', $output);
			} else {
				$this->assertStringContainsString('name="puljefil" value="' . $expected . '"', $output);
				$this->assertSame(array($expected), array_values(array_diff(scandir($this->root . '/temp/' . self::DB . '/pulje'), array('.', '..'))));
			}
			$this->assertOutsideUntouched();
		}

		/** @return array<string, array{string, string, array<string, string>}> */
		public static function renamesOntoAnotherDesc(): array
		{
			return array(
				'space rename' => array('invoice scan.pdf', 'invoice_scan.desc', array()),
				'æ spelled out' => array('kvittering_æ.pdf', 'kvittering_ae.desc', array()),
				'Ret filnavn' => array('faktura_1.pdf', 'andet.desc', array('rename' => 'Ret filnavn', 'newFileName' => 'andet')),
			);
		}

		/**
		 * A file without a .desc of its own is never renamed onto another file's .desc, so Slet from the page's form
		 * removes the file and leaves that .desc as it was.
		 *
		 * @param array<string, string> $action
		 */
		#[DataProvider('renamesOntoAnotherDesc')]
		public function testARenameNeverLandsOnAnotherFilesDesc(string $file, string $otherDesc, array $action): void
		{
			file_put_contents($this->pool($file), '%PDF-1.4');
			file_put_contents($this->pool($otherDesc), "bilag: unrelated\n");
			if ($action) {
				$_POST = $action + array('puljefil' => $file, 'csrf_token' => 'synthetic-token');
			}
			$output = $this->browse($file);
			$this->assertFileExists($this->pool($file));
			$this->assertStringContainsString('name="puljefil" value="' . $file . '"', $output);
			$_POST = array('unlink' => 'Slet', 'puljefil' => $file, 'csrf_token' => 'synthetic-token');
			$this->browse($file);
			$this->assertSame(array($otherDesc), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertSame("bilag: unrelated\n", file_get_contents($this->pool($otherDesc)));
			$this->assertNoShell();
		}

		/**
		 * A step that is left out (its new base name has a .desc already) changes nothing, so the page does not reload;
		 * a step that renames the file still reloads, as before.
		 */
		public function testOnlyARealRenameReloadsThePage(): void
		{
			$refresh = 'http-equiv="refresh"';
			file_put_contents($this->pool('ærinde.pdf'), '%PDF-1.4');
			file_put_contents($this->pool('aerinde.desc'), "bilag: unrelated\n");
			$output = $this->browse('ærinde.pdf');
			$this->assertFileExists($this->pool('ærinde.pdf'));
			$this->assertStringNotContainsString($refresh, $output);
			unlink($this->pool('aerinde.desc'));
			$output = $this->browse('ærinde.pdf');
			$this->assertFileExists($this->pool('aerinde.pdf'));
			$this->assertStringContainsString($refresh, $output);
		}

		/** @return array<string, array{string, string}> */
		public static function imagesWithATakenPdfName(): array
		{
			return array(
				'apostrophe (the shell used to stop it)' => array("O'Brien", 'file'),
				'plain name' => array('scan', 'file'),
				'pdf name taken by a dangling link' => array('scan', 'dangling link'),
			);
		}

		/** An image whose pdf name is already taken is not converted: both entries stay as they are, no tool runs, no reload. */
		#[DataProvider('imagesWithATakenPdfName')]
		public function testAConversionNeverReplacesAnExistingPdf(string $base, string $taken): void
		{
			touch($this->root . '/bin/convert-works');
			file_put_contents($this->pool("$base.jpg"), 'jpeg bytes');
			if ($taken === 'file') {
				file_put_contents($this->pool("$base.pdf"), '%PDF-1.4 the existing one');
			} else {
				symlink($this->root . '/outside/missing.pdf', $this->pool("$base.pdf"));
			}
			$output = $this->browse("$base.jpg");
			$this->assertFileDoesNotExist($this->root . '/bin/convert.args');
			$this->assertFileDoesNotExist($this->root . '/bin/mogrify.args');
			$this->assertSame('jpeg bytes', file_get_contents($this->pool("$base.jpg")));
			if ($taken === 'file') {
				$this->assertSame('%PDF-1.4 the existing one', file_get_contents($this->pool("$base.pdf")));
			} else {
				$this->assertTrue(is_link($this->pool("$base.pdf")));
				$this->assertFileDoesNotExist($this->root . '/outside/missing.pdf');
			}
			$this->assertStringNotContainsString('http-equiv="refresh"', $output);
			$this->assertNoShell();
		}

		/** The conversion's new name (extension text replaced anywhere in the name) gets the same .desc check. */
		public function testAConversionNeverLandsOnAnotherFilesDesc(): void
		{
			touch($this->root . '/bin/convert-works');
			file_put_contents($this->pool('jpgscan.jpg'), 'jpeg bytes');
			file_put_contents($this->pool('pdfscan.desc'), "bilag: unrelated\n");
			$output = $this->browse('jpgscan.jpg');
			$this->assertFileDoesNotExist($this->root . '/bin/convert.args');
			$this->assertFileExists($this->pool('jpgscan.jpg'));
			$this->assertStringNotContainsString('http-equiv="refresh"', $output);
			$_POST = array('unlink' => 'Slet', 'puljefil' => 'jpgscan.jpg', 'csrf_token' => 'synthetic-token');
			$this->browse('jpgscan.jpg');
			$this->assertSame(array('pdfscan.desc'), array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertSame("bilag: unrelated\n", file_get_contents($this->pool('pdfscan.desc')));
		}

		/** The form is drawn after the space rename, so it names the file as it is on disk. */
		public function testTheFormNamesTheFileAfterTheSpaceRename(): void
		{
			file_put_contents($this->pool('invoice scan.pdf'), '%PDF-1.4');
			$output = $this->browse('invoice scan.pdf');
			$this->assertStringContainsString('action="bilag.php?funktion=gennemse&puljefil=invoice_scan.pdf"', $output);
			$this->assertStringContainsString('name="puljefil" value="invoice_scan.pdf"', $output);
			$_POST = array('unlink' => 'Slet', 'puljefil' => 'invoice_scan.pdf', 'csrf_token' => 'synthetic-token');
			$this->browse('invoice_scan.pdf');
			$this->assertFileDoesNotExist($this->pool('invoice_scan.pdf'));
			$this->assertNoShell();
		}

		public function testSletKeepsADescAnotherFileShares(): void
		{
			file_put_contents($this->pool('invoice.jpg'), 'jpeg bytes');
			file_put_contents($this->pool('invoice.pdf'), '%PDF-1.4');
			file_put_contents($this->pool('invoice.desc'), "bilag: 4\n");
			$_POST = array('unlink' => 'Slet', 'puljefil' => 'invoice.jpg', 'csrf_token' => 'synthetic-token');
			$this->browse('invoice.jpg');
			$this->assertNoShell();
			$this->assertFileDoesNotExist($this->pool('invoice.jpg'));
			$this->assertFileExists($this->pool('invoice.pdf'));
			$this->assertFileExists($this->pool('invoice.desc'));
			$_POST = array('unlink' => 'Slet', 'puljefil' => 'invoice.pdf', 'csrf_token' => 'synthetic-token');
			$this->browse('invoice.pdf');
			$this->assertFileDoesNotExist($this->pool('invoice.pdf'));
			$this->assertFileDoesNotExist($this->pool('invoice.desc'));
		}

		public function testTheHelpersRunNoShell(): void
		{
			$this->assertFileExists(__DIR__ . '/../../includes/bilagFileFunc.php');
			$source = (string) file_get_contents(__DIR__ . '/../../includes/bilagFileFunc.php');
			foreach (array('system(', 'exec(', 'shell_exec(', 'passthru(', 'popen(', '`') as $call) {
				$this->assertStringNotContainsString($call, preg_replace('/^\s*(\/\/|\*|\/\*).*$/m', '', $source), $call);
			}
		}

		public function testRetFilnavnRenamesInsideThePool(): void
		{
			file_put_contents($this->pool('faktura_1.pdf'), '%PDF-1.4');
			$_POST = array('rename' => 'Ret filnavn', 'newFileName' => 'Leverandør faktura', 'puljefil' => 'faktura_1.pdf', 'csrf_token' => 'synthetic-token');
			$this->browse('faktura_1.pdf');
			$this->assertNoShell();
			$this->assertFileExists($this->pool('Leverandoer_faktura.pdf'));
		}

		public function testVisBilagCopiesTheVoucherWithoutAShell(): void
		{
			mkdir($this->root . '/documents/' . self::DB . '/dokumenter/debitor_5', 0777, true);
			file_put_contents($this->root . '/documents/' . self::DB . '/dokumenter/debitor_5/doc_7', '%PDF-1.4');
			$this->runPage(function () {
				\BilagFileHandlingFixture\vis_bilag(5, 'historik', 7, '', "kunde's faktura.pdf", 'documents');
			});
			$this->assertNoShell();
			$this->assertFileExists($this->root . '/temp/' . self::DB . "/kunde's faktura.pdf");
		}

		/** @return array<string, array{string, string}> */
		public static function visBilagNames(): array
		{
			return array(
				'quote, own storage' => array('on', 'faktura"2.pdf'),
				'dollar, own storage' => array('on', 'faktura$2.pdf'),
				'backtick, own storage' => array('on', 'faktura`2.pdf'),
				'quote, external FTP' => array('', 'faktura"2.pdf'),
				'dollar, external FTP' => array('', 'faktura$2.pdf'),
				'backtick, external FTP' => array('', 'faktura`2.pdf'),
			);
		}

		#[DataProvider('visBilagNames')]
		public function testVisBilagKeepsSpecialNamesOffACommandLine(string $box6, string $filnavn): void
		{
			State::$box6 = $box6;
			mkdir($this->root . '/documents/' . self::DB . '/dokumenter/debitor_5', 0777, true);
			file_put_contents($this->root . '/documents/' . self::DB . '/dokumenter/debitor_5/doc_7', '%PDF-1.4');
			$output = $this->runPage(function () use ($filnavn) {
				\BilagFileHandlingFixture\vis_bilag(5, 'historik', 7, '', $filnavn, 'documents');
			});
			$this->assertNoShell();
			foreach (State::$ftp as $commands) {
				$this->assertStringNotContainsString($filnavn, implode("\n", $commands));
			}
			$this->assertCount($box6 === 'on' ? 0 : 1, State::$ftp);
			// The copy keeps the voucher's own name, so the attachment list in vis_bilag.php finds it.
			$this->assertFileExists($this->root . '/temp/' . self::DB . '/' . $filnavn);
			$this->assertFileDoesNotExist($this->root . '/temp/' . self::DB . '/faktura_2.pdf');
			$this->assertStringContainsString('vis_bilag.php?filnavn=' . rawurlencode($filnavn) . '&', $output);
			$this->assertStringNotContainsString($filnavn, $output);
		}

		public function testIndsaetFromThePoolCopiesTheFileAndRemovesItsDesc(): void
		{
			file_put_contents($this->pool('faktura_2.pdf'), '%PDF-1.4');
			file_put_contents($this->pool('faktura_2.desc'), "bilag: 4\n");
			$_POST = array('indsaet_bilag' => 'Indsæt', 'puljefil' => 'faktura_2.pdf', 'bilag' => '4', 'dato' => '04-12-2026', 'debet' => '1000', 'kredit' => '2000', 'csrf_token' => 'synthetic-token');
			$this->runPage(function () {
				\BilagFileHandlingFixture\upload_bilag(9, 'kassekladde', 3, '4', '', '', 'gennemse', 'documents', bilagPostedFields($_POST));
			});
			$this->assertNoShell();
			$copies = glob($this->root . '/documents/' . self::DB . '/bilag/kladde_9/bilag_3_*') ?: array();
			$this->assertCount(1, $copies);
			$this->assertSame('%PDF-1.4', file_get_contents($copies[0]));
			$this->assertFileDoesNotExist($this->pool('faktura_2.desc'));
		}

		public function testIndsaetCastsAndEscapesTheJournalFields(): void
		{
			file_put_contents($this->pool('faktura_2.pdf'), '%PDF-1.4');
			$_POST = array('indsaet_bilag' => 'Indsæt', 'puljefil' => 'faktura_2.pdf', 'bilag' => '4x', 'dato' => '04-12-2026', 'beskrivelse' => "Kunde's køb", 'debet' => '1000', 'kredit' => '2000', 'fakturanr' => "O'Brien 12", 'sum' => '125,50', 'afd' => '2x', 'projekt' => "P'1", 'csrf_token' => 'synthetic-token');
			$this->runPage(function () {
				\BilagFileHandlingFixture\upload_bilag(9, 'kassekladde', 3, '4', '', '', 'gennemse', 'documents', bilagPostedFields($_POST));
			});
			$update = (string) end(State::$writes);
			$this->assertStringContainsString("bilag='4' ", $update);
			$this->assertStringContainsString("beskrivelse='Kunde''s køb'", $update);
			$this->assertStringContainsString("faktura='O''Brien 12'", $update);
			$this->assertStringContainsString("afd='2'", $update);
			$this->assertStringContainsString("projekt='P''1'", $update);
			$this->assertStringContainsString("d_type='',debet='1000',k_type='',kredit='2000'", $update);
			$this->assertStringContainsString("dokument='faktura_2.pdf' where id = '3'", $update);
		}

		/** @return array<string, array{array<string, string>}> */
		public static function newLineVoucherNumbers(): array
		{
			return array('no voucher number field' => array(array()), 'empty voucher number' => array(array('bilag' => '')));
		}

		/**
		 * Indsæt on a new journal line (bilag_id 0) without a voucher number inserts one line with voucher 0, as before.
		 *
		 * @param array<string, string> $field
		 */
		#[DataProvider('newLineVoucherNumbers')]
		public function testIndsaetOnANewLineWithoutVoucherNumber(array $field): void
		{
			file_put_contents($this->pool('faktura_2.pdf'), '%PDF-1.4');
			$_POST = array('indsaet_bilag' => 'Indsæt', 'puljefil' => 'faktura_2.pdf', 'dato' => '04-12-2026', 'csrf_token' => 'synthetic-token') + $field;
			$this->runPage(function () {
				\BilagFileHandlingFixture\upload_bilag(9, 'kassekladde', 0, '', '', '', 'gennemse', 'documents', bilagPostedFields($_POST));
			});
			$inserts = array_values(preg_grep('/^insert into kassekladde/', State::$writes));
			$this->assertCount(1, $inserts);
			$this->assertStringContainsString("values ('0','", $inserts[0]);
			$this->assertStringContainsString("','9')", $inserts[0]);
			$this->assertStringContainsString("dokument='faktura_2.pdf' where id = '3'", (string) end(State::$writes));
			$this->assertCount(1, glob($this->root . '/documents/' . self::DB . '/bilag/kladde_9/bilag_3_*') ?: array());
		}

		/** @return array<string, array{string[], string[]}> */
		public static function indsaetDescFiles(): array
		{
			return array(
				'own .desc and one whose name starts the same' => array(array('my.pdf', 'my.desc', 'mydesc.pdf', 'mydesc.desc'), array('mydesc.desc', 'mydesc.pdf', 'my.pdf')),
				'only another .desc starting the same' => array(array('my.pdf', 'mydesc.pdf', 'mydesc.desc'), array('mydesc.desc', 'mydesc.pdf', 'my.pdf')),
				'.desc shared with my.jpg' => array(array('my.pdf', 'my.jpg', 'my.desc'), array('my.desc', 'my.jpg', 'my.pdf')),
			);
		}

		/**
		 * Indsæt from the pool removes only the inserted file's own .desc.
		 *
		 * @param string[] $files In the pool before.
		 * @param string[] $expected In the pool after inserting my.pdf (the pool file itself stays, as before).
		 */
		#[DataProvider('indsaetDescFiles')]
		public function testIndsaetRemovesOnlyTheFilesOwnDesc(array $files, array $expected): void
		{
			foreach ($files as $file) file_put_contents($this->pool($file), $file);
			$_POST = array('indsaet_bilag' => 'Indsæt', 'puljefil' => 'my.pdf', 'csrf_token' => 'synthetic-token');
			$this->runPage(function () {
				\BilagFileHandlingFixture\upload_bilag(9, 'kassekladde', 3, '4', '', '', 'gennemse', 'documents', bilagPostedFields($_POST));
			});
			$after = array_values(array_diff(scandir($this->pool()), array('.', '..')));
			sort($after);
			sort($expected);
			$this->assertSame($expected, $after);
		}

		public function testIndsaetRefusesAPuljefilOutsideThePool(): void
		{
			$_POST = array('indsaet_bilag' => 'Indsæt', 'puljefil' => '../../outside/keep.txt', 'csrf_token' => 'synthetic-token');
			$this->runPage(function () {
				\BilagFileHandlingFixture\upload_bilag(9, 'kassekladde', 3, '4', '', '', 'gennemse', 'documents', bilagPostedFields($_POST));
			});
			$this->assertNoShell();
			$this->assertOutsideUntouched();
			$this->assertSame(array(), glob($this->root . '/documents/' . self::DB . '/bilag/kladde_9/*') ?: array());
			$this->assertSame(array(), State::$writes);
		}

		public function testUploadFormsCarryTheCsrfToken(): void
		{
			$output = $this->runPage(function () {
				\BilagFileHandlingFixture\upload(9, 'kassekladde', 3, '4', '', 'documents');
			});
			$this->assertSame(2, substr_count($output, 'name="csrf_token" value="synthetic-token"'));
		}

		public function testPageChecksTheCsrfTokenBeforeAnyAction(): void
		{
			// Code only: comments are left out, so a commented-out check does not count.
			$source = '';
			foreach (token_get_all((string) file_get_contents(__DIR__ . '/../../includes/bilag.php')) as $token) {
				if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) continue;
				$source .= is_array($token) ? $token[1] : $token;
			}
			$check = strpos($source, 'perm_require_post_csrf(false)');
			$this->assertNotFalse($check, 'the page checks the token of every POST');
			foreach (array("isset(\$_POST['indsaet_bilag'])", "\$funktion=='gennemse'", 'move_uploaded_file(') as $action) {
				$at = strpos($source, $action);
				$this->assertNotFalse($at, $action);
				$this->assertLessThan($at, $check, $action . ' comes after the check');
			}
		}

		/** @return array<string, array{array<string, string>, array<string, string>, string}> */
		public static function permissionRequests(): array
		{
			return array(
				'Historik: view a voucher' => array(array('kilde' => 'historik', 'kilde_id' => '5', 'filnavn' => 'a.pdf'), array(), 'debitor.konti|kreditor.konti'),
				'Historik: attach a file' => array(array(), array('kilde' => 'historik', 'kilde_id' => '5'), 'debitor.konti|kreditor.konti'),
				'kassekladde' => array(array('kilde' => 'kassekladde', 'kilde_id' => '9'), array(), 'finans.kassekladde'),
				'ordrer' => array(array('kilde' => 'ordrer', 'kilde_id' => '9'), array(), 'debitor.ordre|kreditor.ordre'),
				'pool via GET, other kilde' => array(array('funktion' => 'gennemse', 'kilde' => 'historik', 'kilde_id' => '5'), array(), 'finans.kassekladde'),
				'pool button' => array(array('kilde' => 'historik'), array('pulje' => 'Gennemse', 'kilde' => 'historik', 'kilde_id' => '5'), 'finans.kassekladde'),
				'insert from the pool' => array(array(), array('indsaet_bilag' => 'Indsæt', 'puljefil' => 'a.pdf', 'kilde' => 'historik', 'kilde_id' => '5'), 'finans.kassekladde'),
				'Slet in the pool' => array(array(), array('unlink' => 'Slet', 'kilde' => 'historik', 'kilde_id' => '5'), 'finans.kassekladde'),
			);
		}

		/**
		 * @param array<string, string> $get
		 * @param array<string, string> $post
		 */
		#[DataProvider('permissionRequests')]
		public function testPoolActionsNeedTheCashJournalRight(array $get, array $post, string $key): void
		{
			$this->assertTrue(function_exists('bilagPermissionKey'), 'includes/bilagFileFunc.php defines bilagPermissionKey()');
			$this->assertSame($key, bilagPermissionKey($get, $post));
		}

		/** @return array<string, array{array<string, mixed>, array<string, mixed>, bool}> */
		public static function poolKildeRequests(): array
		{
			return array(
				'Indsæt from the pool onto an order' => array(array(), array('indsaet_bilag' => 'Indsæt', 'puljefil' => 'a.pdf', 'kilde' => 'ordrer', 'kilde_id' => '7', 'bilag_id' => '12'), true),
				'Indsæt from the pool onto Historik' => array(array(), array('indsaet_bilag' => 'Indsæt', 'puljefil' => 'a.pdf', 'kilde' => 'historik', 'kilde_id' => '5'), true),
				'pool button for an order' => array(array('kilde' => 'ordrer'), array('pulje' => 'Gennemse', 'kilde' => 'ordrer', 'kilde_id' => '7'), true),
				'Slet for Historik' => array(array(), array('unlink' => 'Slet', 'kilde' => 'historik', 'kilde_id' => '5'), true),
				'Ret filnavn for an order' => array(array(), array('rename' => 'Ret filnavn', 'kilde' => 'ordrer', 'kilde_id' => '7'), true),
				'Gennemse via the address for Historik' => array(array('funktion' => 'gennemse', 'kilde' => 'historik', 'kilde_id' => '5'), array(), true),
				'Gennemse without a kilde' => array(array('funktion' => 'gennemse'), array(), true),
				'posted kilde as a list' => array(array(), array('indsaet_bilag' => 'Indsæt', 'puljefil' => 'a.pdf', 'kilde' => array('kassekladde'), 'kilde_id' => '9'), true),
				'address says kassekladde, form says ordrer' => array(array('kilde' => 'kassekladde', 'kilde_id' => '9'), array('indsaet_bilag' => 'Indsæt', 'puljefil' => 'a.pdf', 'kilde' => 'ordrer', 'kilde_id' => '7'), true),
				'Indsæt from the pool onto a cash journal line' => array(array(), array('indsaet_bilag' => 'Indsæt', 'puljefil' => 'a.pdf', 'kilde' => 'kassekladde', 'kilde_id' => '9', 'bilag_id' => '3'), false),
				'pool button from the cash journal' => array(array('kilde' => 'kassekladde'), array('pulje' => 'Gennemse', 'kilde' => 'kassekladde', 'kilde_id' => '9'), false),
				'Gennemse via the address for the cash journal' => array(array('funktion' => 'gennemse', 'kilde' => 'kassekladde', 'kilde_id' => '9'), array(), false),
				'Slet in the cash journal pool' => array(array(), array('unlink' => 'Slet', 'puljefil' => 'a.pdf', 'kilde' => 'kassekladde', 'kilde_id' => '9'), false),
				'not the pool: view an order voucher' => array(array('kilde' => 'ordrer', 'kilde_id' => '7', 'filnavn' => 'a.pdf'), array(), false),
				'not the pool: attach to Historik' => array(array(), array('kilde' => 'historik', 'kilde_id' => '5'), false),
				'not the pool: Indsæt an upload onto an order' => array(array(), array('indsaet_bilag' => 'Indsæt', 'puljefil' => '', 'kilde' => 'ordrer', 'kilde_id' => '7'), false),
			);
		}

		/**
		 * @param array<string, mixed> $get
		 * @param array<string, mixed> $post
		 */
		#[DataProvider('poolKildeRequests')]
		public function testPoolRequestForAnotherKildeIsRefused(array $get, array $post, bool $refused): void
		{
			$this->assertTrue(function_exists('bilagPoolRefused'), 'includes/bilagFileFunc.php defines bilagPoolRefused()');
			$this->assertSame($refused, bilagPoolRefused($get, $post));
		}

		public function testPageRefusesAPoolRequestForAnotherKildeBeforeAnyAction(): void
		{
			// Code only: comments are left out, so a commented-out check does not count.
			$source = '';
			foreach (token_get_all((string) file_get_contents(__DIR__ . '/../../includes/bilag.php')) as $token) {
				if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) continue;
				$source .= is_array($token) ? $token[1] : $token;
			}
			$check = strpos($source, 'if (bilagPoolRefused($_GET, $_POST)) {');
			$this->assertNotFalse($check, 'the page refuses a pool request for another kilde');
			$this->assertNotFalse(strpos($source, 'perm_refuse(', (int) $check), 'the refusal answers 403');
			$this->assertLessThan((int) strpos($source, 'perm_refuse(', (int) $check), $check);
			foreach (array("isset(\$_POST['indsaet_bilag'])", "\$funktion=='gennemse'", 'move_uploaded_file(') as $action) {
				$at = strpos($source, $action);
				$this->assertNotFalse($at, $action);
				$this->assertLessThan($at, $check, $action . ' comes after the check');
			}
		}

		public function testTempCopyRemovesADanglingLinkInsteadOfWritingThroughIt(): void
		{
			file_put_contents($this->pool('faktura_1.pdf'), '%PDF-1.4 pool');
			$temp = $this->root . '/temp/' . self::DB . '/pulje';
			mkdir($temp, 0777, true);
			// A dangling link with the shown file's name, and one with another name.
			symlink($this->root . '/outside/written-through.pdf', "$temp/faktura_1.pdf");
			symlink($this->root . '/outside/other-missing.pdf', "$temp/old.pdf");
			$this->assertTrue(bilagPoolTempCopy($this->pool(), $temp, 'faktura_1.pdf'));
			$this->assertFileDoesNotExist($this->root . '/outside/written-through.pdf');
			$this->assertFalse(is_link("$temp/faktura_1.pdf"));
			$this->assertSame('%PDF-1.4 pool', file_get_contents("$temp/faktura_1.pdf"));
			$this->assertFalse(is_link("$temp/old.pdf"));
			$this->assertSame(array('faktura_1.pdf'), array_values(array_diff(scandir($temp), array('.', '..'))));
		}

		public function testTempCopyClearsHiddenNamesToo(): void
		{
			file_put_contents($this->pool('.skjult.pdf'), '%PDF-1.4 hidden pool');
			$temp = $this->root . '/temp/' . self::DB . '/pulje';
			mkdir($temp, 0777, true);
			symlink($this->root . '/outside/written-through.pdf', "$temp/.skjult.pdf");
			file_put_contents("$temp/.old", 'old copy');
			$this->assertTrue(bilagPoolTempCopy($this->pool(), $temp, '.skjult.pdf'));
			$this->assertFileDoesNotExist($this->root . '/outside/written-through.pdf');
			$this->assertFalse(is_link("$temp/.skjult.pdf"));
			$this->assertSame('%PDF-1.4 hidden pool', file_get_contents("$temp/.skjult.pdf"));
			$this->assertSame(array('.skjult.pdf'), array_values(array_diff(scandir($temp), array('.', '..'))));
		}

		public function testTempCopyIsNotWrittenWhenItsNameCannotBeCleared(): void
		{
			file_put_contents($this->pool('faktura_1.pdf'), '%PDF-1.4 pool');
			$temp = $this->root . '/temp/' . self::DB . '/pulje';
			// A folder with the copy's name stays (as rm * left folders): no copy, the folder and its file unchanged.
			mkdir("$temp/faktura_1.pdf", 0777, true);
			file_put_contents("$temp/faktura_1.pdf/inside.txt", 'keep');
			$this->assertFalse(bilagPoolTempCopy($this->pool(), $temp, 'faktura_1.pdf'));
			$this->assertSame('keep', file_get_contents("$temp/faktura_1.pdf/inside.txt"));
			$this->assertSame(array('inside.txt'), array_values(array_diff(scandir("$temp/faktura_1.pdf"), array('.', '..'))));
			unlink("$temp/faktura_1.pdf/inside.txt");
			rmdir("$temp/faktura_1.pdf");
			// A read-only temp folder: a visible link and a hidden regular file with the copy's name stay as they are, no
			// copy, nothing written through the link, and no PHP warning. Root (the CI container) may write in a 0555
			// folder anyway, so this part runs only where chmod really makes the folder read-only.
			symlink($this->root . '/outside/written-through.pdf', "$temp/faktura_1.pdf");
			file_put_contents($this->pool('.skjult.pdf'), '%PDF-1.4 hidden pool');
			file_put_contents("$temp/.skjult.pdf", 'earlier copy');
			chmod($temp, 0555);
			if (is_writable($temp)) {
				chmod($temp, 0777);
			} else {
				$warnings = array();
				set_error_handler(function (int $errno, string $errstr) use (&$warnings): bool {
					$warnings[] = $errstr;
					return true;
				});
				try {
					$visible = bilagPoolTempCopy($this->pool(), $temp, 'faktura_1.pdf');
					$hidden = bilagPoolTempCopy($this->pool(), $temp, '.skjult.pdf');
				} finally {
					restore_error_handler();
					chmod($temp, 0777);
				}
				$this->assertSame(array(), $warnings, 'no PHP warning');
				$this->assertFalse($visible);
				$this->assertFalse($hidden);
				$this->assertTrue(is_link("$temp/faktura_1.pdf"));
				$this->assertFileDoesNotExist($this->root . '/outside/written-through.pdf');
				$this->assertSame('earlier copy', file_get_contents("$temp/.skjult.pdf"));
			}
			unlink("$temp/.skjult.pdf");
			// The temp folder itself is a link: no copy, nothing written where it points.
			unlink("$temp/faktura_1.pdf");
			rmdir($temp);
			mkdir($this->root . '/outside/elsewhere');
			symlink($this->root . '/outside/elsewhere', $temp);
			$this->assertFalse(bilagPoolTempCopy($this->pool(), $temp, 'faktura_1.pdf'));
			$this->assertSame(array(), array_values(array_diff(scandir($this->root . '/outside/elsewhere'), array('.', '..'))));
		}

		/** @return array<string, array{mixed, string}> */
		public static function fileNames(): array
		{
			return array(
				'plain' => array('faktura_1.pdf', 'faktura_1.pdf'),
				'spaces and quote kept exactly' => array(" kunde's bilag.pdf ", " kunde's bilag.pdf "),
				'empty' => array('', ''),
				'dot' => array('.', ''),
				'dot dot' => array('..', ''),
				'relative path' => array('../a.pdf', ''),
				'absolute path' => array('/etc/hosts', ''),
				'backslash' => array('a\\b.pdf', ''),
				'newline' => array("a\nb.pdf", ''),
				'nul' => array("a\0b.pdf", ''),
				'array' => array(array('a.pdf'), ''),
				'null' => array(null, ''),
			);
		}

		#[DataProvider('fileNames')]
		public function testBilagFileNameAcceptsOnlyABareName(mixed $name, string $expected): void
		{
			$this->assertTrue(function_exists('bilagFileName'), 'includes/bilagFileFunc.php defines bilagFileName()');
			$this->assertSame($expected, bilagFileName($name));
		}

		public function testBilagFileInFolderResolvesOnlyFilesInThatFolder(): void
		{
			$this->assertTrue(function_exists('bilagFileInFolder'), 'includes/bilagFileFunc.php defines bilagFileInFolder()');
			file_put_contents($this->pool('a.pdf'), '%PDF-1.4');
			mkdir($this->pool('mappe'));
			symlink($this->root . '/outside/keep.txt', $this->pool('link.pdf'));
			$this->assertSame(realpath($this->pool('a.pdf')), bilagFileInFolder('../documents/' . self::DB . '/pulje', 'a.pdf'));
			$this->assertSame('', bilagFileInFolder('../documents/' . self::DB . '/pulje', 'mangler.pdf'));
			$this->assertSame('', bilagFileInFolder('../documents/' . self::DB . '/pulje', 'mappe'));
			$this->assertSame('', bilagFileInFolder('../documents/' . self::DB . '/pulje', 'link.pdf'));
			$this->assertSame('', bilagFileInFolder('../documents/' . self::DB . '/pulje', '../../../outside/keep.txt'));
			$this->assertSame('', bilagFileInFolder('../documents/mangler/pulje', 'a.pdf'));
		}

		/** @return array<string, array{array<string, string>, string[]}> */
		public static function formAndAddressDiffer(): array
		{
			return array(
				'Slet: the form names a.pdf, the address b.pdf' => array(array('unlink' => 'Slet', 'puljefil' => 'a.pdf'), array('b.desc', 'b.pdf')),
				'Ret filnavn: the form names a.pdf, the address b.pdf' => array(array('rename' => 'Ret filnavn', 'puljefil' => 'a.pdf', 'newFileName' => 'c'), array('a.desc', 'b.desc', 'b.pdf', 'c.pdf')),
				'Slet without a posted name' => array(array('unlink' => 'Slet'), array('a.desc', 'a.pdf', 'b.desc', 'b.pdf')),
				'Ret filnavn without a posted name' => array(array('rename' => 'Ret filnavn', 'newFileName' => 'c'), array('a.desc', 'a.pdf', 'b.desc', 'b.pdf')),
			);
		}

		/**
		 * Slet and Ret filnavn change only the file the form posts; the address only chooses the file that is shown.
		 *
		 * @param array<string, string> $post
		 * @param string[] $expected The pool afterwards.
		 */
		#[DataProvider('formAndAddressDiffer')]
		public function testWriteActionsUseOnlyThePostedName(array $post, array $expected): void
		{
			file_put_contents($this->pool('a.pdf'), '%PDF-1.4 a');
			file_put_contents($this->pool('a.desc'), "bilag: 1\n");
			file_put_contents($this->pool('b.pdf'), '%PDF-1.4 b');
			file_put_contents($this->pool('b.desc'), "bilag: 2\n");
			$_POST = $post + array('csrf_token' => 'synthetic-token');
			$this->browse('b.pdf');
			$this->assertSame($expected, array_values(array_diff(scandir($this->pool()), array('.', '..'))));
			$this->assertSame('%PDF-1.4 b', file_get_contents($this->pool('b.pdf')));
			$this->assertSame("bilag: 2\n", file_get_contents($this->pool('b.desc')));
		}

		/** @return array<string, array{array<string, string>}> */
		public static function refusedRenames(): array
		{
			return array(
				'posted file no longer in the pool' => array(array('puljefil' => 'gone.pdf')),
				'no posted name' => array(array()),
			);
		}

		/**
		 * A refused Ret filnavn changes nothing in the pool: not even the automatic steps of the pool page run.
		 *
		 * @param array<string, string> $post
		 */
		#[DataProvider('refusedRenames')]
		public function testARefusedRenameChangesNothing(array $post): void
		{
			file_put_contents($this->pool('x y.pdf'), '%PDF-1.4 x');
			file_put_contents($this->pool('kvittering æ.pdf'), '%PDF-1.4 k');
			file_put_contents($this->pool('foto.jpg'), 'jpeg bytes');
			touch($this->root . '/bin/convert-works');
			$before = array();
			foreach (array_diff(scandir($this->pool()), array('.', '..')) as $file) $before[$file] = file_get_contents($this->pool($file));
			$_POST = array('rename' => 'Ret filnavn', 'newFileName' => 'nyt', 'csrf_token' => 'synthetic-token') + $post;
			$this->bilag = '4&5';
			$this->fokus = 'Køb & salg "1"';
			$output = $this->browse('x y.pdf');
			$after = array();
			foreach (array_diff(scandir($this->pool()), array('.', '..')) as $file) $after[$file] = file_get_contents($this->pool($file));
			$this->assertSame($before, $after);
			$this->assertFileDoesNotExist($this->root . '/bin/convert.args');
			$this->assertStringNotContainsString('name="gennemse"', $output);
			$this->assertSame(1, preg_match('/<a href="([^"]*)">/', $output, $m));
			$query = array();
			parse_str((string) parse_url(html_entity_decode($m[1], ENT_QUOTES), PHP_URL_QUERY), $query);
			$this->assertSame('gennemse', $query['funktion']);
			$this->assertSame('Køb & salg "1"', $query['fokus']);
			$this->assertSame('4&5', $query['bilag']);
		}

		/** « invoice.pdf» and «invoice.pdf» are two files: choosing the first never reaches the second or its .desc. */
		public function testANameWithALeadingSpaceIsItsOwnFile(): void
		{
			file_put_contents($this->pool(' invoice.pdf'), '%PDF-1.4 first');
			file_put_contents($this->pool('invoice.pdf'), '%PDF-1.4 second');
			file_put_contents($this->pool('invoice.desc'), "bilag: 4\n");
			$output = $this->browse(' invoice.pdf');
			$this->assertStringContainsString('name="puljefil" value=" invoice.pdf"', $output);
			$this->assertStringContainsString('action="bilag.php?funktion=gennemse&puljefil=%20invoice.pdf"', $output);
			$this->assertSame('%PDF-1.4 first', file_get_contents($this->root . '/temp/' . self::DB . '/pulje/ invoice.pdf'));
			$_POST = array('unlink' => 'Slet', 'puljefil' => ' invoice.pdf', 'csrf_token' => 'synthetic-token');
			$this->browse(' invoice.pdf');
			$this->assertFileDoesNotExist($this->pool(' invoice.pdf'));
			$this->assertSame('%PDF-1.4 second', file_get_contents($this->pool('invoice.pdf')));
			$this->assertFileExists($this->pool('invoice.desc'));
		}

		/** Two pool names for one file (a link to another voucher in the pool): Slet of the link removes nothing. */
		public function testSletNeverFollowsALinkInThePool(): void
		{
			file_put_contents($this->pool('faktura_1.pdf'), '%PDF-1.4 first');
			file_put_contents($this->pool('faktura_1.desc'), "bilag: 4\n");
			symlink($this->pool('faktura_1.pdf'), $this->pool('genvej.pdf'));
			$_POST = array('unlink' => 'Slet', 'puljefil' => 'genvej.pdf', 'csrf_token' => 'synthetic-token');
			$this->browse('genvej.pdf');
			$this->assertSame('%PDF-1.4 first', file_get_contents($this->pool('faktura_1.pdf')));
			$this->assertFileExists($this->pool('faktura_1.desc'));
			$this->assertTrue(is_link($this->pool('genvej.pdf')));
			$this->assertSame('', bilagFileInFolder('../documents/' . self::DB . '/pulje', 'genvej.pdf'));
			$this->assertNoShell();
		}

		public function testBilagRunProgramPassesArgumentsUnchanged(): void
		{
			$this->assertTrue(function_exists('bilagRunProgram'), 'includes/bilagFileFunc.php defines bilagRunProgram()');
			if (!function_exists('proc_open')) {
				$this->markTestSkipped('proc_open is not available');
			}
			$recorder = $this->root . '/recorder';
			file_put_contents($recorder, "#!/bin/sh\nfor a in \"\$@\"; do printf '%s\\n' \"\$a\"; done > \"\$(dirname \"\$0\")/args\"\nexit 3\n");
			chmod($recorder, 0755);
			$args = array('a b.jpg', "kunde's;bilag.pdf", '$HOME', '50%');
			$this->assertSame(3, bilagRunProgram(array_merge(array($recorder), $args)));
			$this->assertSame(implode("\n", $args) . "\n", file_get_contents($this->root . '/args'));
			$this->assertSame(-1, bilagRunProgram(array()));
		}
	}
}
