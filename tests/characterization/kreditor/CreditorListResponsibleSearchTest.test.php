<?php
// tests/characterization/kreditor/CreditorListResponsibleSearchTest.test.php
//
// The search field over «Ansvarlig» in the supplier list (kreditor/kreditor.php). The column shows the initials of
// the employee who is responsible for the supplier; adresser.kontoansvarlig holds that employee's id (an integer).
// The search compared the integer column with ILIKE, which PostgreSQL refuses, so typing initials gave
// «Uforudset hændelse». The search is also stored for the user, so the list kept failing on every visit until
// the search was cleared.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// The search uses lowercase like: includes/db_query.php turns it into ilike on PostgreSQL (case-insensitive,
// test 1 searches «zqx» for ZQX), and MySQL/MariaDB, where the SQL goes through unchanged, has no ILIKE.
//
// History:
// 20261225 CL/MMR Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class CreditorListResponsibleSearchTest extends CharacterizationTestCase
{
    private const ERROR = 'Uforudset hændelse';

    /** An employee of the own company, as Indstillinger » Medarbejdere makes one. */
    private static function employee(string $initials): int
    {
        $own = CharacterizationEnv::one(self::$tenant, "SELECT id FROM adresser WHERE art = 'S' ORDER BY id LIMIT 1");
        $row = CharacterizationEnv::one(
            self::$tenant,
            'INSERT INTO ansatte (konto_id, navn, initialer) VALUES ($1, $2, $3) RETURNING id',
            [$own['id'], 'Chartest medarbejder ' . $initials, $initials]
        );
        return (int)$row['id'];
    }

    /** The Kreditorer list, with the query string the list's search form sends. */
    private function supplierList(string $query): string
    {
        $res = self::runChild('run_kreditor_list_page.php', [CharacterizationEnv::sessionId(), 'kreditor/kreditor.php', $query]);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        return $res['stdout'];
    }

    private static function responsibleSearch(string $text): string
    {
        return http_build_query(['search' => ['kreditor_list' => ['ansvarlig_initialer' => $text]]]);
    }

    public function test_a_search_on_initials_lists_the_suppliers_of_that_employee(): void
    {
        $mine = self::$fx->creditor(['firmanavn' => 'Chartest Ansvar Mine']);
        self::$fx->creditor(['firmanavn' => 'Chartest Ansvar Andre']);
        self::rows('UPDATE adresser SET kontoansvarlig = $1 WHERE id = $2', [self::employee('ZQX'), $mine['id']]);

        $html = $this->supplierList(self::responsibleSearch('zqx'));

        $this->assertStringNotContainsString(self::ERROR, $html, 'the list shows no «' . self::ERROR . '»');
        $this->assertStringContainsString('Chartest Ansvar Mine', $html);
        $this->assertStringNotContainsString('Chartest Ansvar Andre', $html);
    }

    public function test_the_list_opens_again_after_a_search_on_initials(): void
    {
        self::$fx->creditor(['firmanavn' => 'Chartest Ansvar Senere']);
        $this->supplierList(self::responsibleSearch('NOONE'));

        // The search is stored for the user, so the next visit without a search uses it again
        $html = $this->supplierList('');

        $this->assertStringNotContainsString(self::ERROR, $html, 'the list shows no «' . self::ERROR . '»');
        $this->assertStringContainsString('NOONE', $html, 'the stored search is shown in its field');
    }

    public function test_the_search_sql_is_plain_like_so_mysql_and_mariadb_accept_it(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/kreditor/kreditor.php');
        $start = strpos($source, "'field' => 'ansvarlig_initialer'");
        $this->assertNotFalse($start, 'the «Ansvarlig» column is defined');
        $block = substr($source, $start, 1500);
        $this->assertMatchesRegularExpression("/return \"[^\"]*initialer like '%/", $block);
        $this->assertDoesNotMatchRegularExpression('/return "[^"]*ILIKE/', $block);
    }
}
