// 20261207 CL/MMR SST-1030 A date (range) typed in the order list's date picker + «Søg» searches what the field says.
// 20261208 CL/MMR SST-1030 Year 0 is not a date, as on the server (checkdate()); ISO input + «Søg» (Codex round 2).
// 20261221 CL/MMR SST-1030 The saved preference put back when the picker opens (also late) does not replace a typed range (Codex round 4).
import { test, expect } from '@playwright/test';
import { fileURLToPath } from 'node:url';

const asset = (path) => fileURLToPath(new URL(`../${path}`, import.meta.url));

/**
 * An isolated page with the order list's picker setup and an active filter (15-03-2026): autoUpdateInput off, ' : ' separator, the 'Clear' range, an
 * apply handler that does what debitor/ordreliste.php does with the dates (without the AJAX and the form submit), and its show handler, which puts the
 * saved preference (window.savedPref) back in the picker when the answer arrives. With window.holdPref set, the answer waits for window.releasePref().
 */
async function openPicker(page) {
    await page.route('http://saldi.test/**', route => route.fulfill({ contentType: 'text/html', body: `<!doctype html><html><body>
        <form><input name="search[ordrelst_faktura][fakturadate]" value="15-03-2026" style="margin:20px"></form></body></html>` }));
    await page.goto('http://saldi.test/debitor/ordreliste.php');
    for (const path of ['javascript/jquery-3.6.4.min.js', 'javascript/moment.min.js', 'javascript/daterangepicker.min.js', 'javascript/dateRangeTyped.js']) {
        await page.addScriptTag({ path: asset(path) });
    }
    await page.evaluate(() => {
        const input = document.querySelector('input');
        $(input).daterangepicker({
            singleDatePicker: false, autoUpdateInput: false, autoApply: false, linkedCalendars: false, alwaysShowCalendars: true,
            showCustomRangeLabel: true, startDate: moment('15-03-2026', 'DD-MM-YYYY'), endDate: moment('15-03-2026', 'DD-MM-YYYY'),
            ranges: { 'Clear': [], 'Dette år': [moment().startOf('year'), moment().endOf('year')] },
            locale: { format: 'DD-MM-YYYY', separator: ' : ', applyLabel: 'Søg', cancelLabel: 'Ryd', customRangeLabel: 'Brugerdefineret' },
        });
        const picker = $(input).data('daterangepicker');
        const typedRange = window.saldiDateRange.followTypedDateRange(input, picker);
        window.searched = [];
        window.savedPref = '15-03-2026';
        window.holdPref = false;
        window.prefAnswers = 0;
        window.picker = picker;
        $(input).on('apply.daterangepicker', function (ev, picker) {
            if (typedRange.typedEmpty()) {
                picker.chosenLabel = 'Clear';
            }
            typedRange.applyTyped();
            if (picker.chosenLabel === 'Clear') {
                window.searched.push('');
                return;
            }
            const start = picker.startDate.format('DD-MM-YYYY');
            const end = picker.endDate.format('DD-MM-YYYY');
            window.searched.push(start === end ? start : start + ' : ' + end);
        });
        $(input).on('show.daterangepicker', function (ev, picker) {
            const restoreStillWanted = typedRange.startRestore();
            const answer = () => {
                window.prefAnswers++;
                if (!restoreStillWanted()) {
                    return;
                }
                const saved = moment(window.savedPref, 'DD-MM-YYYY', true);
                picker.setStartDate(saved);
                picker.setEndDate(saved);
                picker.updateCalendars();
                picker.updateView();
            };
            if (window.holdPref) {
                window.releasePref = answer;
            } else {
                setTimeout(answer, 0);
            }
        });
    });
    return page.locator('input');
}

const pickerDates = (page) => page.evaluate(() => window.picker.startDate.format('DD-MM-YYYY') + ' : ' + window.picker.endDate.format('DD-MM-YYYY'));

