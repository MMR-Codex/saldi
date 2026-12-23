<?php
//                ___   _   _   ___  _     ___  _ _
//               / __| / \ | | |   \| |   |   \| / /
//               \__ \/ _ \| |_| |) | | _ | |) |  <
//               |___/_/ \_|___|___/|_||_||___/|_\_\
//
// --- includes/payListNordeaIso.php --- ver 5.1.1 --- 2026.12.21 ---
// LICENSE
//
// This program is free software. You can redistribute it and / or
// modify it under the terms of the GNU General Public License (GPL)
// which is published by The Free Software Foundation; either in version 2
// of this license or later version of your choice.
// However, respect the following:
//
// It is forbidden to use this program in competition with Saldi.DK ApS
// or other proprietor of the program without prior written agreement.
//
// The program is published with the hope that it will be beneficial,
// but WITHOUT ANY KIND OF CLAIM OR WARRANTY.
// See GNU General Public License for more details.
//
// Copyright (c) 2003-2026 Danosoft ApS
// -----------------------------------------------------------------------------------
//
// 20261221 CL/SZ SST-749: New file that builds the «Nordea (ISO 20022)» payment file (pain.001.001.03 for Nordea Business).
//                It replaces Nordea's old UTF file, which Nordea retires at the end of 2026.
//                It follows Nordea's Corporate Access pain.001 v3 guide, with the agreement number, the signer ID and FI cards +71, +73 and +75.
//                FI payment IDs must pass their check digit, dates must be real dates, an empty list is refused and XML-invalid characters are dropped.

/** Payment types sent as account-to-account transfers (BEC/SDC codes). */
const NORDEA_ISO_TRANSFER_TYPES = ['ERH355', 'ERH356', 'SDC3'];

/** Payment types sent as FI cards: the card type and the length of its payment ID (0: the card has none). */
const NORDEA_ISO_CARD_TYPES = [
	'ERH351' => ['71', 15], 'SDCK020' => ['71', 15],
	'ERH357' => ['73', 0], 'SDCK073' => ['73', 0],
	'ERH358' => ['75', 16], 'SDCK075' => ['75', 16],
];

/**
 * A Danish account (reg.nr. followed by the account number) as the 14-digit BBAN Nordea asks for:
 * the 4-digit reg.nr. and the account number right-aligned in 10 digits.
 *
 * @param string|null $account The account as stored on the payment line, e.g. "20000810494433" or "2000 810494433"
 * @param bool $complete True when the account must already have all 14 digits (a recipient's account, as the page checks)
 * @return string|null The 14 digits, or null when the value is not a Danish reg.nr. and account number
 */
function nordeaIsoBban(?string $account, bool $complete = false): ?string {
	$digits = preg_replace('/[\s.\-]/', '', (string)$account);
	if (!preg_match($complete ? '/^\d{14}$/' : '/^\d{5,14}$/', $digits)) {
		return null;
	}
	return substr($digits, 0, 4) . str_pad(substr($digits, 4), 10, '0', STR_PAD_LEFT);
}

/**
 * The Danish IBAN for a 14-digit BBAN: "DK", two check digits (ISO 7064 mod 97-10) and the BBAN.
 *
 * @param string $bban 14 digits from nordeaIsoBban()
 * @return string e.g. "DK5000400440116243"
 */
function nordeaIsoIban(string $bban): string {
	// "DK00" moved behind the BBAN, with D=13 and K=20.
	$number = $bban . '132000';
	$rest = 0;
	foreach (str_split($number, 7) as $part) {
		$rest = (int)(($rest . $part) % 97);
	}
	return 'DK' . str_pad((string)(98 - $rest), 2, '0', STR_PAD_LEFT) . $bban;
}

/**
 * Text for an XML element: trimmed, cut to the field's length and escaped.
 *
 * @param string|null $text UTF-8
 * @param int $maxLength Characters, not bytes
 * @return string
 */
