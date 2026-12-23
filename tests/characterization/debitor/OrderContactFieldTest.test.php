<?php
// 20261223 CL/MMR SST-1223 Att. on a sales order lists every contact of the customer, also when Att. is filled in.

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

	public function testNamesWithQuotesAndMarkupRoundTripAndTheirPhoneIsMapped(): void
	{
		$name = 'O\'Brien "<script>alert(1)</script>" & Æøå';
		$html = $this->html($name, array('Peter', $name), array('11111111', "33 '33"), '');
		$xpath = $this->xpath($html);
		self::assertSame($name, $this->hiddenValue($xpath));
		self::assertSame($name, $xpath->query('//select[@id="kontakt_select"]/option[@selected]')->item(0)->getAttribute('value'));
		self::assertSame($name, $xpath->query('//select[@id="kontakt_select"]/option[@selected]')->item(0)->textContent);
		self::assertSame(2, $xpath->query('//script')->length, 'a name must not add a script element');
		$map = $this->phoneMap($html);
		self::assertSame(array('Peter' => '11111111', $name => "33 '33"), $map);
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

	public function testOrderPageUsesTheDropdownForCustomersWithContacts(): void
	{
		$source = file_get_contents(self::ORDER_PAGE);
		self::assertFalse(str_contains($source, "list='kontakt_options'"), 'Att. is still a text field with suggestions (datalist)');
		self::assertStringContainsString('print renderOrderContactField($kontakt, $a_kontakt_raw, $a_mobil, $kontakt_tlf', $source);
		self::assertStringContainsString("\$a_kontakt_raw[\$x] = (string) \$r['navn'];", $source);
		self::assertStringContainsString('$a_email = $a_kontakt = $a_kontakt_raw = $a_mobil = array();', $source);
	}

	private function render($contact, array $contacts, array $mobiles, $phone, $disabled = false): \DOMXPath
	{
		return $this->xpath($this->html($contact, $contacts, $mobiles, $phone, $disabled));
	}

	private function html($contact, array $contacts, array $mobiles, $phone, $disabled = false): string
	{
		self::assertFileExists(self::HELPER);
		require_once self::HELPER;
		return \renderOrderContactField($contact, $contacts, $mobiles, $phone, array(
			'att' => 'Att.',
			'att_tlf' => 'Att. tlf',
			'custom' => '-- Skriv selv --',
			'placeholder' => 'Skriv navn...',
			'list' => 'Liste',
		), $disabled);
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

	/** @return array<string, string> */
	private function phoneMap(string $html): array
	{
		preg_match_all('/^kontaktTlfMap\[(.*)\] = (.*);$/m', $html, $matches, PREG_SET_ORDER);
		$map = array();
		foreach ($matches as $match) {
			$map[json_decode($match[1], true)] = json_decode($match[2], true);
		}
		return $map;
	}
}
