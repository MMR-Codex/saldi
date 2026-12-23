// 20261207 CL/MMR SST-1030 A date (range) typed in the order list's date picker + «Søg» searches what the field says.
// 20261208 CL/MMR SST-1030 Year 0 is not a date, as on the server (checkdate()); ISO input + «Søg» (Codex round 2).
// 20261221 CL/MMR SST-1030 The saved preference put back when the picker opens (also late) does not replace a typed range (Codex round 4).
// 20261223 CL/MMR SST-1030 Review: today's date typed + «Søg» searches today, not 'Clear'; text that is not a date (or a range ending before it starts) is submitted as typed, as Enter does.
import { test, expect } from '@playwright/test';
import { fileURLToPath } from 'node:url';

const asset = (path) => fileURLToPath(new URL(`../${path}`, import.meta.url));

/**
 * An isolated page with the order list's picker setup and an active filter (15-03-2026): autoUpdateInput off, ' : ' separator, the 'Clear' range, an
 * apply handler that does what debitor/ordreliste.php does with the dates (without the AJAX and the form submit; window.searched gets what is searched,
 * 'raw:<text>' when the field's text is submitted as typed), and its show handler, which puts the saved preference (window.savedPref) back in the
 * picker when the answer arrives. With window.holdPref set, the answer waits for window.releasePref().
 * The ranges start with 'Clear': [] and 'I dag', as on the page; daterangepicker turns 'Clear' into [today, today].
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
            ranges: { 'Clear': [], 'I dag': [moment(), moment()], 'Dette år': [moment().startOf('year'), moment().endOf('year')] },
            locale: { format: 'DD-MM-YYYY', separator: ' : ', applyLabel: 'Søg', cancelLabel: 'Ryd', customRangeLabel: 'Brugerdefineret' },
        });
        const picker = $(input).data('daterangepicker');
        const typedRange = window.saldiDateRange.followTypedDateRange(input, picker);
        window.searched = [];
        window.savedPref = '15-03-2026';
        window.holdPref = false;
        window.prefAnswers = 0;
        window.picker = picker;
        window.chosenLabels = [];
        $(input).on('apply.daterangepicker', function (ev, picker) {
            const typedSearch = typedRange.applyTyped();
            if (typedSearch === 'clear') {
                picker.chosenLabel = 'Clear';
            } else if (typedSearch === 'raw') {
                window.searched.push('raw:' + input.value);
                return;
            }
            window.chosenLabels.push(picker.chosenLabel);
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

// The browser's clock is fixed to 22-12-2026, so «today» is the same day for the page and the test, also around midnight.
const TODAY = '22-12-2026';
const fixToday = (page) => page.clock.setFixedTime(new Date(2026, 11, 22, 10, 0, 0));

for (const shape of ['ddmmyyyy', 'dd-mm-yyyy', 'ddmmyyyy:ddmmyyyy']) {
    test(`today's date typed as ${shape} + Søg searches today instead of removing the filter`, async ({ page }) => {
        await fixToday(page);
        const [dd, mm, yyyy] = TODAY.split('-');
        const typed = { 'ddmmyyyy': dd + mm + yyyy, 'dd-mm-yyyy': `${dd}-${mm}-${yyyy}`, 'ddmmyyyy:ddmmyyyy': `${dd}${mm}${yyyy}:${dd}${mm}${yyyy}` }[shape];
        const field = await openPicker(page);
        await field.click();
        await field.fill('');
        await field.pressSequentially(typed);
        await page.locator('.daterangepicker .applyBtn').click();
        expect(await page.evaluate(() => window.searched)).toEqual([`${dd}-${mm}-${yyyy}`]);
        expect(await page.evaluate(() => window.chosenLabels)).toEqual(['Brugerdefineret']);
    });
}

test('the «I dag» range and the «Clear» range still work as before, also after typing', async ({ page }) => {
    await fixToday(page);
    const field = await openPicker(page);
    // a click in the range list searches at once, without «Søg»
    await field.click();
    await field.fill('');
    await field.pressSequentially('01012026');
    await page.locator('.daterangepicker .ranges li', { hasText: 'I dag' }).click();
    await field.click();
    await page.locator('.daterangepicker .ranges li', { hasText: 'Clear' }).click();
    expect(await page.evaluate(() => window.searched)).toEqual([TODAY, '']);
});

// Text the picker cannot hold goes to the server as typed, as Enter sends it, so «Søg» and Enter search the same; it was the last part that parsed.
for (const typed of ['0000-01-01', '29022025', '0101202', '01012026:1711', '17112026:01012026', 'abc']) {
    test(`text the picker cannot hold, "${typed}", + Søg is submitted as typed, as Enter does`, async ({ page }) => {
        const field = await openPicker(page);
        await field.click();
        await field.fill('');
        await field.pressSequentially(typed);
        await page.locator('.daterangepicker .applyBtn').click();
        expect(await page.evaluate(() => window.searched)).toEqual(['raw:' + typed]);
        expect(await field.inputValue()).toBe(typed);
    });
}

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
