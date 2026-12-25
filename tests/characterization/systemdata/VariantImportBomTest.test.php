<?php
// tests/characterization/systemdata/VariantImportBomTest.test.php
//
// Varer & lager » Varianter » Importér (systemdata/importer_varianter.php) sends the variant types file and the
// variant values file to systemdata/diverse.php (sektion=variant_valg_import_types / _values). Excel's «CSV UTF-8»
// starts the file with a byte order mark (EF BB BF). The page kept it on the first name, so the types file created
// a second type that looks like an existing one, and the values file did not find the first line's type and left
// that value out («Variant ikke fundet»).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1302 Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class VariantImportBomTest extends CharacterizationTestCase
{
    private const BOM = "\xEF\xBB\xBF";

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        self::rows('DELETE FROM variant_typer');
        self::rows('DELETE FROM varianter');
    }

    protected function tearDown(): void
    {
        putenv('SALDI_CHAR_FILES');
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /** The CSRF token the page keeps in the session (it draws one on the first request). */
    private function csrfToken(): string
    {
        $this->runChildJson('run_diverse_page.php', ['sektion=variant_valg', '', CharacterizationEnv::sessionId()]);
        $session = (string) file_get_contents(sys_get_temp_dir() . '/sess_' . CharacterizationEnv::sessionId());
        $this->assertSame(1, preg_match('/csrf_token\|s:\d+:"([0-9a-f]+)"/', $session, $m), 'the session has a CSRF token');
        return $m[1];
    }

    /** Post one file to an import section, as the form on importer_varianter.php does. */
    private function import(string $section, string $field, string $content): array
    {
        $file = tempnam(sys_get_temp_dir(), 'chartest-variant-');
        file_put_contents($file, $content);
        $this->files[] = $file;
        putenv('SALDI_CHAR_FILES=' . json_encode([$field => [
            'name' => 'varianter.csv', 'type' => 'text/csv', 'tmp_name' => $file, 'error' => 0, 'size' => strlen($content),
        ]]));
        $body = http_build_query(['csrf_token' => $this->csrfToken()]);
        return $this->runChildJson('run_diverse_page.php', ["sektion=$section", $body, CharacterizationEnv::sessionId()]);
    }

    /** @return list<string> */
    private static function typeNames(): array
    {
        return array_map(static fn(array $r): string => (string) $r['beskrivelse'], self::rows('SELECT beskrivelse FROM varianter ORDER BY id'));
    }

    public function test_a_types_file_with_a_byte_order_mark_does_not_create_a_second_type(): void
    {
        self::rows("INSERT INTO varianter (beskrivelse) VALUES ('Farve')");

        $this->import('variant_valg_import_types', 'variant_types_file', self::BOM . "Farve\r\nStørrelse\r\n");

        $this->assertSame(['Farve', 'Størrelse'], self::typeNames());
    }

    public function test_a_values_file_with_a_byte_order_mark_keeps_its_first_line(): void
    {
        $type = self::one("INSERT INTO varianter (beskrivelse) VALUES ('Farve') RETURNING id");

        $this->import('variant_valg_import_values', 'variant_values_file', self::BOM . "Farve;Rød\r\nFarve;Blå\r\n");

        $values = array_map(
            static fn(array $r): string => (string) $r['beskrivelse'],
            self::rows('SELECT beskrivelse FROM variant_typer WHERE variant_id = $1 ORDER BY id', [(int) $type['id']])
        );
        $this->assertSame(['Rød', 'Blå'], $values);
    }

    public function test_a_file_without_a_byte_order_mark_is_read_as_before(): void
    {
        $this->import('variant_valg_import_types', 'variant_types_file', "Farve\nStørrelse\n");

        $this->assertSame(['Farve', 'Størrelse'], self::typeNames());
    }
}
