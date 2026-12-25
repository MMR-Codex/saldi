<?php
// tests/characterization/finans/KassekladdeInvoiceNumberApostropheTest.test.php
//
// Finans -> Kassekladde, Gem on a new line with an apostrophe in Fakturanr. (finans/kassekladde.php, opdater()).
//
// The save stages the lines in tmpkassekl and opdater() moves them into the journal. The update of a saved line
// escaped the invoice number, but the two inserts of a new line (with and without a due date, Forfaldsdato) put the
// staged value into the SQL as it was typed. An invoice number like O'Brien-123 broke the insert: the page showed
// "Uforudset hændelse" and the line was not saved.
//
// Pins: a new line with an apostrophe in Fakturanr., with and without a due date, is saved with the invoice number
// exactly as typed; saving it again (now an update) keeps it; a plain invoice number is saved as before.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1267 Created.

require_once __DIR__ . '/../support/CharacterizationEnv.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KassekladdeInvoiceNumberApostropheTest extends TestCase
{
    /** @var resource|\PgSql\Connection */
    private static $tenant;
    /** The installed tenant's fiscal year 1 starts in January of this year. */
    private static string $year = '';
    /** @var array{0:int, 1:int} two finance accounts without a VAT code */
    private static array $accounts = [];
    private static int $voucher = 700;

    public static function setUpBeforeClass(): void
    {
        $reason = CharacterizationEnv::unavailableReason();
        if ($reason !== null) {
            self::markTestSkipped($reason);
        }
        CharacterizationEnv::bootstrapTenant(static::class);
        self::$tenant = CharacterizationEnv::connect(CharacterizationEnv::testDb());
        $ra = CharacterizationEnv::one(self::$tenant, "SELECT box1, box2 FROM grupper WHERE art = 'RA' AND kodenr = '1'");
        self::$year = (string)$ra['box2'];
        $rows = CharacterizationEnv::rows(
            self::$tenant,
            "SELECT kontonr FROM kontoplan
             WHERE regnskabsaar = 1 AND kontotype = 'D' AND (moms IS NULL OR moms = '')
             ORDER BY kontonr LIMIT 2"
        );
        self::$accounts = [(int)$rows[0]['kontonr'], (int)$rows[1]['kontonr']];
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$tenant) && self::$tenant) {
            pg_close(self::$tenant);
            self::$tenant = null;
            CharacterizationEnv::teardownTenant();
        }
    }

    /** A new, empty journal; returns its id. */
    private function journal(): int
    {
        $kladdeId = CharacterizationEnv::nextId(self::$tenant, 'kladdeliste');
        CharacterizationEnv::rows(
            self::$tenant,
            "INSERT INTO kladdeliste (id, kladdedate, bogfort, kladdenote, oprettet_af)
             VALUES ($1, CURRENT_DATE, '-', 'chartest', 'chartest')",
            [$kladdeId]
        );
        return $kladdeId;
    }

    /** Gem, as the journal form posts it; returns the page's output. */
    private function save(int $kladdeId, array $post): string
    {
        $post['save'] = 'on';
        $result = CharacterizationEnv::runChild(
            __DIR__ . '/../support/run_kassekladde_save.php',
            [CharacterizationEnv::sessionId(), (string)$kladdeId, json_encode($post)]
        );
        $this->assertSame(0, $result['exit'], 'the save page failed: ' . $result['stderr'] . $result['stdout']);
        return $result['stdout'] . $result['stderr'];
    }

    /** The form fields of line 1 of a new line, with $faktura in Fakturanr. and an optional due date. */
    private function newLine(string $faktura, string $forfald): array
    {
        $line = [
            'antal_ny' => '1',
            'bila1' => (string)++self::$voucher,
            'dato1' => '13-06-' . self::$year,
            'besk1' => 'chartest invoice number',
            'd_ty1' => 'F',
            'debe1' => (string)self::$accounts[0],
            'k_ty1' => 'F',
            'kred1' => (string)self::$accounts[1],
            'fakt1' => $faktura,
            'belo1' => '100,00',
        ];
        if ($forfald !== '') {
            $line['forf1'] = $forfald;
        }
        return $line;
    }

    /** @return list<array<string, string>> the journal's lines */
    private function lines(int $kladdeId): array
    {
        return CharacterizationEnv::rows(
            self::$tenant,
            'SELECT id, bilag, faktura, amount, forfaldsdate FROM kassekladde WHERE kladde_id = $1 ORDER BY id',
            [$kladdeId]
        );
    }

    /** @return array<string, array{string, string}> */
    public static function newLines(): array
    {
        return [
            'apostrophe, no due date' => ["O'Brien-123", ''],
            'apostrophe, with a due date' => ["12'A", '30-06-2026'],
            'two apostrophes and a backslash' => ["A'B\\C'D", ''],
            'plain invoice number' => ['12A', ''],
        ];
    }

    #[DataProvider('newLines')]
    public function test_a_new_line_is_saved_with_the_invoice_number_as_typed(string $faktura, string $forfald): void
    {
        $kladdeId = $this->journal();

        $out = $this->save($kladdeId, $this->newLine($faktura, $forfald));

        $this->assertStringNotContainsString('Uforudset h', $out, 'no database error');
        $lines = $this->lines($kladdeId);
        $this->assertCount(1, $lines, 'the new line is saved');
        $this->assertSame($faktura, $lines[0]['faktura']);
        $this->assertSame('100.000', $lines[0]['amount']);
        if ($forfald !== '') {
            $this->assertSame('2026-06-30', $lines[0]['forfaldsdate'], 'the due-date insert was the one used');
        }

        // Gem again: the saved line is now updated, and keeps the number.
        $again = $this->newLine($faktura, $forfald);
        $again['id'] = [1 => $lines[0]['id']];
        $again['bila1'] = $lines[0]['bilag'];
        $out = $this->save($kladdeId, $again);

        $this->assertStringNotContainsString('Uforudset h', $out, 'no database error on the update');
        $lines = $this->lines($kladdeId);
        $this->assertCount(1, $lines, 'the update adds no line');
        $this->assertSame($faktura, $lines[0]['faktura']);
    }
}
