<?php
// tests/characterization/finans/BogforJournalNoteApostropheTest.test.php
//
// Finans -> Kassekladde -> Bogfør: the field Bemærkning (finans/bogfor.php) on the page that shows the journal before
// it is posted. The field is filled with the journal's note, and Bogfør saves what the field holds as the journal's
// note (bogfor(): update kladdeliste set kladdenote). The note was put into value='...' as stored: an apostrophe ended
// the attribute, so the browser showed and posted only the text before it, and Bogfør saved that cut note.
//
// Pins: the field holds the stored note exactly (apostrophe, double quote, ampersand, angle brackets); posting the
// field as the browser reads it keeps the note; a plain note is unchanged.
//
// Requires the docker-compose stack - skips cleanly otherwise.
//
// History:
// 20261225 CL/MMR SST-1300 Created.
// 20261225 CL/MMR SST-1300 Codex round 1: libxml's warnings collected in scope, a fatal parse error fails; no @ on the cleanup.

require_once __DIR__ . '/../support/CharacterizationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class BogforJournalNoteApostropheTest extends CharacterizationTestCase
{
	/** The value of the Bemærkning field (name kladdenote) as a browser reads it, or null when there is none. */
	private static function noteField(string $html): ?string
	{
		// The legacy page is not well-formed HTML: libxml's warnings about it are collected, not shown; a fatal
		// parse error fails the test
		$dom = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			$parsed = $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
			$fatal = array_filter(libxml_get_errors(), static fn(LibXMLError $e): bool => $e->level === LIBXML_ERR_FATAL);
			libxml_clear_errors();
		} finally {
			libxml_use_internal_errors($previous);
		}
		self::assertTrue($parsed, 'the page parses');
		self::assertSame([], array_map(static fn(LibXMLError $e): string => trim($e->message), $fatal), 'no fatal parse error');
		foreach ($dom->getElementsByTagName('input') as $input) {
			if ($input->getAttribute('name') === 'kladdenote') {
				return $input->getAttribute('value');
			}
		}
		return null;
	}

	/** @return array<string, array{string}> */
	public static function notes(): array
	{
		return [
			'apostrophe' => ["Jensen's regning"],
			'apostrophe, quote, ampersand and angle brackets' => ["Peter's \"A\" & <moms> O'Brien"],
			'plain note' => ['Husleje marts'],
		];
	}

	#[DataProvider('notes')]
	public function test_bogfor_keeps_the_journal_note_as_typed(string $note): void
	{
		[$debit, $credit] = self::$fx->plainAccounts(2);
		$kladdeId = self::$fx->kladde([['debet' => $debit, 'kredit' => $credit, 'amount' => 250.00, 'tekst' => 'chartest note']], $note);

		// Bogfør in the journal opens the page without a POST: the preview with the Bemærkning field.
		$html = tempnam(sys_get_temp_dir(), 'chartest_note');
		$this->assertNotFalse($html, 'a temporary file for the page');
		try {
			$preview = self::runChild('run_bogfor_page.php', ['preview-bogfor', $kladdeId, CharacterizationEnv::sessionId(), '', $html]);
			$this->assertSame(0, $preview['exit'], $preview['stderr']);
			$field = self::noteField((string)file_get_contents($html));
		} finally {
			if (is_file($html)) {
				$this->assertTrue(unlink($html), 'the temporary file is removed');
			}
		}
		$this->assertNotNull($field, 'the page shows the Bemærkning field');

		// The Bogfør button posts the field as the browser holds it.
		$post = self::runChild('run_bogfor_page.php', ['bogfor', $kladdeId, CharacterizationEnv::sessionId(), '', '', (string)$field]);
		$this->assertSame(0, $post['exit'], $post['stderr']);

		$row = self::one('SELECT bogfort, kladdenote FROM kladdeliste WHERE id = $1', [$kladdeId]);
		$this->assertSame('V', trim((string)$row['bogfort']), 'the journal is posted');
		$this->assertSame($note, $row['kladdenote'], 'posting keeps the journal note');
		$this->assertSame($note, $field, 'the Bemærkning field holds the journal note as stored');
	}
}
