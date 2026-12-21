<?php
// 20261221 CL/MMR SST-921 An XML invoice on a server without PHP's XML extension gives a clear message, not a fatal.
// 20261221 CL/MMR SST-921 Codex round 1: runs in its own process, so the suite's real findtekst() (which needs a database) never replaces the stub; the log is read without @.

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

if (!function_exists('findtekst')) {
    // The text's Danish default, as for a text not yet in the database
    function findtekst($textId, $languageID)
    {
        $at = strpos((string)$textId, '|');
        return $at === false ? '#' . $textId : substr((string)$textId, $at + 1);
    }
}
if (!function_exists('findtekst_utf8')) {
    require_once __DIR__ . '/../../includes/stdFunc/findTxtUtf8.php';
}
require_once __DIR__ . '/../../includes/docsIncludes/invoiceExtractionApi.php';

/**
 * Udtræk in the document pool reads an XML (OIOUBL/Peppol) invoice locally with DOMDocument. On a server
 * whose PHP lacks the XML extension (php-xml), new DOMDocument() was a fatal "Class not found", which the
 * handler's shutdown function turned into "Serverfejl (ref: ...)" with HTTP 500. The server is played here
 * through the 'xml_supported' dependency, so nothing has to be uninstalled.
 * Each test runs in its own process: in the full suite another test file has already loaded the real findtekst(), which needs a
 * database, and the text must come from the stub above (the Danish default of 9520).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class invoiceExtractionXmlSupport extends TestCase
{
    private string $dir;
    private string $xmlPath;
    private string $logPath;
    private string $previousLog;
    private $previousEncode;

    protected function setUp(): void
    {
        self::assertSame(__FILE__, (new ReflectionFunction('findtekst'))->getFileName(), 'findtekst() is the stub of this file');
        $this->dir = sys_get_temp_dir() . '/saldi_sst921_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->xmlPath = $this->dir . '/invoice.xml';
        file_put_contents($this->xmlPath, '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">'
            . '<cbc:ID>INV-7</cbc:ID><cbc:IssueDate>2026-10-18</cbc:IssueDate>'
            . '<cac:AccountingSupplierParty><cac:Party><cac:PartyName><cbc:Name>Testleverandør ApS</cbc:Name></cac:PartyName></cac:Party></cac:AccountingSupplierParty>'
            . '<cac:LegalMonetaryTotal><cbc:PayableAmount currencyID="DKK">225.48</cbc:PayableAmount></cac:LegalMonetaryTotal>'
            . '</Invoice>');
        $this->logPath = $this->dir . '/php.log';
        $this->previousLog = (string)ini_get('error_log');
        ini_set('error_log', $this->logPath);
        $this->previousEncode = $GLOBALS['db_encode'] ?? null;
        $GLOBALS['db_encode'] = 'UTF8';
        $GLOBALS['invoiceExtractionApiDependencies'] = array();
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog);
        $GLOBALS['db_encode'] = $this->previousEncode;
        $GLOBALS['invoiceExtractionApiDependencies'] = array();
        $GLOBALS['invoiceExtractionLastError'] = null;
        foreach (glob($this->dir . '/*') ?: array() as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function playServerWithoutXml(): void
    {
        $GLOBALS['invoiceExtractionApiDependencies'] = array(
            'xml_supported' => function () {
                return false;
            },
            'transport' => function () {
                throw new LogicException('An XML invoice must never be sent to the AI service');
            },
        );
    }

    public function testMissingXmlExtensionReturnsNullWithAClearMessageAndLogLine(): void
    {
        $this->playServerWithoutXml();

        self::assertNull(extractInvoiceData($this->xmlPath, 'sst921'));
        self::assertSame(
            'XML-fakturaen kan ikke læses, fordi serverens PHP mangler XML-udvidelsen (php-xml). Kontakt support.',
            invoiceExtractionErrorText(1)
        );
        self::assertNull($GLOBALS['invoiceExtractionLastRaw']);
        self::assertFileIsReadable($this->logPath);
        $log = file_get_contents($this->logPath);
        self::assertIsString($log);
        self::assertStringContainsString("PHP's XML extension (DOMDocument/DOMXPath, package php-xml) is not loaded", $log);
        self::assertStringContainsString($this->xmlPath, $log);
    }

    public function testTheMessageIsClearedByTheNextExtraction(): void
    {
        $this->playServerWithoutXml();
        extractInvoiceData($this->xmlPath, 'sst921-missing');
        self::assertNotNull(invoiceExtractionErrorText(1));

        $GLOBALS['invoiceExtractionApiDependencies'] = array('key_resolver' => function () {
            return null;
        });
        self::assertNull(extractInvoiceData($this->dir . '/missing.pdf', 'sst921-pdf'));
        self::assertNull(invoiceExtractionErrorText(1), 'a PDF that fails keeps the general message');
    }

    public function testWithTheExtensionTheInvoiceIsReadAsBefore(): void
    {
        if (!class_exists('DOMDocument', false)) {
            self::markTestSkipped('This PHP has no XML extension (dom).');
        }
        self::assertTrue(invoiceExtractionXmlSupported());

        $result = extractInvoiceData($this->xmlPath, 'sst921-ok');

        self::assertIsArray($result);
        self::assertSame('225.48', $result['amount']);
        self::assertSame('2026-10-18', $result['date']);
        self::assertSame('Testleverandør ApS', $result['vendor']);
        self::assertSame('INV-7', $result['invoiceNumber']);
        self::assertNull(invoiceExtractionErrorText(1));
    }
}
