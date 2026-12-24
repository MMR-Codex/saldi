<?php
// 20261221 CL/SZ SST-976 Created.
//                Afvis on a transferred wage slip (sager/loenIncludes/retLoen.php) stamps the slip as rejected and makes an open copy with the same number for the employee to correct.
//                The copy keeps the slip's created date, but its creator (oprettet_af) was left empty, so the copy showed «Oprettet: … af:» without a name.
//                The test opens a transferred slip through the page (support/run_loen_page.php), presses Afvis with a reason the way the browser posts the form, and reads the copy.
//
// Requires the docker-compose stack - skips cleanly otherwise.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class LoenRejectedCopyTest extends CharacterizationTestCase
{
    /** ids of the rows this test made, per table, removed in tearDown() */
    private array $made = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        CharacterizationEnv::resyncSequences(self::$tenant);
    }

    protected function tearDown(): void
    {
        self::rows("DELETE FROM loen WHERE nummer = 976001");
        foreach (array_reverse($this->made) as [$table, $id]) {
            self::rows("DELETE FROM $table WHERE id = $1", [$id]);
        }
        $this->made = [];
    }

    /** Insert a row and remember it for tearDown(); returns its id. */
    private function insert(string $table, array $values): int
    {
        $cols = array_keys($values);
        $marks = array_map(static fn($i) => '$' . ($i + 1), array_keys($cols));
        $row = self::one(
            "INSERT INTO $table (" . implode(',', $cols) . ') VALUES (' . implode(',', $marks) . ') RETURNING id',
            array_values($values)
        );
        $this->made[] = [$table, (int)$row['id']];
        return (int)$row['id'];
    }

    /** A Timeløn slip on a case task, created by «montoer» and transferred, waiting for approval. */
    private function transferredSlip(): int
    {
        $sag = $this->insert('sager', ['sagsnr' => '976001', 'firmanavn' => 'Testsag', 'status' => 'Ordre modtaget']);
        $opg = $this->insert('opgaver', ['assign_id' => $sag, 'assign_to' => 'sager', 'nr' => 1, 'beskrivelse' => 'Opgave', 'status' => 'Aktiv']);
        $ansat = $this->insert('ansatte', ['navn' => 'Medarbejder A', 'nummer' => 976001, 'startdate' => '2020-01-01', 'trainee' => '', 'loen' => 200]);
        return (int)self::one(
            "INSERT INTO loen (art, nummer, kategori, loendate, sag_id, sag_nr, opg_id, opg_nr, tekst, ansatte, fordeling, timer,
                t50pct, t100pct, loen, skur, mentor, korsel, datoer, oprettet, oprettet_af, afsluttet, afsluttet_af, godkendt,
                afvist, afvist_af, master_id, hvem, sum)
             VALUES ('timer', 976001, 0, '2025-12-01', $1, 976001, $2, 1, 'Opstilling', $3, '100', '7.5', '0', '0', '200', '0|0',
                '0', '0', '2025-12-01', '1764572400', 'montoer', '1764600000', 'montoer', '', '', '', 0, '', 1500)
             RETURNING id",
            [$sag, $opg, (string)$ansat]
        )['id'];
    }

    /** Run the page; the error page and fatal errors fail the test. */
    private function page(string $query, ?array $post = null): string
    {
        $args = [CharacterizationEnv::sessionId(), $query];
        if ($post !== null) {
            $args[] = http_build_query($post);
        }
        $res = CharacterizationEnv::runChild(__DIR__ . '/../support/run_loen_page.php', $args);
        $this->assertStringNotContainsString('Noget gik galt', $res['stdout'], 'the error page is not shown');
        $this->assertSame(1, preg_match('/CHARTEST_DIAGNOSTICS (\[.*\])\s*$/', $res['stderr'], $m), "the runner reports its diagnostics:\n" . substr($res['stderr'], -2000));
        $fatal = array_filter(json_decode($m[1], true), static fn($d) => str_contains($d, 'Fatal') || str_contains($d, 'Uncaught'));
        $this->assertSame([], array_values($fatal), 'the page does not stop');
        return $res['stdout'];
    }

    /** The fields the slip form posts: every named input, select and textarea, as the browser sends them. */
    private static function formFields(string $html): array
    {
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $fields = [];
        foreach ((new DOMXPath($doc))->query('//form//input[@name] | //form//select[@name] | //form//textarea[@name]') as $el) {
            $name = $el->getAttribute('name');
            $type = strtolower($el->getAttribute('type'));
            if ($type === 'submit' || (($type === 'checkbox' || $type === 'radio') && !$el->hasAttribute('checked'))) {
                continue;
            }
            if ($el->nodeName === 'select') {
                $selected = (new DOMXPath($doc))->query('.//option[@selected]', $el);
                $value = $selected->length ? $selected->item(0)->getAttribute('value') : '';
                if ($value === '' && ($first = (new DOMXPath($doc))->query('.//option', $el)->item(0))) {
                    $value = $first->getAttribute('value');
                }
            } elseif ($el->nodeName === 'textarea') {
                $value = $el->textContent;
            } else {
                $value = $el->getAttribute('value');
            }
            parse_str(rawurlencode($name) . '=' . rawurlencode($value), $one);
            $fields = array_replace_recursive($fields, $one);
        }
        return $fields;
    }

    public function testTheRejectedSlipsCopyNamesItsCreator(): void
    {
        $id = $this->transferredSlip();
        $form = self::formFields($this->page(http_build_query(['funktion' => 'ret_loen', 'id' => $id])));
        $this->assertSame((string)$id, $form['id'] ?? null, 'the form carries the slip id');

        $this->page('funktion=ret_loen', $form + ['afvis' => 'Afvis', 'afvist_pga' => 'Forkert dato']);

        $rows = self::rows("SELECT id, afvist, oprettet_af, afvist_pga FROM loen WHERE nummer = 976001 ORDER BY id");
        $this->assertCount(2, $rows, 'Afvis leaves the rejected slip and makes one copy');
        $this->assertNotSame('', trim((string)$rows[0]['afvist']), 'the slip is stamped as rejected');
        $copy = $rows[1];
        $this->assertSame('', trim((string)$copy['afvist']), 'the copy is open');
        $this->assertSame('Forkert dato', $copy['afvist_pga'], 'the copy shows why the slip was rejected');
        $this->assertSame('montoer', $copy['oprettet_af'], 'the copy names who created the slip');

        $html = $this->page(http_build_query(['funktion' => 'ret_loen', 'id' => (int)$copy['id']]));
        $this->assertMatchesRegularExpression('#<b>af:</b>\s*montoer</td>#', $html, 'the copy shows «af: montoer» next to Oprettet');
    }
}
