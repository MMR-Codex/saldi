<?php
// tests/characterization/finans/KontrolsporTextFilterTest.test.php
//
// Finans > Kontrolspor, filter field «Søgetekst»: a text with a comma or a semicolon finds the entries with that text.
// udvaelg() turned «,» and «;» into «:» for every field type but amounts, also for text (type TEXT), so
// «Husleje, januar» was searched as «husleje: januar»: it missed the entry, or showed one with a colon instead.
//
// The filter is built by the real udvaelg() with the field type kontrolspor.php passes, and run on a temporary table of
// entry texts in the test tenant (support/run_text_filter.php).
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1308 Created.
// 20261225 CL/MMR SST-1308 The runner reports every PHP diagnostic on stderr, which must stay empty (Codex round 1).

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class KontrolsporTextFilterTest extends CharacterizationTestCase
{
    /** @return list<string> the entry texts the «Søgetekst» filter keeps */
    private function kept(string $filter): array
    {
        $child = self::runChild('run_text_filter.php', [CharacterizationEnv::testDb(), $filter]);
        // stderr also carries the local runtime-permission notes of the shared temp folder; PHP diagnostics are what count
        preg_match_all('/^(?:PHP )?(?:Warning|Notice|Deprecated|Fatal error|Parse error):.*$/m', $child['stderr'], $diagnostics);
        $this->assertSame([], $diagnostics[0], 'no PHP diagnostics while the filter is built and run');
        $res = $this->runChildJson('run_text_filter.php', [CharacterizationEnv::testDb(), $filter]);
        $this->assertIsArray($res['kept'] ?? null, json_encode($res));
        return $res['kept'];
    }

    public function testATextWithACommaFindsThatEntry(): void
    {
        $this->assertSame(['Husleje, januar'], $this->kept('Husleje, januar'), 'the entry with the comma, not the one with a colon');
    }

    public function testATextWithASemicolonFindsThatEntry(): void
    {
        $this->assertSame(['Varekøb; diverse'], $this->kept('varekøb; diverse'));
    }

    public function testAWildcardSearchWithACommaFindsThatEntry(): void
    {
        $this->assertSame(['Husleje, januar'], $this->kept('husleje, jan*'));
    }

    public function testATextWithAColonStillFindsThatEntry(): void
    {
        $this->assertSame(['Kl. 12:30 møde'], $this->kept('12:30'));
    }

    public function testATextWithoutCommaStillFindsByPart(): void
    {
        $this->assertSame(['Husleje februar', 'Husleje, januar', 'Husleje: januar'], $this->kept('husleje'));
    }
}