function nordeaIsoText(?string $text, int $maxLength): string {
	// Control characters XML 1.0 cannot hold are dropped; invalid UTF-8 gives '' (a name is then refused as missing).
	$text = (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string)$text);
	$text = trim((string)preg_replace('/\s+/u', ' ', $text));
	return htmlspecialchars(mb_substr($text, 0, $maxLength, 'UTF-8'), ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * The modulus 10 check digit of an FI card payment ID (Nordea's Appendix Denmark: +71 and +75 IDs end in one): weights
 * 2 and 1 from the right, products above 9 reduced by their digit sum, the total a multiple of 10.
 *
 * @param string $paymentId Digits only, including the check digit
 * @return bool
 */
function nordeaIsoCheckDigitOk(string $paymentId): bool {
	$sum = 0;
	$digits = strrev($paymentId);
	for ($i = 0; $i < strlen($digits); $i++) {
		$digit = (int)$digits[$i];
		if ($i % 2 === 1) {
			$digit *= 2;
			if ($digit > 9) {
				$digit -= 9;
			}
		}
		$sum += $digit;
	}
	return $sum % 10 === 0;
}

/**
 * Builds a pain.001.001.03 file for Nordea Business from the lines of a payment list, after Nordea's
 * Corporate Access guide (Appendix Denmark and the pain.001 v3 examples). The lines are grouped into one payment block
 * per own account and date, as each block has one debit account and one execution date. Account transfers go to the
 * recipient's IBAN; FI cards +71, +73 and +75 go to the creditor number with the card type and payment ID as a
 * structured reference. Any refused line, or a missing agreement number or signer ID, means no file.
 *
 * @param array{name: string, agreement: string, signer: string} $sender The company name (adresser art 'S'), the
 *     agreement number with Nordea (8 to 18 digits, Dbtr Id BANK) and the signer ID (InitgPty Id CUST); UTF-8
 * @param array<int, array{id: int|string, bet_type: string|null, fra_kto: string|null, egen_ref: string|null,
 *     til_kto: string|null, modt_navn: string|null, kort_ref: string|null, belob_cents: int, betalingsdato: string,
 *     valuta: string|null}> $lines The payment lines in the page's order, UTF-8; belob_cents is the amount in øre,
 *     betalingsdato is Y-m-d, til_kto is the recipient's account or an FI card's creditor number and kort_ref the
 *     text to the recipient or an FI card's payment ID
 * @param string $msgId Unique id of this file, max 35 characters
 * @param string $created Creation time, Y-m-d\TH:i:s
 * @return array{xml: string|null, errors: list<array{line: int, code: string, value: string}>} The file, or what
 *     stops it: line counts from 1 (0 for the settings and an empty list); code is one of agreement, signer, empty,
 *     type, from_account, to_account, creditor, payment_id, name, currency, amount, date. betalingsdato must be a
 *     real date as Y-m-d (the caller passes anything else through, so it is refused here)
 */
function nordeaIsoBuild(array $sender, array $lines, string $msgId, string $created): array {
	$errors = [];
	$agreement = preg_replace('/\s/', '', (string)($sender['agreement'] ?? ''));
	$signer = nordeaIsoText($sender['signer'] ?? '', 35);
	if (!preg_match('/^\d{8,18}$/', $agreement)) {
		$errors[] = ['line' => 0, 'code' => 'agreement', 'value' => $agreement];
	}
	if ($signer === '') {
		$errors[] = ['line' => 0, 'code' => 'signer', 'value' => ''];
	}
	if (!$lines) {
		$errors[] = ['line' => 0, 'code' => 'empty', 'value' => ''];
	}
	$blocks = [];
	foreach (array_values($lines) as $index => $line) {
		$lineNo = $index + 1;
		$lineErrors = [];
		$betType = strtoupper(trim((string)$line['bet_type']));
		$card = NORDEA_ISO_CARD_TYPES[$betType] ?? null;
		$fromBban = nordeaIsoBban($line['fra_kto']);
		$toBban = $creditor = $paymentId = null;
		$currency = strtoupper(trim((string)$line['valuta'])) ?: 'DKK';
		if (!$card && !in_array($betType, NORDEA_ISO_TRANSFER_TYPES, true)) {
			$lineErrors[] = ['line' => $lineNo, 'code' => 'type', 'value' => $betType];
		}
		if ($fromBban === null) {
			$lineErrors[] = ['line' => $lineNo, 'code' => 'from_account', 'value' => (string)$line['fra_kto']];
		}
		if ($card) {
			$digits = preg_replace('/\s/', '', (string)$line['til_kto']);
			if (preg_match('/^\d{1,8}$/', $digits)) {
				$creditor = str_pad($digits, 8, '0', STR_PAD_LEFT);
			} else {
				$lineErrors[] = ['line' => $lineNo, 'code' => 'creditor', 'value' => (string)$line['til_kto']];
			}
			if ($card[1]) {
				$digits = preg_replace('/\s/', '', (string)$line['kort_ref']);
				if (preg_match('/^\d{1,' . $card[1] . '}$/', $digits) && nordeaIsoCheckDigitOk($digits)) {
					$paymentId = str_pad($digits, $card[1], '0', STR_PAD_LEFT);
				} else {
					$lineErrors[] = ['line' => $lineNo, 'code' => 'payment_id', 'value' => (string)$line['kort_ref']];
				}
			}
		} elseif (!$lineErrors || $lineErrors[0]['code'] !== 'type') {
			$toBban = nordeaIsoBban($line['til_kto'], true);
			if ($toBban === null) {
				$lineErrors[] = ['line' => $lineNo, 'code' => 'to_account', 'value' => (string)$line['til_kto']];
			}
		}
		if (nordeaIsoText($line['modt_navn'], 35) === '') {
			$lineErrors[] = ['line' => $lineNo, 'code' => 'name', 'value' => ''];
		}
		if ($currency !== 'DKK') {
			$lineErrors[] = ['line' => $lineNo, 'code' => 'currency', 'value' => $currency];
		}
		$date = (string)$line['betalingsdato'];
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $ymd) || !checkdate((int)$ymd[2], (int)$ymd[3], (int)$ymd[1])) {
			$lineErrors[] = ['line' => $lineNo, 'code' => 'date', 'value' => $date];
		}
		if ((int)$line['belob_cents'] <= 0) {
			$lineErrors[] = ['line' => $lineNo, 'code' => 'amount', 'value' => number_format((int)$line['belob_cents'] / 100, 2, ',', '.')];
		}
		if ($lineErrors) {
			array_push($errors, ...$lineErrors);
			continue;
		}
		$blockKey = $fromBban . '|' . $line['betalingsdato'];
		$blocks[$blockKey]['fromBban'] = $fromBban;
		$blocks[$blockKey]['date'] = $line['betalingsdato'];
		$blocks[$blockKey]['lines'][] = $line + ['toBban' => $toBban, 'card' => $card ? $card[0] : null, 'creditor' => $creditor, 'paymentId' => $paymentId];
	}
	if ($errors) {
		return ['xml' => null, 'errors' => $errors];
	}

	$count = 0;
	$totalCents = 0;
	foreach ($blocks as $block) {
		foreach ($block['lines'] as $line) {
			$count++;
			$totalCents += (int)$line['belob_cents'];
		}
	}
	$amount = static fn(int $cents): string => sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
	$senderName = nordeaIsoText($sender['name'] ?? '', 70);
	$senderNm = $senderName === '' ? '' : "<Nm>$senderName</Nm>";

	$xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
	$xml .= "<Document xmlns=\"urn:iso:std:iso:20022:tech:xsd:pain.001.001.03\" xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\">\n";
	$xml .= "<CstmrCdtTrfInitn>\n";
	$xml .= "<GrpHdr>\n";
	$xml .= "<MsgId>" . nordeaIsoText($msgId, 35) . "</MsgId>\n";
	$xml .= "<CreDtTm>" . nordeaIsoText($created, 19) . "</CreDtTm>\n";
	$xml .= "<NbOfTxs>$count</NbOfTxs>\n";
	$xml .= "<CtrlSum>" . $amount($totalCents) . "</CtrlSum>\n";
	$xml .= "<InitgPty>$senderNm<Id><OrgId><Othr><Id>$signer</Id><SchmeNm><Cd>CUST</Cd></SchmeNm></Othr></OrgId></Id></InitgPty>\n";
	$xml .= "</GrpHdr>\n";
	$blockNo = 0;
	foreach ($blocks as $block) {
		$blockNo++;
		$blockCents = 0;
		foreach ($block['lines'] as $line) {
			$blockCents += (int)$line['belob_cents'];
		}
		$xml .= "<PmtInf>\n";
		$xml .= "<PmtInfId>" . nordeaIsoText($msgId, 30) . "-$blockNo</PmtInfId>\n";
		$xml .= "<PmtMtd>TRF</PmtMtd>\n";
		$xml .= "<NbOfTxs>" . count($block['lines']) . "</NbOfTxs>\n";
		$xml .= "<CtrlSum>" . $amount($blockCents) . "</CtrlSum>\n";
		$xml .= "<PmtTpInf><InstrPrty>NORM</InstrPrty><SvcLvl><Cd>NURG</Cd></SvcLvl><CtgyPurp><Cd>SUPP</Cd></CtgyPurp></PmtTpInf>\n";
		$xml .= "<ReqdExctnDt>" . nordeaIsoText($block['date'], 10) . "</ReqdExctnDt>\n";
		$xml .= "<Dbtr>$senderNm<PstlAdr><Ctry>DK</Ctry></PstlAdr><Id><OrgId><Othr><Id>$agreement</Id><SchmeNm><Cd>BANK</Cd></SchmeNm></Othr></OrgId></Id></Dbtr>\n";
		$xml .= "<DbtrAcct><Id><IBAN>" . nordeaIsoIban($block['fromBban']) . "</IBAN></Id><Ccy>DKK</Ccy></DbtrAcct>\n";
		$xml .= "<DbtrAgt><FinInstnId><BIC>NDEADKKK</BIC><PstlAdr><Ctry>DK</Ctry></PstlAdr></FinInstnId></DbtrAgt>\n";
		foreach ($block['lines'] as $line) {
			// Nordea shows the first 20 characters of the EndToEndId on the payer's statement, like the own reference in the UTF file.
			$endToEnd = nordeaIsoText($line['egen_ref'], 35);
			if ($endToEnd === '') {
				$endToEnd = (string)(int)$line['id'];
			}
			$xml .= "<CdtTrfTxInf>\n";
			$xml .= "<PmtId><InstrId>" . (int)$line['id'] . "</InstrId><EndToEndId>$endToEnd</EndToEndId></PmtId>\n";
			$xml .= "<Amt><InstdAmt Ccy=\"DKK\">" . $amount((int)$line['belob_cents']) . "</InstdAmt></Amt>\n";
			$xml .= "<CdtrAgt><FinInstnId><PstlAdr><Ctry>DK</Ctry></PstlAdr></FinInstnId></CdtrAgt>\n";
			$xml .= "<Cdtr><Nm>" . nordeaIsoText($line['modt_navn'], 35) . "</Nm><PstlAdr><Ctry>DK</Ctry></PstlAdr></Cdtr>\n";
			if ($line['card']) {
				$xml .= "<CdtrAcct><Id><Othr><Id>{$line['creditor']}</Id><SchmeNm><Prtry>OCR</Prtry></SchmeNm></Othr></Id></CdtrAcct>\n";
				$reference = $line['card'] . ($line['paymentId'] ? '/' . $line['paymentId'] : '');
				// On +71 and +75 the line's text field holds the payment ID; +73 has none, so its text goes to the recipient.
				$message = $line['card'] === '73' ? nordeaIsoText($line['kort_ref'], 140) : '';
				$xml .= "<RmtInf>" . ($message !== '' ? "<Ustrd>$message</Ustrd>" : '');
				$xml .= "<Strd><CdtrRefInf><Tp><CdOrPrtry><Cd>SCOR</Cd></CdOrPrtry></Tp><Ref>$reference</Ref></CdtrRefInf></Strd></RmtInf>\n";
			} else {
				$xml .= "<CdtrAcct><Id><IBAN>" . nordeaIsoIban($line['toBban']) . "</IBAN></Id></CdtrAcct>\n";
				$message = nordeaIsoText($line['kort_ref'], 140);
				if ($message !== '') {
					$xml .= "<RmtInf><Ustrd>$message</Ustrd></RmtInf>\n";
				}
			}
			$xml .= "</CdtTrfTxInf>\n";
		}
		$xml .= "</PmtInf>\n";
	}
	$xml .= "</CstmrCdtTrfInitn>\n";
	$xml .= "</Document>\n";
	return ['xml' => $xml, 'errors' => []];
}
