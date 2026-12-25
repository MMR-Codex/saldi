<?php
// 20261225 CL/MMR SST-1315 Created.
//                 The piecework lines of a wage slip (sager/loenIncludes/retLoen.php) are saved with the typed quantities.
//                 Op, Ned and the surcharge columns were cut to whole numbers on Gem by an (int) cast, so «2,5» was saved as 2 and the slip paid half a unit too little.
//                 The columns hold three decimals, and the list shows a saved «2.5» as «2,5».
//                 The test opens an akkordafregning with one piecework line through the page (support/run_loen_page.php), types decimal quantities and presses Gem the way the browser posts the form.
//
// Requires the docker-compose stack - skips cleanly otherwise.

declare(strict_types=1);

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

final class LoenDecimalQuantityTest extends CharacterizationTestCase
{
    /** ids of the rows this test made, per table, removed in tearDown() */
    private array $made = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        CharacterizationEnv::resyncSequences(self::$tenant);
        // a tenant made by includes/opretfunc.php has no loen_enheder.procent, which the slip writes; tenants updated through opdat_3.2.php have it
        self::rows("ALTER TABLE loen_enheder ADD COLUMN IF NOT EXISTS procent numeric(15,3)");
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->made) as [$table, $id]) {
            if ($table === 'loen') {
                self::rows("DELETE FROM loen_enheder WHERE loen_id = $1", [$id]);
            }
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

    /**
     * An open akkordafregning on a case task with one piecework line (Op 1 at 100,00, Ned 1 at 50,00) of a list type 93410 item.
     *
     * @return array{0: int, 1: int} The akkordafregning (loen.id) and its piecework line (loen_enheder.id).
     */
    private function akkordafregning(): array
    {
        $sag = $this->insert('sager', ['sagsnr' => '934101', 'firmanavn' => 'Testsag', 'status' => 'Ordre modtaget']);
        $opg = $this->insert('opgaver', ['assign_id' => $sag, 'assign_to' => 'sager', 'nr' => 1, 'beskrivelse' => 'Opgave', 'status' => 'Aktiv']);
        $akk = $this->insert('loen', [
            'kategori' => 93410, 'sag_id' => $sag, 'sag_nr' => 934101, 'opg_id' => $opg, 'opg_nr' => 1, 'tekst' => 'Decimaler',
            'oprettet' => '1764834000', 'oprettet_af' => 'test', 'godkendt' => '', 'afvist' => '', 'afvist_af' => '', 'hvem' => '', 'sum' => 0,
            'art' => 'akk_afr', 'nummer' => 934101, 'loendate' => '2025-12-04', 'afsluttet' => '', 'afsluttet_af' => '', 'master_id' => 0,
            'ansatte' => '', 'fordeling' => '', 'timer' => '', 't50pct' => '', 't100pct' => '', 'loen' => '', 'skur' => '', 'mentor' => '', 'korsel' => '', 'datoer' => '',
        ]);
        $this->insert('grupper', ['art' => 'VG', 'kodenr' => '93410', 'beskrivelse' => 'Facade', 'box10' => 'on']);
        $vare = $this->insert('varer', ['varenr' => 'sf34dec', 'beskrivelse' => 'Akkordlinje', 'gruppe' => 93410]);
        $line = $this->insert('loen_enheder', ['loen_id' => $akk, 'vare_id' => $vare, 'varenr' => 'sf34dec', 'tekst' => '93410|Akkordlinje',
            'op' => 1, 'pris_op' => 100, 'ned' => 1, 'pris_ned' => 50]);
        return [$akk, $line];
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
        $xpath = new DOMXPath($doc);
        $fields = [];
        foreach ($xpath->query('//form//input[@name] | //form//select[@name] | //form//textarea[@name]') as $el) {
            $name = $el->getAttribute('name');
            $type = strtolower($el->getAttribute('type'));
            if ($type === 'submit' || (($type === 'checkbox' || $type === 'radio') && !$el->hasAttribute('checked'))) {
                continue;
            }
            if ($el->nodeName === 'select') {
                $selected = $xpath->query('.//option[@selected]', $el);
                $value = $selected->length ? $selected->item(0)->getAttribute('value') : '';
                if ($value === '' && ($first = $xpath->query('.//option', $el)->item(0))) {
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

    public function testGemKeepsDecimalQuantities(): void
    {
        [$akk, $line] = $this->akkordafregning();
        $form = self::formFields($this->page(http_build_query(['funktion' => 'ret_loen', 'id' => $akk])));
        $this->assertSame((string)$akk, $form['id'] ?? null, 'the form carries the slip id');
        $this->assertArrayHasKey('op', $form, 'the form has the Op column');
        $z = array_search('1', array_map('strval', $form['op']), true);
        $this->assertNotFalse($z, 'the piecework line is on the form with Op 1: ' . json_encode($form['op']));

        $form['op'][$z] = '2,5';
        $form['ned'][$z] = '1,25';
        $form['op_30'][$z] = '0,5';
        $this->page('funktion=ret_loen', $form + ['gem' => 'Gem']);

        $row = self::one("SELECT op, ned, op_30 FROM loen_enheder WHERE id = $1", [$line]);
        $this->assertNotNull($row, 'the piecework line is kept');
        $html = $this->page(http_build_query(['funktion' => 'ret_loen', 'id' => $akk]));
        preg_match('/name="op\\[' . $z . '\\]" value="([^"]*)"/', $html, $shown);
        // one comparison, so a failing run shows every saved quantity and what the reopened slip shows
        $this->assertSame(
            ['op' => '2.500', 'ned' => '1.250', 'op_30' => '0.500', 'shown op' => '2,5'],
            ['op' => $row['op'], 'ned' => $row['ned'], 'op_30' => $row['op_30'], 'shown op' => $shown[1] ?? null],
            'Gem saves Op «2,5», Ned «1,25» and Op 30% «0,5» as typed, and the reopened slip shows Op «2,5»'
        );
    }
}
