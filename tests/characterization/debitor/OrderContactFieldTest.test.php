<?php
// 20261223 CL/MMR SST-1223 Att. on a sales order lists every contact of the customer, also when Att. is filled in.
// 20261223 CL/MMR SST-1223 Review: LATIN9 names are kept byte for byte, each option carries its own mobile, and a locked order with an empty Att. stays empty.

namespace Saldi\Tests\OrderContactField;

use PHPUnit\Framework\TestCase;

final class OrderContactFieldTest extends TestCase
{
	private const HELPER = __DIR__ . '/../../../debitor/orderIncludes/renderContactField.php';
	private const ORDER_PAGE = __DIR__ . '/../../../debitor/ordre.php';

	public function testEmptyAttPicksTheFirstContactAndStillListsTheOthers(): void
	{
		$xpath = $this->render('', array('Peter', 'Hans'), array('11111111', '22222222'), '');
		$options = $xpath->query('//select[@id="kontakt_select"]/option');
		self::assertSame(array('Peter', 'Hans', ''), $this->values($options));
		self::assertSame('Peter', $xpath->query('//select[@id="kontakt_select"]/option[@selected]')->item(0)->getAttribute('value'));
		self::assertSame('Peter', $this->hiddenValue($xpath));
		self::assertSame(0, $xpath->query('//datalist')->length, 'Att. must not be a text field with suggestions');
		self::assertStringContainsString('display:none', $xpath->query('//input[@id="kontakt_custom"]')->item(0)->getAttribute('style'));
		self::assertStringNotContainsString('display:none', $xpath->query('//select[@id="kontakt_select"]')->item(0)->getAttribute('style'));
	}

	public function testSavedSecondContactIsSelected(): void
	{
		$xpath = $this->render('Hans', array('Peter', 'Hans'), array('11111111', '22222222'), '22222222');
		self::assertSame('Hans', $xpath->query('//select[@id="kontakt_select"]/option[@selected]')->item(0)->getAttribute('value'));
		self::assertSame('Hans', $this->hiddenValue($xpath));
		self::assertSame('22222222', $xpath->query('//input[@name="kontakt_tlf"]')->item(0)->getAttribute('value'));
	}

	public function testSavedFreeTextIsKeptInTheTextField(): void
	{
		$xpath = $this->render('Anne Andersen', array('Peter', 'Hans'), array('1', '2'), '');
		self::assertSame('Anne Andersen', $this->hiddenValue($xpath));
		$custom = $xpath->query('//input[@id="kontakt_custom"]')->item(0);
		self::assertSame('Anne Andersen', $custom->getAttribute('value'));
		self::assertStringNotContainsString('display:none', $custom->getAttribute('style'));
		self::assertStringContainsString('display:none', $xpath->query('//select[@id="kontakt_select"]')->item(0)->getAttribute('style'));
		self::assertTrue($xpath->query('//select[@id="kontakt_select"]/option[@selected]')->item(0)->hasAttribute('data-kontakt-custom'));
		self::assertSame(array('Peter', 'Hans', ''), $this->values($xpath->query('//select[@id="kontakt_select"]/option')));
	}

	public function testNamesWithQuotesAndMarkupRoundTripAndTheirPhoneIsOnTheOption(): void
	{
		$name = 'O\'Brien "<script>alert(1)</script>" & Æøå';
		$html = $this->html($name, array('Peter', $name), array('11111111', "33 '33"), '');
		$xpath = $this->xpath($html);
		self::assertSame($name, $this->hiddenValue($xpath));
		self::assertSame($name, $xpath->query('//select[@id="kontakt_select"]/option[@selected]')->item(0)->getAttribute('value'));
		self::assertSame($name, $xpath->query('//select[@id="kontakt_select"]/option[@selected]')->item(0)->textContent);
		self::assertSame(1, $xpath->query('//script')->length, 'a name must not add a script element');
		self::assertSame(array('11111111', "33 '33", ''), $this->phones($xpath));
		self::assertStringNotContainsString('kontaktTlfMap', $html, 'the phone comes from the picked option, not a name lookup');
	}

	public function testTwoContactsWithTheSameNameEachKeepTheirOwnMobile(): void
	{
		$xpath = $this->render('', array('Hans', 'Hans', 'hasOwnProperty'), array('11111111', '22222222', '33333333'), '');
		self::assertSame(array('Hans', 'Hans', 'hasOwnProperty', ''), $this->values($xpath->query('//select[@id="kontakt_select"]/option')));
		self::assertSame(array('11111111', '22222222', '33333333', ''), $this->phones($xpath));
		self::assertSame(1, $xpath->query('//select[@id="kontakt_select"]/option[@selected]')->length);
	}

	public function testLatin9NamesKeepTheirBytesInThePageCharset(): void
	{
		$soren = "S\xF8ren"; # «Søren» as a LATIN9 regnskab returns it
		$html = $this->html($soren, array('Peter', $soren, "\xC6blegaard"), array('11111111', '22222222', '33333333'), '22222222', false, 'ISO-8859-1');
		self::assertStringNotContainsString("\xEF\xBF\xBD", $html, 'no byte may become U+FFFD');
		self::assertStringContainsString("name=\"kontakt\" id=\"kontakt_hidden\" value=\"S\xF8ren\"", $html);
		self::assertStringContainsString("<option value=\"S\xF8ren\" data-tlf=\"22222222\" selected>S\xF8ren</option>", $html);
		self::assertStringContainsString("<option value=\"\xC6blegaard\" data-tlf=\"33333333\">\xC6blegaard</option>", $html);
		$xpath = $this->xpath(mb_convert_encoding($html, 'UTF-8', 'ISO-8859-1'));
		self::assertSame('Søren', $this->hiddenValue($xpath));
		self::assertSame('Søren', $xpath->query('//select[@id="kontakt_select"]/option[@selected]')->item(0)->getAttribute('value'));
		self::assertStringContainsString('display:none', $xpath->query('//input[@id="kontakt_custom"]')->item(0)->getAttribute('style'), 'the saved LATIN9 contact is found in the list');
	}

