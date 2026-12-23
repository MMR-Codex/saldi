// 20261223 CL/MMR SST-1079 Created: after Fakturer in «Ret abonnementsordrer» (debitor/ret_genfakt.php) with a summary of what failed,
//                 the mails and prints of the invoiced orders (debitor/formularprint.php) are only opened when the summary is closed.
//                 Saldi's own message box (javascript/saldi-dialog.js) does not stop the page as the browser's alert() does, so the
//                 hand-off went on to formularprint.php while the summary was still open (Codex round 3).
// Self-contained: the hand-off script is read from ret_genfakt.php ($overlevering, with __MSG__ and __URL__ as the page fills
// them in) and run on a stub page with the real saldi-dialog.js. Every request is answered by page.route, so it needs neither
// the docker stack nor the seeded login, and it runs with the rest of e2e/ in CI. RetGenfaktInvoiceRunTest checks that the
// page prints exactly this script, for a run that ends normally and for one levering() stops.
import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const repo = fileURLToPath(new URL('..', import.meta.url));
const source = readFileSync(repo + 'debitor/ret_genfakt.php', 'utf8');
const match = source.match(/\$overlevering='([^']*)';/);
const dialogJs = readFileSync(repo + 'javascript/saldi-dialog.js', 'utf8');

const ORIGIN = 'http://saldi.test';
const PAGE_URL = `${ORIGIN}/debitor/ret_genfakt.php?returside=ordreliste.php`;

// What PHP's json_encode() prints by default: non-ASCII as \uXXXX and / as \/.
const phpJson = s => JSON.stringify(s).replace(/[\u007f-￿]/g, c => '\\u' + c.charCodeAt(0).toString(16).padStart(4, '0')).replace(/\//g, '\\/');
// htmlspecialchars($js, ENT_QUOTES)
const attr = s => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

function handOffTag(message, ids) {
    const url = `formularprint.php?id=-1&returside=ordreliste.php&ordre_antal=${ids.length}&skriv=${ids.join(',')}&formular=4`;
    const js = match[1].split('__MSG__').join(phpJson(message)).split('__URL__').join(phpJson(url));
    return `<BODY onLoad="javascript:${attr(js)}">\n`;
}

// The page as Fakturer leaves it: the head from includes/online.php (with or without the message box), the rows the run
// printed, and the hand-off. When levering() stops the page, the shutdown handler prints the output levering() left
// (its alert and redirect taken out) and then the hand-off, after the page's other output.
function runPage({ message, ids, withDialog = true, stopped = false }) {
    const head = withDialog
        ? `<script>window.SALDI_DIALOG_CFG = {"t":{"ok":"OK","cancel":"Annullér"},"hidden":[],"csrf":"","prefUrl":""};</script>\n<script src="/javascript/saldi-dialog.js?v=5"></script>\n`
        : '';
    const rows = stopped
        ? '<tr><td>doktype-faktura_dokid-7.xml overført til ftp.test.invalid</td></tr>\n<table><tr><td>Levering</td></tr>\n'
        : '<tr><td>doktype-faktura_dokid-8.xml overført til ftp.test.invalid</td></tr>\n';
    return `<!doctype html><html><head><meta charset="UTF-8"><title>Ret abonnementsordrer</title>\n${head}</head>\n<body>\n<table>${rows}</table>\n${handOffTag(message, ids)}`;
}

async function open(page, options, prints = []) {
    await page.route(`${ORIGIN}/**`, route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/javascript/saldi-dialog.js') return route.fulfill({ contentType: 'application/javascript', body: dialogJs });
        if (url.pathname === '/debitor/ret_genfakt.php') return route.fulfill({ contentType: 'text/html; charset=UTF-8', body: runPage(options) });
        if (url.pathname === '/debitor/formularprint.php') {
            prints.push(url.search);
            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>formularprint</title><p>PRINT</p>' });
        }
        return route.fulfill({ status: 404, body: '' });
    });
    await page.goto(PAGE_URL);
    return prints;
}

function expectPrint(search, ids) {
    const q = new URLSearchParams(search);
    expect(q.get('id')).toBe('-1');
    expect(q.get('formular')).toBe('4');
    expect(q.get('skriv')).toBe(ids.join(','));
    expect(Number(q.get('ordre_antal'))).toBe(ids.length);
}

const cases = [
    {
        name: 'a run that ends normally',
        message: 'Afsendelsen til ebConnect af disse fakturaer kunne ikke bekræftes. De er faktureret og bogført.\nOrdre 2, faktura 12 (doktype-faktura_dokid-2.xml)\n\nDisse ordrer er ikke faktureret:\nOrdre 3: Manglende vare til procenttillæg',
        ids: [1, 4],
        stopped: false,
    },
    {
        name: 'a run levering() stops',
        message: 'Disse ordrer er ikke faktureret:\nOrdre 2: Vare tilhører ikke nogen varegruppe. Ordrerne efter den i listen er heller ikke faktureret',
        ids: [1],
        stopped: true,
    },
];

test.describe('Ret abonnementsordrer: the summary after Fakturer', () => {
    test('ret_genfakt.php has the hand-off script', () => {
        expect(match, 'debitor/ret_genfakt.php has $overlevering').not.toBeNull();
        expect(match[1]).toContain('__MSG__');
        expect(match[1]).toContain('__URL__');
    });

    for (const c of cases) {
        test(`${c.name}: Saldi's message box shows the summary, and the print opens only after OK`, async ({ page }) => {
            const prints = await open(page, c);
            const box = page.locator('#sdlg-root');
            await expect(box).toBeVisible();
            await expect(box.locator('.sdlg-msg')).toHaveText(c.message);
            // The box does not stop the page: give a hand-off that does not wait time to happen.
            await page.waitForTimeout(1500);
            expect(prints, 'no print request while the summary is open').toEqual([]);
            expect(page.url()).toBe(PAGE_URL);

            await box.locator('.sdlg-primary').click();
            await page.waitForURL(/\/debitor\/formularprint\.php\?/);
            await expect(page.locator('p')).toHaveText('PRINT');
            expect(prints).toHaveLength(1);
            expectPrint(prints[0], c.ids);
            // Nothing is left over for the next page (saldi-dialog.js shows an open message again there).
            expect(await page.evaluate(() => sessionStorage.getItem('saldi_dialog_carry'))).toBeNull();
        });

        test(`${c.name}: without Saldi's message box the browser's alert() shows it, and the print opens after it`, async ({ page }) => {
            const seen = [];
            const prints = [];
            page.on('dialog', async dialog => {
                seen.push({ type: dialog.type(), message: dialog.message(), printsBefore: prints.length });
                await dialog.accept();
            });
            await open(page, { ...c, withDialog: false }, prints);
            await page.waitForURL(/\/debitor\/formularprint\.php\?/);
            expect(seen).toEqual([{ type: 'alert', message: c.message, printsBefore: 0 }]);
            expect(prints).toHaveLength(1);
            expectPrint(prints[0], c.ids);
        });
    }
});
