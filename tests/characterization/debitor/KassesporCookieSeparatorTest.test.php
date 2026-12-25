<?php
// tests/characterization/debitor/KassesporCookieSeparatorTest.test.php
//
// Debitor > Debitorrapporter > Kassespor (debitor/kassespor.php): the search row's OK saves the filters in the cookie
// saldi_kassespor, one field after the other separated by «;», and the page reads them back from it on the next visit,
// e.g. after a click on a column title. A filter typed with «;» (the range «1;3» in «Kasse», as «1:3») split into two
// fields when read back: «Kasse» became 1, «Ref.» got 3 and every later field moved one place, so the list was empty.
// Now a search with «;» in a field is saved with «%» and «;» escaped (format '3'), so the «;» stays in its field; any other
// search is saved exactly as before; a search too long for the browser's cookie limit is forgotten; a cookie saved before
// the change is read as before.
//
// The page runs in a child process (support/run_kassespor_cookie_page.php) on the test tenant with made-up POS receipts
// on register 1, 2, 3 and 10 on 29 October 2026 (Ref. chartest). OK with «1;3» shows register 1 to 3 on this base, where
// «Kasse» counts a range as numbers (SST-1305); without SST-1305 the range compares text and also shows register 10.
//
// History:
// 20261225 CL/MMR SST-1325 Created.
// 20261225 CL/MMR SST-1325 Codex round 1: «%», «+» and «;» come back as typed, and a long filter keeps the cookie under the browser's size limit.
// 20261225 CL/MMR SST-1325 Codex round 2: a search without «;» is saved as before (660 x «æ» + «%%%», 900 x «%»), a too long one is forgotten.
// 20261225 CL/MMR SST-1325 Codex round 3: sizes are counted as setcookie() sends them (rawurlencode(), no «=»); spaces, «~» and the 4096/4097 limit are tested.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KassesporCookieSeparatorTest extends CharacterizationTestCase
{
    /** @var array<int, string> ordrer.id => receipt name */
    private static array $receipts = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // A fiscal year 2026 that holds the receipts, so the page's default date filter (the whole year) shows them all.
        self::rows("UPDATE grupper SET box1 = '01', box2 = '2026', box3 = '12', box4 = '2026' WHERE art = 'RA' AND kodenr = $1", [(string)self::$regnaar]);
        $debtor = self::$fx->debtor();
        $item = self::$fx->item();
        $fakturanr = 2000;
        foreach (['1', '2', '3', '10'] as $kasse) {
            $order = self::$fx->order($debtor, [['item' => $item, 'pris' => 100]], ['art' => 'PO', 'status' => 3, 'ordredate' => '2026-10-29']);
            $fakturanr++;
            self::rows(
                "UPDATE ordrer SET fakturadate = '2026-10-29', tidspkt = '12:00', fakturanr = $1, felt_5 = $2, nr = NULL, ref = 'chartest' WHERE id = $3",
                [(string)$fakturanr, $kasse, $order['id']]
            );
            self::rows("INSERT INTO pos_betalinger (ordre_id, betalingstype, amount) VALUES ($1, 'Kontant', 125)", [$order['id']]);
            self::$receipts[(int)$order['id']] = "kasse $kasse";
        }
    }

    public function testARangeWithASemicolonInKasseIsKeptAfterAColumnTitleClick(): void
    {
        [$cookie, $afterOk] = $this->ok(['kasser' => '1;3']);
        $this->assertSame(['kasse 1', 'kasse 2', 'kasse 3'], $this->receipts($afterOk), 'OK shows the receipts of register 1 to 3');
        $page = $this->page('nysort=fakturanr&sort=fakturanr', $cookie);
        $this->assertSame($this->receipts($afterOk), $this->receipts($page), 'a column title click shows the same receipts as OK, read back from the cookie');
        $this->assertSame('1;3', $this->field($page, 'kasser'), '«Kasse» shows what was typed');
        $this->assertSame('', $this->field($page, 'refs'), '«Ref.» stays empty');
    }

    public function testATextWithASemicolonInRefIsKeptAndTheLaterFieldsStayInPlace(): void
    {
        [$cookie] = $this->ok(['refs' => 'a;b', 'kasser' => '2']);
        $page = $this->page('', $cookie);
        $this->assertSame('a;b', $this->field($page, 'refs'), '«Ref.» shows what was typed');
        $this->assertSame('2', $this->field($page, 'kasser'));
        $this->assertSame([], $this->receipts($page), 'no receipt has the ref «a;b»');
    }

    public function testATextWithPercentPlusAndSemicolonComesBackAsTyped(): void
    {
        [$cookie] = $this->ok(['refs' => 'x%3By+z;w%', 'kasser' => '2']);
        $page = $this->page('', $cookie);
        $this->assertSame('x%3By+z;w%', $this->field($page, 'refs'), '«Ref.» shows exactly what was typed');
        $this->assertSame('2', $this->field($page, 'kasser'));
    }

    public function testALongFilterKeepsTheCookieWithinTheBrowsersSizeLimit(): void
    {
        // A browser keeps a cookie of at most 4096 bytes (name and value as sent; setcookie() sends the value rawurlencode()d).
        // The saved search with 400 x «æ» in Ref. was about 2,520 bytes before; encoding every character took it over 4,096.
        [$cookie] = $this->ok(['refs' => str_repeat('æ', 400), 'kasser' => '2', 'sort' => 'tidspkt desc']);
        $wire = self::wireSize($cookie);
        $this->assertLessThan(2600, $wire, "the cookie as sent: $wire bytes");
    }

    public function testASearchWithoutASemicolonIsSavedAsBefore(): void
    {
        foreach ([str_repeat('æ', 660) . '%%%', str_repeat('%', 900)] as $ref) {
            [$cookie] = $this->ok(['refs' => $ref, 'kasser' => '2', 'sort' => 'tidspkt desc']);
            $this->assertStringNotContainsString('%25', $cookie, 'no escaping without a «;»');
            $this->assertStringNotContainsString(';3', substr($cookie, -2), 'not the escaped format');
            $wire = self::wireSize($cookie);
            $this->assertLessThanOrEqual(4096, $wire, "within the browser's limit: $wire bytes");
            $this->assertSame($ref, $this->field($this->page('', $cookie), 'refs'), 'Ref. comes back as typed');
        }
    }

    public function testASearchTooLongForTheBrowserIsForgotten(): void
    {
        // With a «;» the escaped search would be over 4096 bytes: the page deletes the saved search instead of saving one
        // the browser drops (it would keep the previous search and show it on the next visit).
        [$cookie] = $this->ok(['refs' => str_repeat('æ', 700) . ';x', 'kasser' => '2']);
        $this->assertSame('', $cookie, 'no saved search');
        // A space is sent as %20 (3 bytes): 1100 x «x » is too long, also without a «;».
        [$cookie] = $this->ok(['refs' => str_repeat('x ', 1100) . 'z', 'kasser' => '2', 'sort' => 'tidspkt desc']);
        $this->assertSame('', $cookie, 'no saved search for a search with many spaces');
        // «~» is sent as is (1 byte): 1400 x «~» fits and is kept.
        [$cookie] = $this->ok(['refs' => str_repeat('~', 1400), 'kasser' => '2', 'sort' => 'tidspkt desc']);
        $this->assertSame(str_repeat('~', 1400), $this->field($this->page('', $cookie), 'refs'));
    }

    public function testASearchOfExactly4096BytesIsKeptAndOneMoreIsForgotten(): void
    {
        $fields = ['kasser' => '2', 'sort' => 'tidspkt desc'];
        [$cookie] = $this->ok($fields + ['refs' => ';X']);
        $room = 4096 - self::wireSize($cookie); // each further «X» adds one byte
        $this->assertGreaterThan(0, $room);
        $ref = ';' . str_repeat('X', 1 + $room);
        [$cookie] = $this->ok($fields + ['refs' => $ref]);
        $this->assertSame(4096, self::wireSize($cookie), 'exactly at the limit');
        $this->assertSame($ref, $this->field($this->page('', $cookie), 'refs'), 'kept and read back as typed');
        [$cookie] = $this->ok($fields + ['refs' => $ref . 'X']);
        $this->assertSame('', $cookie, 'one byte over the limit: no saved search');
    }

    /** The cookie's size as the browser counts it: the name and the value as setcookie() sends it (rawurlencode()), no «=». */
    private static function wireSize(string $cookie): int
    {
        return strlen('saldi_kassespor' . rawurlencode($cookie));
    }

    public function testACookieSavedBeforeTheChangeIsReadAsBefore(): void
    {
        // The 19 fields OK saved before (no format field): sort;nysort;Bondato;...;Kasse (field 15);Ref.;lines;Bord;status
        $page = $this->page('', ';;;;;;;;;;;;;;2;;50;;');
        $this->assertSame(['kasse 2'], $this->receipts($page));
        $this->assertSame('2', $this->field($page, 'kasser'));
    }

    /**
     * Press OK in the search row with $fields filled in.
     *
     * @return array{0: string, 1: DOMXPath} the cookie value the page saves, and the page OK shows
     */
    private function ok(array $fields): array
    {
        $post = array_merge(['submit' => 'OK', 'linjeantal' => '50', 'fakturadatoer' => '01102026:31102026'], $fields);
        $res = $this->runPage('', '-', $post);
        $this->assertMatchesRegularExpression('/^chartest-cookie: (\S*)$/m', $res['stderr'], "OK saves a cookie.\nstderr: {$res['stderr']}");
        preg_match('/^chartest-cookie: (\S*)$/m', $res['stderr'], $m);
        return [(string)base64_decode($m[1]), $this->xpath($res['stdout'])];
    }

    private function page(string $query, string $cookie): DOMXPath
    {
        return $this->xpath($this->runPage($query, $cookie, null)['stdout']);
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        return new DOMXPath($doc);
    }

    /** @return array{stdout: string, stderr: string, exit: int} */
    private function runPage(string $query, string $cookie, ?array $post): array
    {
        $args = [CharacterizationEnv::sessionId(), $query, $cookie];
        if ($post !== null) {
            $args[] = json_encode($post);
        }
        $res = self::runChild('run_kassespor_cookie_page.php', $args);
        $this->assertSame(0, $res['exit'], "the page ends normally.\nstderr: {$res['stderr']}");
        $this->assertStringContainsString('name="kasser"', $res['stdout'], "the page is drawn.\nstderr: {$res['stderr']}");
        foreach (explode("\n", $res['stderr']) as $line) {
            // The page's legacy notices (unset request keys, NULL cookie fields) are not this test's concern; the cookie lines are.
            if (preg_match('/^chartest-diagnostic: (.*)$/', $line, $m) && preg_match('/rawurl|array_map|implode|cookie/i', $m[1])) {
                $this->fail("a PHP diagnostic about the cookie: $line");
            }
        }
        return $res;
    }

    /** @return list<string> the receipts the page lists, read from the Id links */
    private function receipts(DOMXPath $page): array
    {
        $names = [];
        foreach ($page->query("//a[contains(@href, 'ordre.php?id=')]") as $link) {
            $id = (int)trim($link->textContent);
            if (isset(self::$receipts[$id])) {
                $names[] = self::$receipts[$id];
            }
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_NATURAL);
        return $names;
    }

    private function field(DOMXPath $page, string $name): ?string
    {
        $input = $page->query("//input[@name='$name']")->item(0);
        return $input instanceof DOMElement ? $input->getAttribute('value') : null;
    }
}
