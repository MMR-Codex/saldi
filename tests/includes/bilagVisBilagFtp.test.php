<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * vis_bilag() in includes/bilag.php shows a voucher that lies on the company's own FTP server (SST-1099).
 * The function is taken out of the page and run against a small FTP stand-in that behaves like ncftp: a cd into a
 * folder that does not exist is reported and ignored, and it exits with 0. The database calls are replaced by stubs.
 * When the voucher cannot be fetched, the page must say so and must not offer a file from the login folder or an
 * earlier copy with the same name.
 *
 * @runTestsInSeparateProcesses
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class bilagVisBilagFtp extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }
        $this->root = sys_get_temp_dir() . '/visBilagFtp_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/bin/server', 0777, true);
        mkdir($this->root . '/page', 0777, true);
        mkdir($this->root . '/temp/testdb', 0777, true);
        $stub = "#!/bin/sh\n"
            . "dir=\$(dirname \"\$0\"); srv=\"\$dir/server\"; cwd=.\n"
            . "while IFS= read -r line; do\n"
            . "  set -- \$line\n"
            . "  case \"\$1\" in\n"
            . "    cd) if [ -d \"\$srv/\$cwd/\$2\" ]; then cwd=\"\$cwd/\$2\"; else echo \"Could not chdir to \$2\"; fi ;;\n"
            . "    get) [ -f \"\$srv/\$cwd/\$2\" ] || { echo \"get \$2: No such file or directory\"; continue; }\n"
            . "         cp \"\$srv/\$cwd/\$2\" \"\$(basename \"\$2\")\" ;;\n"
            . "  esac\n"
            . "done\n"
            . "exit 0\n";
        file_put_contents($this->root . '/bin/ncftp', $stub);
        chmod($this->root . '/bin/ncftp', 0755);

        $GLOBALS['exec_path'] = $this->root . '/bin';
        $GLOBALS['db'] = 'testdb';
        $GLOBALS['sprog_id'] = 1;
        $GLOBALS['charset'] = 'UTF-8';
        $GLOBALS['bruger_id'] = 1;
        chdir($this->root . '/page');
        $this->loadVisBilag();
    }

    protected function tearDown(): void
    {
        if ($this->root === '' || !is_dir($this->root)) {
            return;
        }
        chdir(sys_get_temp_dir());
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            ($item->isDir() && !$item->isLink()) ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * Defines the database stubs and vis_bilag() exactly as it is written in includes/bilag.php.
     */
    private function loadVisBilag(): void
    {
        $includes = realpath(__DIR__ . '/../../includes');
        require_once $includes . '/ncftpFunc.php';
        if (!function_exists('db_select')) {
            eval('function db_select($query, $where = "") { return $query; }'
                . 'function db_fetch_array($query) {'
                . '  if (strpos($query, "grupper") !== false) {'
                . '    return array("box1" => "h", "box2" => "u", "box3" => "p", "box4" => "bilag", "box5" => "dokumenter", "box6" => "", "box7" => "");'
                . '  }'
                . '  return array();'
                . '}'
                . 'function findtekst($text, $sprog_id) { $parts = explode("|", (string) $text, 2); return isset($parts[1]) ? $parts[1] : $parts[0]; }');
        }
        $tokens = token_get_all((string) file_get_contents($includes . '/bilag.php'));
        $code = '';
        $depth = 0;
        $inside = false;
        foreach ($tokens as $index => $token) {
            if (!$inside) {
                if (is_array($token) && $token[0] === T_FUNCTION) {
                    $next = $index + 1;
                    while (is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
                        $next++;
                    }
                    if (is_array($tokens[$next]) && $tokens[$next][1] === 'vis_bilag') {
                        $inside = true;
                    }
                }
                if (!$inside) {
                    continue;
                }
            }
            $text = is_array($token) ? $token[1] : $token;
            $code .= $text;
            if ($text === '{' || (is_array($token) && in_array($token[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
                $depth++;
            } elseif ($text === '}') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
        }
        $this->assertStringStartsWith('function vis_bilag(', $code);
        eval(str_replace('__DIR__', var_export($includes, true), $code));
    }

    private function show(string $displayName = 'view.pdf', string $kilde = 'kassekladde'): string
    {
        ob_start();
        vis_bilag(7, $kilde, 26, '', $displayName, 'bilag');
        return (string) ob_get_clean();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function sameNames(): array
    {
        return array(
            'journal voucher named bilag_26' => array('kassekladde', 'bilag/kladde_7', 'bilag_26'),
            'document named doc_26' => array('historik', 'dokumenter/debitor_7', 'doc_26'),
        );
    }

    /**
     * A voucher whose name is the same as its file name on the server is shown from a clean temp folder (round 2).
     *
     * @dataProvider sameNames
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sameNames')]
    public function testAVoucherNamedLikeTheServerFileIsShown(string $kilde, string $folder, string $name): void
    {
        mkdir($this->root . '/bin/server/' . $folder, 0777, true);
        file_put_contents($this->root . '/bin/server/' . $folder . '/' . $name, 'right voucher');
        $html = $this->show($name, $kilde);
        $this->assertStringContainsString('<iframe', $html);
        $this->assertStringNotContainsString('Bilaget kunne ikke hentes', $html);
        $this->assertSame('right voucher', file_get_contents($this->root . '/temp/testdb/' . $name));
    }

    public function testTheVoucherIsShownFromItsFolder(): void
    {
        mkdir($this->root . '/bin/server/bilag/kladde_7', 0777, true);
        file_put_contents($this->root . '/bin/server/bilag/kladde_7/bilag_26', 'right voucher');
        $html = $this->show();
        $this->assertStringContainsString('<iframe', $html);
        $this->assertSame('right voucher', file_get_contents($this->root . '/temp/testdb/view.pdf'));
    }

    /**
     * A view that worked, then the folder can no longer be opened: the page says so and does not offer the earlier copy.
     */
    public function testAFailedFetchAfterAnEarlierViewShowsAMessage(): void
    {
        mkdir($this->root . '/bin/server/bilag/kladde_7', 0777, true);
        file_put_contents($this->root . '/bin/server/bilag/kladde_7/bilag_26', 'right voucher');
        $this->assertStringContainsString('<iframe', $this->show());

        unlink($this->root . '/bin/server/bilag/kladde_7/bilag_26');
        rmdir($this->root . '/bin/server/bilag/kladde_7');
        $html = $this->show();
        $this->assertStringContainsString('Bilaget kunne ikke hentes fra FTP-serveren', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertFileDoesNotExist($this->root . '/temp/testdb/bilag_26');
        // The earlier copy is a file with the name the user gave it; it is left alone, just not offered.
        $this->assertSame('right voucher', file_get_contents($this->root . '/temp/testdb/view.pdf'));
    }

    /**
     * The folder is missing and a file with the voucher's name lies in the login folder (e.g. put there by the old upload).
     */
    public function testAFileInTheLoginFolderIsNotShown(): void
    {
        file_put_contents($this->root . '/bin/server/bilag_26', 'misplaced');
        $html = $this->show();
        $this->assertStringContainsString('Bilaget kunne ikke hentes fra FTP-serveren', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertFileDoesNotExist($this->root . '/temp/testdb/view.pdf');
    }
}
