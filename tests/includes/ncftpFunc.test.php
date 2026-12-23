<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/ncftpFunc.php';

/**
 * ncftpRun() takes the FTP settings a user saved under Indstillinger and hands them to ncftp.
 * A fake ncftp in a temp folder records what it was given, so the tests can show that valid
 * values arrive unchanged and that other values never reach a shell (SST-1052).
 */
final class ncftpFunc extends TestCase
{
    private string $root = '';
    private string $work = '';
    private mixed $savedExecPath = null;
    private string|false $savedErrorLog = false;

    protected function setUp(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }
        $this->root = sys_get_temp_dir() . '/ncftpFunc_' . bin2hex(random_bytes(4));
        $this->work = $this->root . '/work';
        mkdir($this->root . '/bin', 0777, true);
        mkdir($this->work, 0777, true);
        // The fake ncftp writes its arguments (one per line), its stdin and its working folder next to itself.
        $stub = "#!/bin/sh\n"
            . "dir=\$(dirname \"\$0\")\n"
            . "printf '%s\\n' \"\$#\" > \"\$dir/argc\"\n"
            . "for a in \"\$@\"; do printf '%s\\n' \"\$a\"; done > \"\$dir/args\"\n"
            . "cat > \"\$dir/stdin\"\n"
            . "pwd > \"\$dir/cwd\"\n"
            . "echo 'ncftp output'\n";
        file_put_contents($this->root . '/bin/ncftp', $stub);
        chmod($this->root . '/bin/ncftp', 0755);
        $this->savedExecPath = $GLOBALS['exec_path'] ?? null;
        $GLOBALS['exec_path'] = $this->root . '/bin';
        // A refused call writes one line to the PHP error log; keep it in the temp folder.
        $this->savedErrorLog = ini_get('error_log');
        ini_set('error_log', $this->root . '/php-error.log');
    }

    protected function tearDown(): void
    {
        $GLOBALS['exec_path'] = $this->savedExecPath;
        ini_set('error_log', (string)$this->savedErrorLog);
        if ($this->root === '' || !is_dir($this->root)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            ($item->isDir() && !$item->isLink()) ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    private function stubRan(): bool
    {
        return file_exists($this->root . '/bin/args');
    }

    public function testValidValuesReachNcftpUnchanged(): void
    {
        $ok = ncftpRun('ftp.example.test', 'bruger', 'kode%21', array('cd bilag', 'cd kladde_7', 'get bilag_12', 'bye'), $this->work, 'ftplog');

        $this->assertTrue($ok);
        $this->assertSame("1\n", file_get_contents($this->root . '/bin/argc'));
        $this->assertSame("ftp://bruger:kode%21@ftp.example.test\n", file_get_contents($this->root . '/bin/args'));
        $this->assertSame("cd bilag\ncd kladde_7\nget bilag_12\nbye\n", file_get_contents($this->root . '/bin/stdin'));
        $this->assertSame(realpath($this->work) . "\n", file_get_contents($this->root . '/bin/cwd'));
        $this->assertSame("ncftp output\n", file_get_contents($this->work . '/ftplog'));
    }

    public function testLogIsOverwrittenOrAppended(): void
    {
        ncftpRun('h', 'u', 'p', array('bye'), $this->work, 'ftplog');
        ncftpRun('h', 'u', 'p', array('bye'), $this->work, 'ftplog', true);
        $this->assertSame("ncftp output\nncftp output\n", file_get_contents($this->work . '/ftplog'));

        ncftpRun('h', 'u', 'p', array('bye'), $this->work, 'ftplog');
        $this->assertSame("ncftp output\n", file_get_contents($this->work . '/ftplog'));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function shellCharacters(): array
    {
        return array(
            'semicolon in server' => array('h;x;', 'u', 'p'),
            'pipe in user' => array('h', 'u|x', 'p'),
            'dollar and parentheses in user' => array('h', 'u$(x)', 'p'),
            'backticks in password' => array('h', 'u', 'p`x`'),
            'quotes in password' => array('h', 'u', "p' ; x ; '"),
            'ampersand in server' => array('h&&x', 'u', 'p'),
        );
    }

    /**
     * @dataProvider shellCharacters
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('shellCharacters')]
    public function testShellCharactersArePassedAsOneLiteralArgument(string $host, string $user, string $pass): void
    {
        ncftpRun($host, $user, $pass, array('bye'), $this->work, 'ftplog');

        $this->assertSame("1\n", file_get_contents($this->root . '/bin/argc'));
        $this->assertSame('ftp://' . $user . ':' . $pass . '@' . $host . "\n", file_get_contents($this->root . '/bin/args'));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function controlCharacters(): array
    {
        return array(
            'line break in server' => array("h\nx", 'u', 'p', 'bilag'),
            'line break in user' => array('h', "u\nx", 'p', 'bilag'),
            'carriage return in password' => array('h', 'u', "p\r", 'bilag'),
            'line break in folder' => array('h', 'u', 'p', "bilag\nx"),
            'nul byte in folder' => array('h', 'u', 'p', "bilag\0x"),
            'tab in server' => array("h\tx", 'u', 'p', 'bilag'),
        );
    }

    /**
     * @dataProvider controlCharacters
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('controlCharacters')]
    public function testControlCharactersStopTheCallBeforeNcftpStarts(string $host, string $user, string $pass, string $folder): void
    {
        $ok = ncftpRun($host, $user, $pass, array("cd $folder", 'get bilag_1', 'bye'), $this->work, 'ftplog');

        $this->assertFalse($ok);
        $this->assertFalse($this->stubRan());
        $this->assertFileDoesNotExist($this->work . '/ftplog');
    }

    public function testFtpValueIsSafe(): void
    {
        $this->assertTrue(ftpValueIsSafe('ftp.example.test/'));
        $this->assertTrue(ftpValueIsSafe('Bilag og dokumenter æøå'));
        $this->assertTrue(ftpValueIsSafe(''));
        $this->assertTrue(ftpValueIsSafe(null));
        $this->assertFalse(ftpValueIsSafe("a\nb"));
        $this->assertFalse(ftpValueIsSafe("a\rb"));
        $this->assertFalse(ftpValueIsSafe("a\x7fb"));
    }

    public function testCommandsThatAreNotAListRunNothing(): void
    {
        // e.g. file() returned false because the command file could not be read
        $this->assertFalse(ncftpRun('h', 'u', 'p', false, $this->work, 'ftplog'));
        $this->assertFalse($this->stubRan());
    }

    public function testCanRunMatchesWhatRunAccepts(): void
    {
        $this->assertTrue(ncftpCanRun('h', 'u', 'p', array('cd bilag', 'bye')));
        $this->assertTrue(ncftpCanRun('h', 'u;x', 'p`x`', array('cd a b', 'bye')));
        $this->assertFalse(ncftpCanRun('h', 'u', 'p', array('cd a;b', 'bye')));
        $this->assertFalse(ncftpCanRun('h', 'u', 'p', array("cd bilag\t", 'bye')));
        $this->assertFalse(ncftpCanRun("h\n", 'u', 'p', array('bye')));
        $this->assertFalse(ncftpCanRun('h', 'u', 'p', false));
        $this->assertFalse($this->stubRan());
    }

    /**
     * ncftp's command parser ends a command at ";", so folder and file names on a command line must not contain it.
     * Other characters stay ordinary text.
     */
    public function testCommandLinesRefuseSemicolonOnly(): void
    {
        foreach (array('cd bilag;x', 'cd bilag ; x', 'put a;b', ';') as $line) {
            $this->assertFalse(ncftpCanRun('h', 'u', 'p', array($line, 'bye')), $line);
            $this->assertFalse(ncftpRun('h', 'u', 'p', array($line, 'bye'), $this->work, 'ftplog'), $line);
        }
        $this->assertFalse($this->stubRan());
        foreach (array('set confirm-close no', 'put kreditor.csv kreditor.csv', ' delete afdelinger.csv', 'cd Bilag 2026', 'cd Arkiv+2026',
            'cd Salg & Marketing', 'cd a!b', 'cd (2026)', 'cd a,b=c@d:e%f#g', "cd bilag\xc3\xa6", "cd bilag\xe6") as $line) {
            $this->assertTrue(ncftpCanRun('h', 'u', 'p', array($line, 'bye')), $line);
        }
        $this->assertTrue(ftpCommandValueIsSafe('Arkiv+2026'));
        $this->assertFalse(ftpCommandValueIsSafe('bilag;x'));
        $this->assertFalse(ftpCommandValueIsSafe("bilag\nx"));
        // Server, user and password are in the URL argument, not on a command line.
        $this->assertTrue(ncftpCanRun('h', 'u;x', 'p;!$`x`', array('bye')));
    }

    /**
     * When ncftp is not started because of a refused value, the PHP error log gets one line saying so,
     * without the server, user, password or folder.
     */
    public function testRefusedCallIsLoggedWithoutTheValues(): void
    {
        $this->assertFalse(ncftpRun('ftp.example.test', 'bruger7', 'hemmelig7', array('cd bilag;x', 'bye'), $this->work, 'ftplog'));
        $this->assertFalse(ncftpRun('ftp.example.test', 'bruger7', "hemmelig7\n", array('cd bilag', 'bye'), $this->work, 'ftplog'));
        $this->assertFalse($this->stubRan());
        $log = (string)file_get_contents($this->root . '/php-error.log');
        $this->assertSame(1, substr_count($log, 'ncftp not started: a stored FTP folder or file name contains ";"'));
        $this->assertSame(1, substr_count($log, 'ncftp not started: a stored FTP value (server, user, password, folder or file name) contains a control character'));
        foreach (array('ftp.example.test', 'bruger7', 'hemmelig7', 'bilag') as $value) {
            $this->assertStringNotContainsString($value, $log);
        }
    }

    public function testMissingWorkFolderRunsNothing(): void
    {
        $this->assertFalse(ncftpRun('h', 'u', 'p', array('bye'), $this->root . '/missing', 'ftplog'));
        $this->assertFalse($this->stubRan());
    }

    /**
     * Replaces the recording stub with a small FTP stand-in on bin/server that behaves like ncftp: a cd into a folder
     * that does not exist is reported and the stand-in goes on in the folder it was in, and it exits with 0 anyway.
     * put [-z <local> <remote>] and get <path> work relative to the current folder; get saves under the base name.
     * Every call appends its commands to bin/stdin_all.
     * bin/mode can make it fail: "put-fails", "get-fails", "get-partial" (writes half the file, exits 7), "get-other",
     * "get-aborted" (writes part of the file and reports it like ncftp does after a 426, exit 0), "no-mkdir" (the user
     * may not make folders).
     */
    private function useServerStub(string $mode = ''): void
    {
        $stub = "#!/bin/sh\n"
            . "dir=\$(dirname \"\$0\"); srv=\"\$dir/server\"; mkdir -p \"\$srv\"; mode=\$(cat \"\$dir/mode\" 2>/dev/null); cwd=.\n"
            . "while IFS= read -r line; do\n"
            . "  printf '%s\\n' \"\$line\" >> \"\$dir/stdin_all\"\n"
            . "  set -- \$line\n"
            . "  case \"\$1\" in\n"
            . "    mkdir) [ \"\$mode\" = no-mkdir ] && { echo \"Could not mkdir \$2\"; continue; }; mkdir \"\$srv/\$cwd/\$2\" 2>/dev/null ;;\n"
            . "    cd) if [ -d \"\$srv/\$cwd/\$2\" ]; then cwd=\"\$cwd/\$2\"; else echo \"Could not chdir to \$2\"; fi ;;\n"
            . "    put) [ \"\$mode\" = put-fails ] && exit 3\n"
            . "         if [ \"\$2\" = -z ]; then local=\$3; remote=\$4; else local=\$2; remote=\$2; fi\n"
            . "         [ -d \"\$(dirname \"\$srv/\$cwd/\$remote\")\" ] || { echo \"put \$remote: No such file or directory\"; continue; }\n"
            . "         cp \"\$local\" \"\$srv/\$cwd/\$remote\" || exit 4 ;;\n"
            . "    get) [ \"\$mode\" = get-fails ] && exit 5; local=\$(basename \"\$2\")\n"
            . "         [ -f \"\$srv/\$cwd/\$2\" ] || { echo \"get \$2: No such file or directory\"; continue; }\n"
            . "         if [ \"\$mode\" = get-partial ]; then head -c 3 \"\$srv/\$cwd/\$2\" > \"\$local\"; exit 7; fi\n"
            . "         if [ \"\$mode\" = get-other ]; then echo other > \"\$local\"; exit 0; fi\n"
            . "         if [ \"\$mode\" = get-aborted ]; then head -c 3 \"\$srv/\$cwd/\$2\" > \"\$local\"; echo \"get \$2: could not retrieve remote file.\"; continue; fi\n"
            . "         cp \"\$srv/\$cwd/\$2\" \"\$local\" || exit 6 ;;\n"
            . "  esac\n"
            . "done\n"
            . "exit 0\n";
        file_put_contents($this->root . '/bin/ncftp', $stub);
        file_put_contents($this->root . '/bin/mode', $mode);
    }

    private function putVerified(): bool
    {
        return ncftpPutVerified('h', 'u', 'p', array('mkdir bilag', 'cd bilag'), array('cd bilag'), $this->work, 'upload.pdf', 'bilag_26', 'ftplog');
    }

    public function testPutVerifiedUploadsChecksAndLeavesTheCheckedCopy(): void
    {
        $this->useServerStub();
        file_put_contents($this->work . '/upload.pdf', '%PDF-1.4 new');
        $this->assertTrue($this->putVerified());
        $this->assertSame('%PDF-1.4 new', file_get_contents($this->root . '/bin/server/bilag/bilag_26'));
        $this->assertSame('%PDF-1.4 new', file_get_contents($this->work . '/bilag_26'));
        $this->assertFileExists($this->work . '/upload.pdf', 'the caller decides about the original');
        $this->assertSame(array('bilag_26', 'ftplog', 'upload.pdf'), array_values(array_diff(scandir($this->work), array('.', '..'))), 'no work folders left');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function failingTransfers(): array
    {
        return array('put fails' => array('put-fails'), 'get fails' => array('get-fails'), 'get writes part and exits 7' => array('get-partial'), 'get returns other content' => array('get-other'));
    }

    /**
     * @dataProvider failingTransfers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failingTransfers')]
    public function testPutVerifiedFailsAndKeepsTheOriginal(string $mode): void
    {
        $this->useServerStub($mode);
        file_put_contents($this->work . '/upload.pdf', '%PDF-1.4 new');
        file_put_contents($this->work . '/bilag_26', 'old download');
        $this->assertFalse($this->putVerified());
        $this->assertSame('%PDF-1.4 new', file_get_contents($this->work . '/upload.pdf'));
        $this->assertSame('old download', file_get_contents($this->work . '/bilag_26'), 'an older file is neither used nor replaced');
        $this->assertSame(array('bilag_26', 'ftplog', 'upload.pdf'), array_values(array_diff(scandir($this->work), array('.', '..'))), 'no work folders left');
    }

    public function testPutVerifiedFailsWhenTheDestinationIsADirectory(): void
    {
        $this->useServerStub();
        file_put_contents($this->work . '/upload.pdf', '%PDF-1.4 new');
        mkdir($this->work . '/bilag_26');
        $this->assertFalse($this->putVerified());
        $this->assertFileExists($this->work . '/upload.pdf');
        $this->assertDirectoryExists($this->work . '/bilag_26');
        $this->assertFileDoesNotExist($this->root . '/bin/stdin_all', 'nothing is sent');
    }

    public function testPutVerifiedRefusesUnsafeValuesAndMissingFiles(): void
    {
        $this->useServerStub();
        file_put_contents($this->work . '/upload.pdf', '%PDF-1.4 new');
        $this->assertFalse(ncftpPutVerified('h', 'u', 'p', array("cd bilag\t"), array('cd bilag'), $this->work, 'upload.pdf', 'bilag_26', 'ftplog'));
        $this->assertFalse(ncftpPutVerified('h', 'u', 'p', array(), array(), $this->work, 'missing.pdf', 'bilag_26', 'ftplog'));
        $this->assertFalse(ncftpPutVerified('h', 'u', 'p', array(), array(), $this->work, 'upload.pdf', '../x', 'ftplog'));
        $this->assertFileDoesNotExist($this->root . '/bin/stdin_all');
    }

    /**
     * SST-1099: ncftp goes on after a cd that fails and exits with 0. When the folder cannot be made or opened, the
     * upload must fail, nothing may land in the login folder, and an older download must not count as the check.
     */
    public function testPutVerifiedFailsWhenTheFolderCannotBeOpened(): void
    {
        $this->useServerStub('no-mkdir');
        file_put_contents($this->work . '/upload.pdf', '%PDF-1.4 new');
        file_put_contents($this->work . '/bilag_26', 'old download');
        $this->assertFalse(ncftpPutVerified('h', 'u', 'p', array('mkdir bilag', 'cd bilag', 'mkdir kladde_7', 'cd kladde_7'), array('cd bilag', 'cd kladde_7'), $this->work, 'upload.pdf', 'bilag_26', 'ftplog'));
        $this->assertFileDoesNotExist($this->root . '/bin/server/bilag_26', 'nothing in the login folder');
        $this->assertSame('%PDF-1.4 new', file_get_contents($this->work . '/upload.pdf'));
        $this->assertSame('old download', file_get_contents($this->work . '/bilag_26'));
    }

    /**
     * SST-1099: the first folder exists, the second cannot be made. The file must not land in the first folder.
     */
    public function testPutVerifiedFailsWhenOnlyTheSecondFolderCannotBeOpened(): void
    {
        $this->useServerStub('no-mkdir');
        mkdir($this->root . '/bin/server/bilag', 0777, true);
        file_put_contents($this->work . '/upload.pdf', '%PDF-1.4 new');
        $this->assertFalse(ncftpPutVerified('h', 'u', 'p', array('mkdir bilag', 'cd bilag', 'mkdir kladde_7', 'cd kladde_7'), array('cd bilag', 'cd kladde_7'), $this->work, 'upload.pdf', 'bilag_26', 'ftplog'));
        $this->assertSame(array(), array_values(array_diff(scandir($this->root . '/bin/server/bilag'), array('.', '..'))));
        $this->assertFileDoesNotExist($this->root . '/bin/server/bilag_26');
    }

    public function testPutVerifiedSendsTheFolderInThePutAndTheGet(): void
    {
        $this->useServerStub();
        file_put_contents($this->work . '/upload.pdf', '%PDF-1.4 new');
        $this->assertTrue(ncftpPutVerified('h', 'u', 'p', array('mkdir bilag', 'cd bilag', 'mkdir kladde_7', 'cd kladde_7'), array('cd bilag', 'cd kladde_7'), $this->work, 'upload.pdf', 'bilag_26', 'ftplog'));
        $this->assertSame('%PDF-1.4 new', file_get_contents($this->root . '/bin/server/bilag/kladde_7/bilag_26'));
        $this->assertSame("mkdir bilag\nmkdir bilag/kladde_7\nput -z bilag_26 bilag/kladde_7/bilag_26\nbye\nget bilag/kladde_7/bilag_26\nbye\n", file_get_contents($this->root . '/bin/stdin_all'));
    }

    /**
     * Without cd lines (the OIOUBL upload) the commands are the same as before.
     */
    public function testPutVerifiedWithoutFolderSendsThePlainPut(): void
    {
        $this->useServerStub();
        file_put_contents($this->work . '/faktura.xml', '<xml/>');
        $this->assertTrue(ncftpPutVerified('h', 'u', 'p', array('set confirm-close no'), array(), $this->work, 'faktura.xml', 'faktura.xml', 'oioftplog'));
        $this->assertSame("set confirm-close no\nput faktura.xml\nbye\nget faktura.xml\nbye\n", file_get_contents($this->root . '/bin/stdin_all'));
    }

    public function testGetFileFetchesFromTheFolder(): void
    {
        $this->useServerStub();
        mkdir($this->root . '/bin/server/bilag/kladde_7', 0777, true);
        file_put_contents($this->root . '/bin/server/bilag/kladde_7/bilag_26', 'right one');
        file_put_contents($this->work . '/bilag_26', 'old download');
        $this->assertTrue(ncftpGetFile('h', 'u', 'p', array('cd bilag', 'cd kladde_7'), $this->work, 'bilag_26', 'ftplog.txt'));
        $this->assertSame('right one', file_get_contents($this->work . '/bilag_26'));
        $this->assertSame("get bilag/kladde_7/bilag_26\nbye\n", file_get_contents($this->root . '/bin/stdin_all'));
        $this->assertSame(array('bilag_26', 'ftplog.txt'), array_values(array_diff(scandir($this->work), array('.', '..'))), 'the log is kept, no work files left');
    }

    /**
     * SST-1099: when the folder cannot be opened, neither a file with the same name in the login folder nor an older
     * download is shown.
     */
    public function testGetFileFetchesNothingWhenTheFolderCannotBeOpened(): void
    {
        $this->useServerStub();
        mkdir($this->root . '/bin/server', 0777, true);
        file_put_contents($this->root . '/bin/server/bilag_26', 'misplaced');
        file_put_contents($this->work . '/bilag_26', 'old download');
        $this->assertFalse(ncftpGetFile('h', 'u', 'p', array('cd bilag', 'cd kladde_7'), $this->work, 'bilag_26', 'ftplog.txt'));
        $this->assertFileDoesNotExist($this->work . '/bilag_26');
    }

    public function testGetFileRefusesUnsafeValues(): void
    {
        $this->useServerStub();
        file_put_contents($this->work . '/bilag_26', 'old download');
        $this->assertFalse(ncftpGetFile('h', 'u', 'p', array('cd bilag;x'), $this->work, 'bilag_26', 'ftplog.txt'));
        $this->assertFalse(ncftpGetFile('h', 'u', 'p', array('cd my folder'), $this->work, 'bilag_26', 'ftplog.txt'));
        $this->assertFalse(ncftpGetFile('h', 'u', 'p', array('cd bilag'), $this->work, '../bilag_26', 'ftplog.txt'));
        $this->assertFalse(ncftpGetFile('h', 'u', 'p', array('cd bilag'), $this->root . '/missing', 'bilag_26', 'ftplog.txt'));
        $this->assertFileDoesNotExist($this->root . '/bin/stdin_all');
        $this->assertSame('old download', file_get_contents($this->work . '/bilag_26'), 'nothing removed when nothing is fetched');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function failingGets(): array
    {
        return array('get exits 5' => array('get-fails'), 'get writes part and exits 7' => array('get-partial'),
            'server breaks off, ncftp reports it and exits 0' => array('get-aborted'));
    }

    /**
     * A get that ncftp reports as failed counts as nothing fetched, even when it left part of the file (round 1).
     *
     * @dataProvider failingGets
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failingGets')]
    public function testGetFileRejectsAFailedGet(string $mode): void
    {
        $this->useServerStub($mode);
        mkdir($this->root . '/bin/server/bilag/kladde_7', 0777, true);
        file_put_contents($this->root . '/bin/server/bilag/kladde_7/bilag_26', 'the whole file');
        file_put_contents($this->work . '/bilag_26', 'old download');
        $this->assertFalse(ncftpGetFile('h', 'u', 'p', array('cd bilag', 'cd kladde_7'), $this->work, 'bilag_26', 'ftplog.txt'));
        $this->assertFileDoesNotExist($this->work . '/bilag_26');
        $this->assertSame(array('ftplog.txt'), array_values(array_diff(scandir($this->work), array('.', '..'))), 'no work folder or part left');
    }

    /**
     * An older download that cannot be removed stops the fetch, so it cannot be taken for this one (round 1).
     */
    public function testGetFileStopsWhenTheOlderFileCannotBeRemoved(): void
    {
        $this->useServerStub();
        mkdir($this->root . '/bin/server/bilag/kladde_7', 0777, true);
        file_put_contents($this->root . '/bin/server/bilag/kladde_7/bilag_26', 'new');
        // A folder in the file's place cannot be removed by unlink.
        mkdir($this->work . '/bilag_26');
        $this->assertFalse(ncftpGetFile('h', 'u', 'p', array('cd bilag', 'cd kladde_7'), $this->work, 'bilag_26', 'ftplog.txt'));
        $this->assertDirectoryExists($this->work . '/bilag_26');
        $this->assertFileDoesNotExist($this->root . '/bin/stdin_all', 'nothing fetched');
        rmdir($this->work . '/bilag_26');

        // A folder that may not be written in (not testable as root, who may write anyway).
        file_put_contents($this->work . '/bilag_26', 'old download');
        chmod($this->work, 0555);
        clearstatcache();
        if (!is_writable($this->work)) {
            $this->assertFalse(ncftpGetFile('h', 'u', 'p', array('cd bilag', 'cd kladde_7'), $this->work, 'bilag_26', 'ftplog.txt'));
            $this->assertSame('old download', file_get_contents($this->work . '/bilag_26'));
            $this->assertFileDoesNotExist($this->root . '/bin/stdin_all', 'nothing fetched');
        }
        chmod($this->work, 0777);
    }

    public function testFolderCommands(): void
    {
        $this->assertSame(array(array('mkdir bilag', 'mkdir bilag/kladde_7'), 'bilag/kladde_7'), ncftpFolderCommands(array('mkdir bilag', 'cd bilag', 'mkdir kladde_7', 'cd kladde_7')));
        $this->assertSame(array(array('set confirm-close no'), ''), ncftpFolderCommands(array('set confirm-close no')));
        $this->assertSame(array(array(), 'kladde_7'), ncftpFolderCommands(array('cd ', 'cd', 'cd kladde_7')), 'a cd without a folder is left out');
        $this->assertSame(array(array(), '/srv/bilag'), ncftpFolderCommands(array('cd /srv/', 'cd bilag')));
        $this->assertSame(array(array(), '/x'), ncftpFolderCommands(array('cd bilag', 'cd /', 'cd x')));
        $this->assertSame(array(array(), "Arkiv+2026/(2026)/bilag\xc3\xa6"), ncftpFolderCommands(array('cd Arkiv+2026', 'cd (2026)', "cd bilag\xc3\xa6")));
        foreach (array('cd my folder', 'cd "bilag"', "cd 'bilag'", 'cd a\\b', 'cd bil*', 'cd bil?', 'cd [b]') as $line) {
            $this->assertFalse(ncftpFolderCommands(array($line)), $line);
        }
        $this->assertFalse(ncftpFolderCommands(false));
        $this->assertSame('bilag/x', ncftpRemotePath('bilag', 'x'));
        $this->assertSame('x', ncftpRemotePath('', 'x'));
        $this->assertSame('/x', ncftpRemotePath('/', 'x'));
    }

    /**
     * The files that used to build ncftp shell commands from the FTP settings must not do so again.
     */
    public function testNoNcftpShellCommandsLeftInCode(): void
    {
        $files = array(
            'debitor/oioubl_dok.php', 'debitor/ret_genfakt.php', 'docsIncludes/emailDoc.php', 'includes/bilag.php',
            'includes/docsIncludes/emailDoc.php', 'includes/formFuncIncludes/oldSendMail.php',
            'includes/formFuncIncludes/sendMail.php', 'includes/std_func.php', 'includes/udskriv.php', 'lager/varefoto.php',
            'sager/bilag_ansatmappe.php', 'sager/bilag_body_sager.php', 'sager/bilag_mappe.php', 'sager/bilag_sager.php',
        );
        foreach ($files as $file) {
            $code = '';
            foreach (token_get_all((string) file_get_contents(__DIR__ . '/../../' . $file)) as $token) {
                if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML), true)) {
                    continue;
                }
                $code .= is_array($token) ? $token[1] : $token;
            }
            $this->assertStringNotContainsString('ncftp ftp://', $code, $file);
        }
    }
}
