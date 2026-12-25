<?php
// tests/characterization/includes/GridTextSearchQuoteTest.test.php
//
// A search in a text column of a list built on includes/grid.php (Debitorer, Kreditorer and other lists) with an
// apostrophe or a double quote in the search text. create_datagrid() runs the typed text through addslashes()
// before the column's search function sees it, and DEFAULT_GENERATE_SEARCH() escapes it again for LIKE and SQL,
// so the database looked for the text with a backslash in front of the quote and found nothing.
// The test searches the Debitorer list, as the search field over Firmanavn does it.
//
// Requires the docker-compose stack (or a local PostgreSQL through SALDI_CHAR_*) - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR Created.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class GridTextSearchQuoteTest extends CharacterizationTestCase
{
    /** The Debitorer list with a search over Firmanavn, as the list's search field sends it. */
    private function searchCustomers(string $text): string
    {
        $query = http_build_query(['search' => ['debitor_list' => ['firmanavn' => $text]]]);
        $res = self::runChild('run_debitor_list_page.php', [CharacterizationEnv::sessionId(), 'debitor/debitor.php', $query]);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        return $res['stdout'];
    }

    /** The customer names in the list's rows (the search field and the SQL in HTML comments left out). */
    private static function listedNames(string $html, array $names): array
    {
        $html = preg_replace('/<!--.*?-->/s', '', $html);
        $html = preg_replace('/<input[^>]*>/i', '', $html);
        $html = preg_replace('/<script\b.*?<\/script>/is', '', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
        return array_values(array_filter($names, static fn(string $n): bool => str_contains($text, $n)));
    }

    public function test_a_search_with_an_apostrophe_finds_the_customer(): void
    {
        $names = ["Chartest Lise's Blomster", 'Chartest Lise Blomster'];
        foreach ($names as $name) {
            self::$fx->debtor(['firmanavn' => $name]);
        }

        $this->assertSame(["Chartest Lise's Blomster"], self::listedNames($this->searchCustomers("Lise's"), $names));
    }

    public function test_a_search_with_a_double_quote_finds_the_customer(): void
    {
        $names = ['Chartest Cafe "Hjoernet"', 'Chartest Cafe Hjoernet'];
        foreach ($names as $name) {
            self::$fx->debtor(['firmanavn' => $name]);
        }

        $this->assertSame(['Chartest Cafe "Hjoernet"'], self::listedNames($this->searchCustomers('"Hjoernet"'), $names));
    }

    public function test_a_search_without_quotes_still_finds_every_match(): void
    {
        $names = ['Chartest Solsikke ApS', 'Chartest Solsikke Have'];
        foreach ($names as $name) {
            self::$fx->debtor(['firmanavn' => $name]);
        }

        $this->assertSame($names, self::listedNames($this->searchCustomers('Solsikke'), $names));
    }
}