test('reads the formats the server reads', async ({ page }) => {
    await openPicker(page);
    const read = await page.evaluate(() => {
        const cases = ['01012026:17112026', '01-01-2026:17-11-2026', '01-01-2026 : 17-11-2026', '01-01-2026 - 17-11-2026',
            '010126;171126', '1.1.2026:17/11/2026', '2026-01-01:2026-11-17', '17112026', '17-11-26', ' 17-11-2026 ',
            '', 'abc', '31-02-2026', '01012026:', '0101:17112026', '2026-11-17', '010100', '0000-01-01', '01-01-0000',
            '0000-01-01:2026-11-17'];
        const out = {};
        for (const text of cases) {
            const range = window.saldiDateRange.parseDateRange(text);
            out[text] = range ? range.start.format('YYYY-MM-DD') + '/' + range.end.format('YYYY-MM-DD') : null;
        }
        return out;
    });
    expect(read).toEqual({
        '01012026:17112026': '2026-01-01/2026-11-17',
        '01-01-2026:17-11-2026': '2026-01-01/2026-11-17',
        '01-01-2026 : 17-11-2026': '2026-01-01/2026-11-17',
        '01-01-2026 - 17-11-2026': '2026-01-01/2026-11-17',
        '010126;171126': '2026-01-01/2026-11-17',
        '1.1.2026:17/11/2026': '2026-01-01/2026-11-17',
        '2026-01-01:2026-11-17': '2026-01-01/2026-11-17',
        '17112026': '2026-11-17/2026-11-17',
        '17-11-26': '2026-11-17/2026-11-17',
        ' 17-11-2026 ': '2026-11-17/2026-11-17',
        '': null,
        'abc': null,
        '31-02-2026': null,
        '01012026:': null,
        '0101:17112026': null,
        '2026-11-17': '2026-11-17/2026-11-17',
        '010100': '2000-01-01/2000-01-01',
        '0000-01-01': null,
        '01-01-0000': null,
        '0000-01-01:2026-11-17': null,
    });
});

for (const [typed, expected] of [
    ['01012026:17112026', '01-01-2026 : 17-11-2026'],
    ['01-01-2026:17-11-2026', '01-01-2026 : 17-11-2026'],
    ['01-01-2026 : 17-11-2026', '01-01-2026 : 17-11-2026'],
    ['17112026', '17-11-2026'],
    ['2026-11-17', '17-11-2026'],
    ['', ''],
]) {
    test(`typed "${typed}" + Søg searches "${expected}"`, async ({ page }) => {
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const field = await openPicker(page);
        await field.click();
        await field.fill('');
        await field.pressSequentially(typed);
        await page.locator('.daterangepicker .applyBtn').click();
        expect(await page.evaluate(() => window.searched)).toEqual([expected]);
        expect(errors).toEqual([]);
    });
}

test('dates clicked in the calendar after typing still win', async ({ page }) => {
    const field = await openPicker(page);
    await field.click();
    await field.fill('');
    await field.pressSequentially('01012026:17112026');
    // the left calendar shows January 2026 after typing; click the 5th and the 9th
    await page.locator('.daterangepicker .drp-calendar.left td.available:not(.off)', { hasText: /^5$/ }).click();
    await page.locator('.daterangepicker .drp-calendar.left td.available:not(.off)', { hasText: /^9$/ }).click();
    await page.locator('.daterangepicker .applyBtn').click();
    expect(await page.evaluate(() => window.searched)).toEqual(['05-01-2026 : 09-01-2026']);
});

test('an emptied field followed by calendar clicks searches the clicked dates', async ({ page }) => {
    const field = await openPicker(page);
    await field.click();
    await field.fill('');
    await page.locator('.daterangepicker .drp-calendar.left td.available:not(.off)', { hasText: /^10$/ }).click();
    await page.locator('.daterangepicker .drp-calendar.left td.available:not(.off)', { hasText: /^12$/ }).click();
    await page.locator('.daterangepicker .applyBtn').click();
    expect(await page.evaluate(() => window.searched)).toEqual(['10-03-2026 : 12-03-2026']);
});

