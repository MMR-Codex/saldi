<?php
// debitor/orderIncludes/renderContactField.php --- 2026-12-23
// Copyright (c) 2026 Danosoft ApS
// 20261223 CL/MMR SST-1223 Att. on a sales order is a dropdown with all the customer's contacts and «-- Skriv selv --» again, as before 20260807.
//                 The text field with suggestions (datalist) only suggested names that began with the text already in the field, so the other contacts were hidden once Att. was filled in.

/**
 * Render the order's Att. and Att. tlf. rows for a customer with contacts.
 *
 * Att. is a dropdown with every contact plus «-- Skriv selv --» (an option marked data-kontakt-custom, so a contact may have any name). Picking «Skriv selv» shows a text field for
 * another name, and «Liste» goes back to the dropdown. A saved name that is not one of the contacts opens in the
 * text field, so it is kept. The submitted value is the hidden field «kontakt». Picking a contact fills
 * Att. tlf. with the contact's mobile number (kontaktTlfMap).
 *
 * @param string|null $contact Current Att. value (raw text, as saved on the order).
 * @param string[] $contacts Contact names (raw text) in the order shown on the customer card.
 * @param array<int, string|null> $mobiles Mobile number for each contact, same index as $contacts.
 * @param string|null $contactPhone Current Att. tlf. value (raw text).
 * @param array{att: string, att_tlf: string, custom: string, placeholder: string, list: string} $labels Translated texts.
 * @param bool $disabled Whether the order fields are locked for editing.
 * @return string HTML table rows for Att. and Att. tlf. with the script that connects them.
 */
function renderOrderContactField($contact, $contacts, $mobiles, $contactPhone, $labels, $disabled = false)
{
	$contact = (string) $contact;
	$contacts = array_values(array_map('strval', $contacts));
	$esc = function ($value) {
		return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE);
	};
	$disabledAttr = $disabled ? ' disabled' : '';
	if ($contact === '' && count($contacts) > 0) {
		$contact = $contacts[0]; # default to the first contact, as before
	}
	$custom = ($contact !== '' && !in_array($contact, $contacts, true)) || count($contacts) === 0;
	$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;

	$html = "<script type=\"text/javascript\">\n";
	$html .= "var kontaktTlfMap = {};\n";
	$mapped = array();
	foreach ($contacts as $y => $name) {
		if (!isset($mapped[$name])) { # two contacts with the same name: the first one's number, as the dropdown selects the first
			$mapped[$name] = true;
			$html .= 'kontaktTlfMap[' . json_encode($name, $jsonFlags) . '] = ' . json_encode((string) ($mobiles[$y] ?? ''), $jsonFlags) . ";\n";
		}
	}
	$html .= "</script>\n";

	$selectStyle = $custom ? 'display:none' : '';
	$customStyle = $custom ? '' : 'display:none';
	$listStyle = ($custom && count($contacts) > 0 && !$disabled) ? '' : 'display:none';
	$html .= '<tr><td>' . $labels['att'] . '</td><td colspan="2">';
	$html .= "<input type=\"hidden\" name=\"kontakt\" id=\"kontakt_hidden\" value=\"" . $esc($contact) . "\">\n";
	$html .= "<select class=\"inputbox\" id=\"kontakt_select\" style=\"width:200px;$selectStyle\"$disabledAttr>\n";
	$selectedDone = false;
	foreach ($contacts as $name) {
		$selected = '';
		if (!$custom && !$selectedDone && $name === $contact) {
			$selected = ' selected';
			$selectedDone = true;
		}
		$html .= '<option value="' . $esc($name) . "\"$selected>" . $esc($name) . "</option>\n";
	}
	# «Skriv selv» is told apart by its attribute, not its value, so no contact name can be mistaken for it
	$html .= '<option value="" data-kontakt-custom="1"' . ($custom ? ' selected' : '') . '>' . $esc($labels['custom']) . "</option>\n";
	$html .= "</select>\n";
	$html .= '<input class="inputbox" type="text" id="kontakt_custom" style="width:170px;' . $customStyle . '" value="'
		. ($custom ? $esc($contact) : '') . '" placeholder="' . $esc($labels['placeholder']) . "\"$disabledAttr>";
	$html .= '<a href="#" id="kontakt_back_link" style="margin-left:4px;font-size:11px;' . $listStyle . '">' . $esc($labels['list']) . '</a>';
	$html .= "</td></tr>\n";
	$html .= '<tr><td>' . $labels['att_tlf'] . '</td><td colspan="2"><input class="inputbox" type="text" style="width:200px" name="kontakt_tlf" id="kontakt_tlf"'
		. ' onfocus="document.forms[0].fokus.value=this.name;" value="' . $esc($contactPhone) . '" onchange="javascript:docChange = true;"' . "$disabledAttr></td></tr>\n";
	$html .= "<script type=\"text/javascript\">
	$('#kontakt_select').on('change', function () {
		var picked = this.options[this.selectedIndex];
		var val = picked ? picked.value : '';
		if (picked && picked.getAttribute('data-kontakt-custom')) {
			$(this).hide();
			$('#kontakt_custom').show().focus();
			$('#kontakt_back_link').show();
			$('#kontakt_hidden').val($('#kontakt_custom').val());
			$('#kontakt_tlf').val('');
		} else {
			$('#kontakt_hidden').val(val);
			if (kontaktTlfMap.hasOwnProperty(val)) {
				$('#kontakt_tlf').val(kontaktTlfMap[val]);
			}
		}
		docChange = true;
	});
	$('#kontakt_custom').on('input change', function () {
		$('#kontakt_hidden').val($(this).val());
		docChange = true;
	});
	$('#kontakt_back_link').on('click', function (e) {
		e.preventDefault();
		$('#kontakt_custom').hide().val('');
		$(this).hide();
		var sel = document.getElementById('kontakt_select');
		sel.selectedIndex = 0;
		$(sel).show().trigger('change');
	});
</script>\n";
	return $html;
}
