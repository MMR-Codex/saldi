<?php
// 20261221 CL/MMR SST-1219 The SAF-T exports and the VAT report's SKAT preview give a message, not a fatal, when PHP lacks the XML extension.

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/phpXmlSupport.php';

/**
 * SAF-T Financial (finans/saftCreator.php), the SAF-T cash register report (debitor/saftCashRegisterCreator.php) and the
 * 'Momsindberetning' preview on the VAT report (finans/rapport_includes/momsangivelse.php) build XML with DOMDocument.
 * On a server whose PHP lacks the XML extension (php-xml), new DOMDocument() was a fatal "Class "DOMDocument" not found".
 * The server is played through $GLOBALS['phpXmlSupportedOverride'], so nothing has to be uninstalled. The two SAF-T
 * creators run for real in a child PHP process, in a copy of the folder layout with stand-ins for login and database.
 */
final class phpXmlSupport extends TestCase
{
    private const SAFT_TEXT = 'SAF-T-filen kan ikke laves, fordi serverens PHP mangler XML-udvidelsen (php-xml). Kontakt support.';

    private string $dir = '';
    private string $previousLog = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/saldi_sst1219_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->previousLog = (string)ini_get('error_log');
        unset($GLOBALS['phpXmlSupportedOverride']);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog);
        unset($GLOBALS['phpXmlSupportedOverride']);
        $this->removeTree($this->dir);
    }

    private function removeTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: array() as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->removeTree($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    public function testTheCheckFollowsTheXmlExtensionUnlessATestOverridesIt(): void
    {
        self::assertSame(class_exists('DOMDocument', false), phpXmlSupported());

        $GLOBALS['phpXmlSupportedOverride'] = function () {
            return false;
        };
        self::assertFalse(phpXmlSupported());

        $GLOBALS['phpXmlSupportedOverride'] = function () {
            return true;
        };
        self::assertTrue(phpXmlSupported());
    }

    public function testTheAlertEscapesTheMessageAndTheAddressAndLogsTheCause(): void
    {
        $log = $this->dir . '/php.log';
        ini_set('error_log', $log);

        $html = phpXmlMissingAlert('SAF-T Financial', "Æble </script> \"x\" & 'y'", 'saft.php?regnaar=1&konto_fra=</script>');

        self::assertSame(
            '<script>alert("\\u00c6ble \\u003C\\/script\\u003E \\u0022x\\u0022 \\u0026 \\u0027y\\u0027");'
            . ' location.replace("saft.php?regnaar=1\\u0026konto_fra=\\u003C\\/script\\u003E");</script>',
            $html
        );
        self::assertSame('<script>alert("x");</script>', phpXmlMissingAlert('SAF-T Cash Register', 'x'));
        $logText = (string)file_get_contents($log);
        self::assertStringContainsString("SAF-T Financial cannot be created: PHP's XML extension (DOMDocument, package php-xml) is not loaded", $logText);
        self::assertStringContainsString('SAF-T Cash Register cannot be created', $logText);
    }

    /**
     * Copies a SAF-T creator into a folder layout of its own, with stand-ins for connect.php, online.php, std_func.php
     * and the form page it includes, and runs «Opret» in a child PHP process on a server without the XML extension.
     *
     * @param string $creator Repo path of the creator, e.g. 'finans/saftCreator.php'.
     * @param string $formPage The form page the creator includes from its own folder, e.g. 'saft.php'.
     * @param array<string, string> $post The posted form fields.
     * @return array{exit: int, output: string, log: string, xmlFiles: array<int, string>}
     */
    private function runCreatorWithoutXml(string $creator, string $formPage, array $post): array
    {
        $repo = dirname(__DIR__, 2);
        $folder = dirname($creator);
        mkdir($this->dir . '/includes');
        mkdir($this->dir . '/' . $folder . '/saftCreatorUtil', 0777, true);
        copy($repo . '/' . $creator, $this->dir . '/' . $creator);
        if (is_file($repo . '/includes/phpXmlSupport.php')) {
            copy($repo . '/includes/phpXmlSupport.php', $this->dir . '/includes/phpXmlSupport.php');
        }
        file_put_contents($this->dir . '/includes/connect.php', "<?php\n\$db = 'sst1219';\n");
        file_put_contents($this->dir . '/includes/online.php', "<?php\n\$sprog_id = 1;\n");
        file_put_contents($this->dir . '/includes/std_func.php', <<<'PHP'
<?php
// The server without the XML extension
$GLOBALS['phpXmlSupportedOverride'] = function () { return false; };
function if_isset(&$value, $default = '') { return isset($value) ? $value : $default; } // by reference: no notice for a field the test does not post
function findtekst($textId, $languageId) { $at = strpos((string)$textId, '|'); return $at === false ? '#' . $textId : substr((string)$textId, $at + 1); }
function findtekst_utf8($textId, $languageId) { return findtekst($textId, $languageId); }
PHP);
        file_put_contents($this->dir . '/' . $folder . '/saftCreatorUtil/address.php', "<?php\n");
        file_put_contents($this->dir . '/' . $folder . '/' . $formPage, "<?php\n\$Country = 'DK';\n\$taxRegistrationCountry = 'DK';\n\$TaxRegistrationNumber = '12345678';\n\$companyIdent = '12345678';\nprint '<html>form</html>';\n");

        $log = $this->dir . '/child.log';
        $runner = $this->dir . '/runner.php';
        file_put_contents($runner, '<?php $_POST = ' . var_export($post, true) . '; $_SERVER["REQUEST_METHOD"] = "POST"; chdir(' . var_export($this->dir . '/' . $folder, true) . '); include ' . var_export($this->dir . '/' . $creator, true) . ';');
        $command = array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=1', '-d', 'error_log=' . $log, '-d', 'session.save_path=' . $this->dir, $runner);
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $this->dir . '/' . $folder);
        self::assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return array(
            'exit' => $exit,
            'output' => $output . $errors,
            'log' => is_file($log) ? (string)file_get_contents($log) : '',
            'xmlFiles' => glob($this->dir . '/temp/sst1219/*/*.xml') ?: array(),
        );
    }

    public function testSaftFinancialShowsTheMessageAndGoesBackInsteadOfAFatal(): void
    {
        $result = $this->runCreatorWithoutXml('finans/saftCreator.php', 'saft.php', array(
            'regnaar' => '3', 'maaned_fra' => '1', 'maaned_til' => '12', 'aar_fra' => '2026', 'aar_til' => '2026',
            'dato_fra' => '1', 'dato_til' => '31', 'konto_fra' => '1000', 'konto_til' => '9999', 'rapportart' => 'saft',
        ));

        self::assertStringNotContainsString('Fatal error', $result['output'] . $result['log']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('alert(' . json_encode(self::SAFT_TEXT, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');', $result['output']);
        self::assertStringContainsString('location.replace("saft.php?regnaar=3\\u0026maaned_fra=1\\u0026maaned_til=12\\u0026aar_fra=2026\\u0026aar_til=2026\\u0026dato_fra=1\\u0026dato_til=31\\u0026konto_fra=1000\\u0026konto_til=9999\\u0026rapportart=saft");', $result['output']);
        self::assertStringNotContainsString('form</html>', $result['output'], 'saft.php is only read for its variables, as before');
        self::assertStringContainsString('SAF-T Financial cannot be created', $result['log']);
        self::assertSame(array(), $result['xmlFiles']);
    }

    public function testSaftCashRegisterShowsTheMessageOnTheFormInsteadOfAFatal(): void
    {
        $result = $this->runCreatorWithoutXml('debitor/saftCashRegisterCreator.php', 'saftCashRegister.php', array(
            'startDatePeriod' => '2026-01-01', 'endDatePeriod' => '2026-12-31',
        ));

        self::assertStringNotContainsString('Fatal error', $result['output'] . $result['log']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('<html>form</html><script>alert(' . json_encode(self::SAFT_TEXT, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');</script>', $result['output']);
        self::assertStringNotContainsString('location.replace', $result['output'], 'the user stays on the form with the chosen period');
        self::assertStringContainsString('SAF-T Cash Register cannot be created', $result['log']);
        self::assertSame(array(), $result['xmlFiles']);
    }

    public function testTheVatReportChecksBeforeItBuildsTheSkatPreview(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/finans/rapport_includes/momsangivelse.php');

        self::assertStringContainsString('include_once(__DIR__ . "/../../includes/phpXmlSupport.php");', $source);
        $setting = strpos($source, "var_name = 'skat_submission_preview'");
        $guard = strpos($source, 'if ($skatPreview && !phpXmlSupported()) {');
        $message = strpos($source, "findtekst('9531|Momsindberetningen kan ikke vises, fordi serverens PHP mangler XML-udvidelsen (php-xml). Kontakt support.', \$sprog_id)");
        $preview = strpos($source, '} elseif ($skatPreview) {');
        $dom = strpos($source, 'new DOMDocument');
        self::assertIsInt($setting);
        self::assertIsInt($guard, 'the preview checks the XML extension');
        self::assertIsInt($message);
        self::assertIsInt($preview);
        self::assertIsInt($dom);
        self::assertTrue($setting < $guard && $guard < $message && $message < $preview && $preview < $dom, 'setting, check, message, then the preview that builds the DOM');
        self::assertSame(1, substr_count($source, 'new DOMDocument'));
    }

    public function testTheNewTextsAreInTheTextFile(): void
    {
        $rows = array();
        foreach (file(dirname(__DIR__, 2) . '/importfiler/tekster.csv', FILE_IGNORE_NEW_LINES) ?: array() as $line) {
            $columns = explode("\t", $line);
            $rows[$columns[0]] = $columns;
        }

        self::assertSame(self::SAFT_TEXT, $rows['9530'][1] ?? null);
        self::assertCount(4, $rows['9530']);
        self::assertSame('Momsindberetningen kan ikke vises, fordi serverens PHP mangler XML-udvidelsen (php-xml). Kontakt support.', $rows['9531'][1] ?? null);
        self::assertCount(4, $rows['9531']);
    }
}