test('year 0, which the server rejects, is not sent as a date by «Søg»', async ({ page }) => {
    const field = await openPicker(page);
    await field.click();
    await field.fill('');
    await field.pressSequentially('0000-01-01');
    await page.locator('.daterangepicker .applyBtn').click();
    const searched = await page.evaluate(() => window.searched);
    expect(searched).toHaveLength(1);
    expect(searched[0]).not.toMatch(/0000/);
});

test('reopening the picker does not put the saved day back over a typed range', async ({ page }) => {
    const field = await openPicker(page);
    await page.evaluate(() => { window.savedPref = '12-10-2026'; });
    await field.click();
    await field.fill('');
    await field.pressSequentially('01102026:15102026');
    await field.press('Escape');
    await field.click();
    await expect.poll(() => page.evaluate(() => window.prefAnswers)).toBe(2);
    expect(await field.inputValue()).toBe('01102026:15102026');
    expect(await pickerDates(page)).toBe('01-10-2026 : 15-10-2026');
    await page.locator('.daterangepicker .applyBtn').click();
    expect(await page.evaluate(() => window.searched)).toEqual(['01-10-2026 : 15-10-2026']);
});

test('a saved preference that answers after typing does not replace the typed range', async ({ page }) => {
    const field = await openPicker(page);
    await page.evaluate(() => { window.savedPref = '12-10-2026'; window.holdPref = true; });
    await field.click();
    await field.fill('');
    await field.pressSequentially('01102026:15102026');
    await page.evaluate(() => window.releasePref());
    expect(await pickerDates(page)).toBe('01-10-2026 : 15-10-2026');
    await page.locator('.daterangepicker .applyBtn').click();
    expect(await page.evaluate(() => window.searched)).toEqual(['01-10-2026 : 15-10-2026']);
});

test('a saved preference that answers after calendar clicks does not replace the clicked dates', async ({ page }) => {
    const field = await openPicker(page);
    await page.evaluate(() => { window.holdPref = true; });
    await field.click();
    await page.locator('.daterangepicker .drp-calendar.left td.available:not(.off)', { hasText: /^10$/ }).click();
    await page.locator('.daterangepicker .drp-calendar.left td.available:not(.off)', { hasText: /^12$/ }).click();
    await page.evaluate(() => window.releasePref());
    await page.locator('.daterangepicker .applyBtn').click();
    expect(await page.evaluate(() => window.searched)).toEqual(['10-03-2026 : 12-03-2026']);
});

test('calendar clicks after typing, then reopening, put the saved day back as before', async ({ page }) => {
    const field = await openPicker(page);
    await field.click();
    await field.fill('');
    await field.pressSequentially('01102026:15102026');
    await page.locator('.daterangepicker .drp-calendar.left td.available:not(.off)', { hasText: /^5$/ }).click();
    await page.locator('.daterangepicker .drp-calendar.left td.available:not(.off)', { hasText: /^9$/ }).click();
    await field.press('Escape');
    await page.evaluate(() => { window.savedPref = '20-03-2026'; });
    await field.click();
    await expect.poll(() => page.evaluate(() => window.prefAnswers)).toBe(2);
    expect(await pickerDates(page)).toBe('20-03-2026 : 20-03-2026');
    await page.locator('.daterangepicker .applyBtn').click();
    expect(await page.evaluate(() => window.searched)).toEqual(['20-03-2026']);
});

test('«Søg» searches the typed range even when the picker was moved without a click', async ({ page }) => {
    const field = await openPicker(page);
    await field.click();
    await field.fill('');
    await field.pressSequentially('01102026:15102026');
    await page.evaluate(() => {
        window.picker.setStartDate(moment('12-10-2026', 'DD-MM-YYYY'));
        window.picker.setEndDate(moment('12-10-2026', 'DD-MM-YYYY'));
    });
    await page.locator('.daterangepicker .applyBtn').click();
    expect(await page.evaluate(() => window.searched)).toEqual(['01-10-2026 : 15-10-2026']);
});
