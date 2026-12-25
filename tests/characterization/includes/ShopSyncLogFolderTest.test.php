<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// tests/characterization/includes/ShopSyncLogFolderTest.test.php
//
// SST-1263: sync_shop_price() and sync_shop_vare() in includes/std_func.php write their log to temp/<db>/rest_api.log.
// When that folder was missing (temp/ itself missing, as in a new installation or a fresh checkout), fopen() returned
// false and the first fwrite() ended the request with a TypeError: Gem on the item card calls sync_shop_price() for
// an item without stock control, also in an account without a webshop. They now make temp/ and temp/<db>
// (shopSyncLogFolder(), sharedDirectory()) and log to memory when temp/<db> is not a folder (a file in the way, or a
// database name with a path in it).
// The functions are lifted out of std_func.php by token and run in their own namespace with __DIR__ pointing into a
// scratch installation, whose stubs answer an account without a webshop (no grupper row art API). Each case runs in
// the system temp folder and inside the checkout, with and without a configured shared group
// (SALDI_SHARED_FILE_GROUP), so both of sharedDirectory()'s branches are met where the folders allow it.
//
// History:
// 20261225 CL/MMR SST-1263 Created.
final class ShopSyncLogFolderTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';
    private const NS = 'ShopSyncLogFolderFixture';
    private const DB = 'shopsynclog_1';

    /** @var string The scratch installation's includes/ folder, which the lifted functions take for their __DIR__. */
    public static $includesDir = '';

    /** @var string Scratch installation root of the current case. */
    private $root = '';

    /** @var string|false SALDI_SHARED_FILE_GROUP before the case. */
    private $group = false;

    /** @var list<string> Warnings raised by the last call. */
    private $warnings = array();

    public static function setUpBeforeClass(): void
    {
        require_once self::ROOT . '/includes/sharedFile.php'; // sharedDirectory()
        if (!function_exists(self::NS . '\sync_shop_price')) {
            $source = (string)file_get_contents(self::ROOT . '/includes/std_func.php');
            $code = '';
            foreach (array('shopSyncLogFolder', 'sync_shop_price', 'sync_shop_vare') as $name) {
                $function = self::functionSource($source, $name);
                if ($function === '' && $name !== 'shopSyncLogFolder') { // the helper is new; the syncs must be there
                    self::fail("$name() is gone from includes/std_func.php");
                }
                $code .= $function;
            }
            $code = str_replace('__DIR__', '\\' . self::class . '::$includesDir', $code);
            eval('namespace ' . self::NS . ';' . self::STUBS . $code);
        }
    }

    protected function setUp(): void
    {
        $this->group = getenv('SALDI_SHARED_FILE_GROUP');
        $GLOBALS['db'] = self::DB;
    }

    protected function tearDown(): void
    {
        putenv($this->group === false ? 'SALDI_SHARED_FILE_GROUP' : 'SALDI_SHARED_FILE_GROUP=' . $this->group);
        if ($this->root !== '') {
            self::remove($this->root);
        }
    }

    /** @return array<string, array{string, bool}> where the scratch installation is, and whether a shared group is configured */
    public static function places(): array
    {
        return array(
            'system temp'               => array('system', false),
            'system temp, shared group' => array('system', true),
            'checkout'                  => array('checkout', false),
            'checkout, shared group'    => array('checkout', true),
        );
    }

    /** The reported case: no temp/ at all. The folders are made and both syncs answer as for an account without a webshop. */
    #[DataProvider('places')]
    public function testTheSyncsMakeTheMissingFolderAndAnswer(string $place, bool $group): void
    {
        $this->install($place, $group);

        self::assertSame('no api', $this->call('sync_shop_price', 7));
        self::assertSame(array(), $this->warnings, 'no warning');
        self::assertDirectoryExists($this->root . '/temp/' . self::DB);
        self::assertSame('no api', $this->call('sync_shop_vare', 7, 0, 1));
        self::assertSame(array(), $this->warnings, 'no warning');
        self::assertSame(2, substr_count((string)file_get_contents($this->root . '/temp/' . self::DB . '/rest_api.log'), 'no api'), 'both syncs logged to the file');
    }

    /** @return array<string, array{string, bool, string}> the places, each with a file where temp/ or temp/<db> should be */
    public static function blockedPlaces(): array
    {
        $cases = array();
        foreach (self::places() as $label => $place) {
            foreach (array('temp', 'temp/' . self::DB) as $blocked) {
                $cases["$label, file at $blocked"] = array($place[0], $place[1], $blocked);
            }
        }
        return $cases;
    }

    /** A file in the way of a folder: it is left as it is, both syncs log to memory and answer, with no warning. */
    #[DataProvider('blockedPlaces')]
    public function testAFileInTheWayIsLeftAndTheLogGoesToMemory(string $place, bool $group, string $blocked): void
    {
        $this->install($place, $group);
        if ($blocked !== 'temp') {
            mkdir($this->root . '/temp', 0700);
        }
        file_put_contents($this->root . '/' . $blocked, 'not a folder');

        foreach (array(array('sync_shop_price', 7), array('sync_shop_vare', 7, 0, 1)) as $call) {
            self::assertSame('no api', $this->call(...$call), $call[0]);
            self::assertSame(array(), $this->warnings, $call[0] . ': no warning');
        }
        self::assertSame('not a folder', file_get_contents($this->root . '/' . $blocked), 'the file in the way is unchanged');
    }

    /** An existing folder is used as before. */
    #[DataProvider('places')]
    public function testAnExistingFolderIsUsed(string $place, bool $group): void
    {
        $this->install($place, $group);
        mkdir($this->root . '/temp/' . self::DB, 0700, true);

        self::assertSame('no api', $this->call('sync_shop_price', 7));
        self::assertSame(array(), $this->warnings);
        self::assertStringContainsString('no api', (string)file_get_contents($this->root . '/temp/' . self::DB . '/rest_api.log'));
    }

    /** @return array<string, array{string}> database names that are not one folder name */
    public static function namesThatAreNotFolders(): array
    {
        return array('empty' => array(''), 'dot' => array('.'), 'dot dot' => array('..'), 'path' => array('a/b'));
    }

    /** A database name with a path in it makes nothing on disk; the syncs log to memory. */
    #[DataProvider('namesThatAreNotFolders')]
    public function testANameThatIsNotAFolderWritesNothingToDisk(string $db): void
    {
        $this->install('system', false);
        $GLOBALS['db'] = $db;

        self::assertSame('no api', $this->call('sync_shop_price', 7));
        self::assertSame('no api', $this->call('sync_shop_vare', 7, 0, 1));
        self::assertSame(array(), $this->warnings);
        self::assertFileDoesNotExist($this->root . '/temp', 'nothing is made');
    }

    /** A scratch installation (only includes/) in the system temp folder or inside the checkout, with or without a shared group. */
    private function install(string $place, bool $group): void
    {
        $base = $place === 'system' ? sys_get_temp_dir() : dirname(__DIR__);
        $this->root = $base . '/.shop_sync_log_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/includes', 0775, true);
        self::$includesDir = $this->root . '/includes';
        if ($group && function_exists('posix_getgrgid')) {
            $name = posix_getgrgid(posix_getegid());
            putenv('SALDI_SHARED_FILE_GROUP=' . ($name['name'] ?? ''));
        } else {
            putenv('SALDI_SHARED_FILE_GROUP');
        }
    }

    /**
     * Calls a lifted function and records its warnings; an error it throws (the TypeError) fails the test.
     *
     * @param mixed ...$args
     * @return mixed
     */
    private function call(string $function, ...$args)
    {
        $this->warnings = array();
        set_error_handler(function (int $errno, string $errstr): bool {
            $this->warnings[] = $errstr;
            return true;
        });
        $errorLog = ini_set('error_log', '/dev/null'); // sharedDirectory()'s note that a scratch folder has no shared group
        try {
            return call_user_func_array(self::NS . '\\' . $function, $args);
        } finally {
            ini_set('error_log', $errorLog === false ? '' : $errorLog);
            restore_error_handler();
        }
    }

    /** Removes the scratch installation. */
    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: array() as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    /**
     * Source of a function in a file, cut out by token wherever it is declared (std_func.php declares its functions
     * inside function_exists() guards); '' when it is not there.
     */
    private static function functionSource(string $source, string $name): string
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            $j = $i + 1;
            while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $name) {
                continue;
            }
            $code = '';
            $level = 0;
            for ($k = $i; $k < $count; $k++) {
                $part = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                $code .= $part;
                if ($part === '{' || (is_array($tokens[$k]) && in_array($tokens[$k][0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
                    $level++;
                } elseif ($part === '}' && --$level === 0) {
                    return $code . "\n";
                }
            }
        }
        return '';
    }

    /** An account without a webshop: no grupper row of art API, so both syncs stop at 'no api'. */
    private const STUBS = <<<'PHP'
        function db_select($sql, $where = '') {
            return new \ArrayIterator(array());
        }
        function db_fetch_array($result) {
            if (!$result->valid()) {
                return false;
            }
            $row = $result->current();
            $result->next();
            return $row;
        }
        function &shopSyncSentSets() {
            static $sets = array();
            return $sets;
        }
        function shopSyncFlushRunning() {
            return false;
        }

        PHP;
}