	public function testAContactMayHaveTheNameOfTheFreeTextChoice(): void
	{
		$xpath = $this->render('__custom__', array('Peter', '__custom__'), array('1', '44444444'), '');
		$options = $xpath->query('//select[@id="kontakt_select"]/option');
		self::assertSame(array('Peter', '__custom__', ''), $this->values($options));
		self::assertSame(1, $xpath->query('//select[@id="kontakt_select"]/option[@data-kontakt-custom]')->length);
		self::assertTrue($options->item(2)->hasAttribute('data-kontakt-custom'));
		self::assertFalse($options->item(1)->hasAttribute('data-kontakt-custom'));
		self::assertSame('__custom__', $xpath->query('//select[@id="kontakt_select"]/option[@selected]')->item(0)->getAttribute('value'));
		self::assertStringContainsString('display:none', $xpath->query('//input[@id="kontakt_custom"]')->item(0)->getAttribute('style'));
	}

	public function testDisabledOrderLocksTheFields(): void
	{
		$xpath = $this->render('Peter', array('Peter', 'Hans'), array('1', '2'), '', true);
		self::assertTrue($xpath->query('//select[@id="kontakt_select"]')->item(0)->hasAttribute('disabled'));
		self::assertTrue($xpath->query('//input[@id="kontakt_custom"]')->item(0)->hasAttribute('disabled'));
		self::assertTrue($xpath->query('//input[@name="kontakt_tlf"]')->item(0)->hasAttribute('disabled'));
	}

	public function testLockedOrderWithAnEmptyAttIsNotGivenTheFirstContact(): void
	{
		$xpath = $this->render('', array('Peter', 'Hans'), array('111', '222'), '', true);
		self::assertSame('', $this->hiddenValue($xpath), 'Gem on a locked original quote must not post a contact it did not have');
		self::assertSame(0, $xpath->query('//select[@id="kontakt_select"]/option[@selected and not(@data-kontakt-custom)]')->length);
		$custom = $xpath->query('//input[@id="kontakt_custom"]')->item(0);
		self::assertSame('', $custom->getAttribute('value'));
		self::assertStringNotContainsString('display:none', $custom->getAttribute('style'), 'the empty Att. is shown as it is stored');
		self::assertTrue($custom->hasAttribute('disabled'));
		self::assertStringContainsString('display:none', $xpath->query('//a[@id="kontakt_back_link"]')->item(0)->getAttribute('style'));
		$open = $this->render('', array('Peter', 'Hans'), array('111', '222'), '');
		self::assertSame('Peter', $this->hiddenValue($open), 'an open order still starts on the first contact');
	}

	public function testOrderPageUsesTheDropdownForCustomersWithContacts(): void
	{
		$source = file_get_contents(self::ORDER_PAGE);
		self::assertFalse(str_contains($source, "list='kontakt_options'"), 'Att. is still a text field with suggestions (datalist)');
		self::assertStringContainsString('print renderOrderContactField($kontakt, $a_kontakt_raw, $a_mobil, $kontakt_tlf', $source);
		self::assertStringContainsString('), !empty($disabled), $charset);', $source, 'the page charset is passed on');
		self::assertStringContainsString("\$a_kontakt_raw[\$x] = (string) \$r['navn'];", $source);
		self::assertStringContainsString('$a_email = $a_kontakt = $a_kontakt_raw = $a_mobil = array();', $source);
	}

	private function render($contact, array $contacts, array $mobiles, $phone, $disabled = false): \DOMXPath
	{
		return $this->xpath($this->html($contact, $contacts, $mobiles, $phone, $disabled));
	}

	private function html($contact, array $contacts, array $mobiles, $phone, $disabled = false, $charset = 'UTF-8'): string
	{
		self::assertFileExists(self::HELPER);
		require_once self::HELPER;
		return \renderOrderContactField($contact, $contacts, $mobiles, $phone, array(
			'att' => 'Att.',
			'att_tlf' => 'Att. tlf',
			'custom' => '-- Skriv selv --',
			'placeholder' => 'Skriv navn...',
			'list' => 'Liste',
		), $disabled, $charset);
	}

	private function xpath(string $html): \DOMXPath
	{
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$document->loadHTML('<?xml encoding="UTF-8"><html><body><table>' . $html . '</table></body></html>');
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		return new \DOMXPath($document);
	}

	private function hiddenValue(\DOMXPath $xpath): string
	{
		$hidden = $xpath->query('//input[@type="hidden" and @name="kontakt"]');
		self::assertSame(1, $hidden->length, 'exactly one submitted kontakt field');
		self::assertSame(0, $xpath->query('//select[@name="kontakt"] | //input[@type="text" and @name="kontakt"]')->length);
		return $hidden->item(0)->getAttribute('value');
	}

	/** @return string[] */
	private function values(\DOMNodeList $options): array
	{
		$values = array();
		foreach ($options as $option) {
			$values[] = $option->getAttribute('value');
		}
		return $values;
	}

	/** @return string[] The data-tlf of each option in the dropdown («Skriv selv» has none, so ''). */
	private function phones(\DOMXPath $xpath): array
	{
		$phones = array();
		foreach ($xpath->query('//select[@id="kontakt_select"]/option') as $option) {
			$phones[] = $option->getAttribute('data-tlf');
		}
		return $phones;
	}
}
