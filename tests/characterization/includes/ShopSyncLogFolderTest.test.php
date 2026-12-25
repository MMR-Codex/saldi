<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// tests/characterization/includes/ShopSyncLogFolderTest.test.php
//
// SST-1263: sync_shop_price() and sync_shop_vare() in includes/std_func.php write their log to temp/<db>/rest_api.log.
// When that folder was missing (temp/ itself missing, as in a new installation or a fresh checkout), fopen() returned
// false and the first fwrite() ended the request with a TypeError: Gem on the item card calls sync_shop_price() for
// every item, also in an account without a webshop. They now make temp/ and temp/<db> (shopSyncLogFolder(),
// sharedDirectory()) and log to memory when the folder cannot be made.
// The functions are lifted out of std_func.php by token and run in their own namespace with __DIR__ pointing into a
// scratch installation, whose stubs answer an account without a webshop (no grupper row art API).
//
// History:
// 20261225 CL/MMR SST-1263 Created.
final class ShopSyncLogFolderTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';
    private const NS = 'ShopSyncLogFolderFixture';
    private const DB = 'shopsynclog_1';

    /** @var string Scratch installation root: includes/ is where the lifted functions think they live. */
    private static $root = '';

    /** @var list<string> Warnings raised by the last call. */
    private $warnings = array();

    public static function setUpBeforeClass(): void
    {
        require_once self::ROOT . '/includes/sharedFile.php'; // sharedDirectory()
        self::$root = sys_get_temp_dir() . '/shop_sync_log_' . bin2hex(random_bytes(4));
        mkdir(self::$root . '/includes', 0700, true);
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
            $code = str_replace('__DIR__', var_export(self::$root . '/includes', true), $code);
            eval('namespace ' . self::NS . ';' . self::STUBS . $code);
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::clean();
        if (is_dir(self::$root . '/includes')) {
            rmdir(self::$root . '/includes');
        }
        if (is_dir(self::$root)) {
            rmdir(self::$root);
        }
    }

    protected function setUp(): void
    {
        self::clean();
        $GLOBALS['db'] = self::DB;
    }

    /** The reported case: no temp/ at all. The folder is made and the sync answers as for any account without a webshop. */
    public function testThePriceSyncMakesTheMissingFolderAndAnswers(): void
    {
        self::assertSame('no api', $this->call('sync_shop_price', 7));
        self::assertDirectoryExists(self::$root . '/temp/' . self::DB);
        self::assertStringContainsString('no api', (string)file_get_contents(self::$root . '/temp/' . self::DB . '/rest_api.log'));
    }

    public function testTheStockSyncMakesTheMissingFolderAndAnswers(): void
    {
        self::assertSame('no api', $this->call('sync_shop_vare', 7, 0, 1));
        self::assertStringContainsString('no api', (string)file_get_contents(self::$root . '/temp/' . self::DB . '/rest_api.log'));
    }

    /** temp/ cannot be made (a file is in its place): both syncs log to memory and still answer. */
    public function testAFolderThatCannotBeMadeIsLoggedToMemory(): void
    {
        file_put_contents(self::$root . '/temp', 'not a folder');
        self::assertSame('no api', $this->call('sync_shop_price', 7));
        self::assertSame('no api', $this->call('sync_shop_vare', 7, 0, 1));
        self::assertFileDoesNotExist(self::$root . '/temp/' . self::DB . '/rest_api.log');
    }

    /** An existing folder is used as before. */
    public function testAnExistingFolderIsUsed(): void
    {
        mkdir(self::$root . '/temp/' . self::DB, 0700, true);
        self::assertSame('no api', $this->call('sync_shop_price', 7));
        self::assertSame(array(), $this->warnings);
        self::assertStringContainsString('no api', (string)file_get_contents(self::$root . '/temp/' . self::DB . '/rest_api.log'));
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

    /** Removes what a test left in the scratch installation (temp/ as a folder or as a file). */
    private static function clean(): void
    {
        $temp = self::$root . '/temp';
        if (is_file($temp)) {
            unlink($temp);
            return;
        }
        if (is_dir($temp . '/' . self::DB)) {
            foreach (glob($temp . '/' . self::DB . '/*') ?: array() as $file) {
                unlink($file);
            }
            rmdir($temp . '/' . self::DB);
        }
        if (is_dir($temp)) {
            rmdir($temp);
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
