<?php
// tests/characterization/kreditor/KreditorFromCvrForeignIbanTest.test.php
//
// SST-1233: "Opret kreditor" for a document's unknown supplier (kreditor/kreditorFromCvr.php,
// action create, the dialog) stopped with the database error "value too long for type
// character varying(15)" when the document's IBAN was foreign and longer than 15 characters.
// includes/kreditorFromCvr.php put a foreign IBAN in Konto (adresser.bank_konto), which is
// varchar(15) in a ledger created with includes/opretfunc.php. No kreditor was created, the
// error went to fejl@saldi.dk, and the request ended in the "Uforudset hændelse" alert instead
// of JSON.
//
// Now Reg. nr. and Konto that are longer than their columns are left empty, and the IBAN is
// saved in the IBAN field (adresser.iban, varchar(40)). An IBAN that fits Konto (a Norwegian
// one of 15 characters) is saved as before, and a Danish IBAN still gives Reg. nr. and Konto.
//
// The bank details come from the document (pool_files.vendor_iban), never from the request,
// so the test puts them on a pool file and posts what the dialog posts. No CVR lookup is made:
// the supplier has no CVR number.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261224 CL/MMR SST-1233 Created.

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KreditorFromCvrForeignIbanTest extends CharacterizationTestCase
{
    private const PAGE = 'kreditor/kreditorFromCvr.php';

    /** @var list<string> pool_files.filename of the documents a test made */
    private array $files = [];

    /** @var list<string> firmanavn of the kreditorer a test asked for */
    private array $names = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // The ledger as includes/opretfunc.php creates it (5.1), whatever the test tenant's own history gave the columns
        self::rows('ALTER TABLE adresser ALTER COLUMN bank_reg TYPE varchar(15)');
        self::rows('ALTER TABLE adresser ALTER COLUMN bank_konto TYPE varchar(15)');
        // The document's supplier columns, as includes/opdat_5.0.php adds them at login
        foreach (['vendor_name text', 'vendor_cvr varchar(20)', 'vendor_iban varchar(40)', 'vendor_konto_id integer', 'vendor_score numeric(4,3)', 'vendor_match varchar(10)'] as $column) {
            self::rows("ALTER TABLE pool_files ADD COLUMN IF NOT EXISTS $column");
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->names as $name) {
            self::rows("DELETE FROM adresser WHERE firmanavn = $1 AND art = 'K'", [$name]);
        }
        foreach ($this->files as $file) {
            self::rows('DELETE FROM pool_files WHERE filename = $1', [$file]);
        }
        $this->names = [];
        $this->files = [];
    }

    /** @return array<string, array{0:string, 1:array{bank_reg:string, bank_konto:string, iban:string}}> */
    public static function documentBankDetails(): array
    {
        return [
            'German IBAN, 22 characters' => ['DE89370400440532013000', ['bank_reg' => '', 'bank_konto' => '', 'iban' => 'DE89370400440532013000']],
            'Swedish IBAN, 24 characters' => ['SE4550000000058398257466', ['bank_reg' => '', 'bank_konto' => '', 'iban' => 'SE4550000000058398257466']],
            'German IBAN as printed, with spaces' => ['DE89 3704 0044 0532 0130 00', ['bank_reg' => '', 'bank_konto' => '', 'iban' => 'DE89370400440532013000']],
            'Norwegian IBAN, 15 characters' => ['NO9386011117947', ['bank_reg' => '', 'bank_konto' => 'NO9386011117947', 'iban' => 'NO9386011117947']],
            'Danish IBAN' => ['DK5000400440116243', ['bank_reg' => '0040', 'bank_konto' => '0440116243', 'iban' => 'DK5000400440116243']],
            'Danish reg.nr. and kontonr.' => ['1551-3456789012', ['bank_reg' => '1551', 'bank_konto' => '3456789012', 'iban' => '']],
        ];
    }

    /** @param array{bank_reg:string, bank_konto:string, iban:string} $expected */
    #[DataProvider('documentBankDetails')]
    public function test_opret_kreditor_from_the_dialog_saves_the_documents_bank_details_in_columns_that_hold_them(string $vendorIban, array $expected): void
    {
        $res = $this->create($vendorIban);

        $this->assertSame([], $res['alerts'], 'no "Uforudset hændelse"');
        $answer = json_decode($res['html'], true);
        $this->assertIsArray($answer, "the dialog gets JSON back:\n" . $res['html']);
        $this->assertSame('created', $answer['status'] ?? null);
        $row = self::one("SELECT id, bank_reg, bank_konto, iban FROM adresser WHERE firmanavn = $1 AND art = 'K'", [end($this->names)]);
        $this->assertNotNull($row, 'the kreditor is created');
        $this->assertSame((int)$row['id'], $answer['kreditor']['id']);
        $this->assertSame($expected, ['bank_reg' => (string)$row['bank_reg'], 'bank_konto' => (string)$row['bank_konto'], 'iban' => (string)$row['iban']]);
        $this->assertSame((string)$row['id'], self::one('SELECT vendor_konto_id FROM pool_files WHERE filename = $1', [end($this->files)])['vendor_konto_id'], 'the document is linked to the new kreditor');
    }

    public function test_a_reg_and_konto_that_do_not_fit_leave_the_kreditor_without_bank_details(): void
    {
        // pool_files.vendor_iban may hold "REG-KONTO" with more digits than Konto takes, e.g. a misread number
        $res = $this->create('1551-12345678901234567');

        $this->assertSame([], $res['alerts']);
        $this->assertSame('created', json_decode($res['html'], true)['status'] ?? null);
        $row = self::one("SELECT bank_reg, bank_konto, iban FROM adresser WHERE firmanavn = $1 AND art = 'K'", [end($this->names)]);
        $this->assertNotNull($row, 'the kreditor is created');
        $this->assertSame(['bank_reg' => '', 'bank_konto' => '', 'iban' => ''], array_map('strval', $row));
    }

    /**
     * "Opret kreditor" in the dialog for a document whose supplier has no CVR number, through the page in a child process.
     *
     * @param string $vendorIban pool_files.vendor_iban, as the document's scan stored it.
     * @return array{html:string, alerts:list<string>, warnings:list<string>, posted:list<string>}
     */
    private function create(string $vendorIban): array
    {
        $suffix = bin2hex(random_bytes(3));
        $file = "sst1233-$suffix.pdf";
        $name = "SST1233 Testleverandør $suffix";
        $this->files[] = $file;
        $this->names[] = $name;
        self::rows("INSERT INTO pool_files (filename, vendor_name, vendor_iban, vendor_match) VALUES ($1, $2, $3, 'none')", [$file, $name, $vendorIban]);
        $gruppe = self::one("SELECT kodenr FROM grupper WHERE art = 'KG' AND fiscal_year = $1 ORDER BY kodenr LIMIT 1", [self::$regnaar]);
        $this->assertNotNull($gruppe, 'the ledger has a kreditor group');

        $body = http_build_query([
            'action' => 'create', 'mode' => 'dialog', 'poolFile' => $file, 'gruppe' => $gruppe['kodenr'],
            'betalingsbet' => 'Netto', 'betalingsdage' => '8', 'cvrnr' => '', 'firmanavn' => $name,
            'addr1' => 'Teststraße 1', 'addr2' => '', 'postnr' => '', 'bynavn' => 'Berlin', 'tlf' => '', 'email' => '',
        ]);
        $err = tmpfile();
        $cmd = [PHP_BINARY, __DIR__ . '/../support/run_account_card_page.php', self::PAGE, '', $body, CharacterizationEnv::sessionId()];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $err], $pipes);
        $this->assertIsResource($proc, 'the child php starts');
        fclose($pipes[0]);
        $stdout = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
        rewind($err);
        $stderr = (string)stream_get_contents($err);
        fclose($err);
        $lines = array_values(array_filter(explode("\n", trim($stdout))));
        $res = $lines !== [] ? json_decode(end($lines), true) : null;
        $this->assertIsArray($res, "the page answered no JSON line.\nstdout: $stdout\nstderr: $stderr");
        $this->assertStringNotContainsString('Fatal error', $stderr . $res['html'], 'the page crashed');
        $own = array_values(array_filter($res['warnings'], static fn(string $w): bool => str_starts_with($w, 'includes/kreditorFromCvr.php:')));
        $this->assertSame([], $own, 'no warnings from includes/kreditorFromCvr.php');
        return $res;
    }
}
