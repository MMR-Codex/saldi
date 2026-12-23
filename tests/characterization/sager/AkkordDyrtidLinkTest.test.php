<?php
// 20261221 CL/SZ SST-965 Created. Overfør of an akkordafregning (sager/loenIncludes/retLoen.php) links each of its rows to the Dyrtid slip with the row's date.
//                A rejected slip keeps its number and date, and its new copy has them too, so the lookup could take the rejected slip: the real slip stayed unlinked and was counted again on the next akkordafregning of the task.
//                The lookup is lifted from the source and run against the loen table of a fresh tenant.
// 20261221 CL/SZ SST-965 The lifted helper escapes through this class, so a db_escape_string() another test defined first (CI full run) is not used.
// 20261223 CL/SZ SST-965 (review) The lookup's SQL must order by id, and the transfer must link the slip the lookup found (where id='$r[id]').
//
// Requires the docker-compose stack - skips cleanly otherwise.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class AkkordDyrtidLinkTest extends CharacterizationTestCase
{
    private const RET_LOEN = __DIR__ . '/../../../sager/loenIncludes/retLoen.php';

    private const SAG_ID = 965001;
    private const OPG_ID = 965002;
    private const DATO = '2025-12-01';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!function_exists('akkDyrtidPaaDatoSql')) {
            $src = self::source();
            $a = strpos($src, 'function akkDyrtidPaaDatoSql(');
            if ($a !== false) {
                $b = strpos($src, "\n}\n", $a);
                // In a full run another test may already have defined db_escape_string() for its own connection,
                // so the lifted helper escapes through this class instead.
                eval(str_replace('db_escape_string(', 'AkkordDyrtidLinkTest::escape(', substr($src, $a, $b - $a + 2)));
            }
        }
    }

    protected function setUp(): void
    {
        self::assertTrue(function_exists('akkDyrtidPaaDatoSql'), 'akkDyrtidPaaDatoSql() is gone from sager/loenIncludes/retLoen.php');
        self::rows("delete from loen where sag_id = " . self::SAG_ID);
    }

    /** The quote escaping db_escape_string() does on PostgreSQL, for the lifted helper. */
    public static function escape($value): string
    {
        return str_replace("'", "''", (string)$value);
    }

    private static function source(): string
    {
        // a Windows checkout may have CRLF line endings
        return str_replace("\r\n", "\n", (string)file_get_contents(self::RET_LOEN));
    }

    /** Inserts a Dyrtid slip on the test task and returns its id. */
    private static function slip(int $nummer, ?string $afvist, string $dato = self::DATO, int $masterId = 0): int
    {
        $r = self::one(
            "insert into loen (art, nummer, sag_id, opg_id, loendate, afvist, afvist_af, afsluttet, master_id, timer)
             values ('akktimer', $1, $2, $3, $4, $5, $6, '1764834412', $7, '8.4' || chr(9) || '8.4') returning id",
            [$nummer, self::SAG_ID, self::OPG_ID, $dato, $afvist, $afvist === null || $afvist === '' ? '' : 'godkender', $masterId]
        );
        return (int)$r['id'];
    }

    /** @return list<int> The ids the transfer's lookup returns, first one first. */
    private static function lookup(string $dato = self::DATO): array
    {
        return array_map(
            static fn(array $r): int => (int)$r['id'],
            self::rows(akkDyrtidPaaDatoSql($dato, self::SAG_ID, self::OPG_ID))
        );
    }

    public function testTheRealSlipIsLinkedAndNotItsRejectedCopy(): void
    {
        // the ticket's shape: the rejected slip has the lower id, its copy carries the same number and date
        $rejected = self::slip(1, '1764834000');
        $real = self::slip(1, '');
        self::assertLessThan($real, $rejected);

        self::assertSame([$real], self::lookup());
    }

    public function testARejectedSlipAloneIsNeverLinked(): void
    {
        self::slip(1, '1764834000');
        self::assertSame([], self::lookup());
    }

    public function testASlipWithoutARejectionStampIsLinked(): void
    {
        // afvist is text: an old slip may hold NULL or spaces instead of ''
        $null = self::slip(2, null);
        $spaces = self::slip(3, '  ');
        self::assertSame([$null, $spaces], self::lookup());
    }

    public function testSlipsAreReturnedInIdOrderAndOnlyUnlinkedOnesOnTheDate(): void
    {
        $first = self::slip(4, '');
        self::slip(5, '', '2025-12-02');
        self::slip(6, '', self::DATO, 999999);
        $second = self::slip(7, '');
        self::assertSame([$first, $second], self::lookup());
        // the slips are inserted in id order, so the result alone would not notice a lost order by
        self::assertStringEndsWith('order by id', rtrim(akkDyrtidPaaDatoSql(self::DATO, self::SAG_ID, self::OPG_ID)));
    }

    public function testTheValuesAreCastAndEscaped(): void
    {
        $sql = akkDyrtidPaaDatoSql("2025-12-01' or '1'='1", "96'5001", "96'5002");
        self::assertStringContainsString("loendate='2025-12-01'' or ''1''=''1'", $sql);
        self::assertStringContainsString("sag_id='96' and opg_id='96'", $sql);
    }

    public function testTheTransferLoopUsesTheLookup(): void
    {
        $src = self::source();
        $sweep = strpos($src, "update loen set afsluttet='\$afsluttet',afsluttet_af='\$afsluttet_af',master_id='\$id'");
        self::assertNotFalse($sweep, 'the transfer UPDATE of the Dyrtid slips is gone');
        $lookup = strpos($src, 'if ($loen_date[$i] && $r=db_fetch_array(db_select(', $sweep);
        self::assertNotFalse($lookup, 'the transfer no longer looks up a Dyrtid slip per row');
        $line = substr($src, $lookup, strpos($src, "\n", $lookup) - $lookup);
        self::assertStringContainsString(
            'akkDyrtidPaaDatoSql(usdate($loen_date[$i]), $sag_id, $opg_id)',
            $line,
            'the transfer no longer links the Dyrtid slips through akkDyrtidPaaDatoSql()'
        );
        // the slip the lookup returned is the one linked, not another
        $link = strpos($src, "\$qtxt=\"update loen set master_id='\$id' where id='\$r[id]'\";", $lookup);
        $functionEnd = strpos($src, "\nfunction ", $lookup);
        self::assertNotFalse($link, 'the transfer no longer links the slip the lookup found');
        self::assertNotFalse($functionEnd);
        self::assertLessThan($functionEnd, $link, 'the link of the found slip is no longer in ret_loen()');
    }
}
