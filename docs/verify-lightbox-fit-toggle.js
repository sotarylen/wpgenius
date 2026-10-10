/**
 * Lightbox fit-toggle verification.
 *
 * Loads the REAL assets/css/core.css + the REAL lightbox.js and asserts that
 * the toolbar toggle switches the displayed image between viewport-clamped
 * (fit to window) and its intrinsic pixel size (1:1 actual size), and back.
 *
 * A 3000x2000 image in a 900x700 viewport makes the two states unambiguous.
 *
 * Run (puppeteer-core lives in the managed node workspace):
 *   NODE_PATH=/Users/sotary/.workbuddy/binaries/node/workspace/node_modules \
 *     node docs/verify-lightbox-fit-toggle.js
 */
const puppeteer = require('puppeteer-core');
const path = require('path');
const fs = require('fs');
const os = require('os');

const PLUGIN = path.resolve(__dirname, '..');
const OUT = path.join(__dirname, 'verify-lightbox-fit-toggle.result.json');

const IMG_W = 3000;
const IMG_H = 2000;
const VIEW_W = 900;
const VIEW_H = 700;

/** puppeteer-core ships no browser; find a cached Chrome or the system one. */
function findChrome() {
    const root = path.join(os.homedir(), '.cache/puppeteer/chrome');
    if (fs.existsSync(root)) {
        for (const d of fs.readdirSync(root).sort().reverse()) {
            for (const rel of [
                'chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing',
                'chrome-mac-x64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing',
            ]) {
                const p = path.join(root, d, rel);
                if (fs.existsSync(p)) return p;
            }
        }
    }
    return '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
}

function readFirst(candidates, label) {
    for (const c of candidates) if (fs.existsSync(c)) return fs.readFileSync(c, 'utf8');
    throw new Error(label + ' not found in: ' + candidates.join(', '));
}

const css = readFirst([path.join(PLUGIN, 'assets/css/core.css')], 'core.css');
const js = readFirst([path.join(PLUGIN, 'includes/modules/frontend-enhancement/assets/js/lightbox.js')], 'lightbox.js');
const jq = readFirst([
    path.join(PLUGIN, 'node_modules/jquery/dist/jquery.js'),
    '/Users/sotary/.workbuddy/binaries/node/workspace/node_modules/jquery/dist/jquery.js',
], 'jquery.js');

// Explicit width/height on the SVG gives a well-defined intrinsic size.
const imgUri = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(
    `<svg xmlns="http://www.w3.org/2000/svg" width="${IMG_W}" height="${IMG_H}">` +
    `<rect width="${IMG_W}" height="${IMG_H}" fill="#c33c5a"/></svg>`);

const HTML = `<!DOCTYPE html><html><head><meta charset="utf-8"><style>${css}</style>
<style>
/* Harness only: a full-viewport backdrop-filter is pathologically slow under
   software rasterization. It has no effect on the layout being asserted. */
.wpg-lightbox-overlay, .wpg-lightbox-toolbar { backdrop-filter: none !important; -webkit-backdrop-filter: none !important; }
body { margin: 0; }
</style></head><body>
<div id="w2p-post-content"><img id="target" src="${imgUri}" style="width:300px"></div>
<script>
window.wpgLightboxConfig = {
  postId: 1, ajaxUrl: '/', nonce: 'x', canDelete: false, canSetFeatured: true,
  settings: { lightbox_enabled:1, lightbox_zoom_enabled:1, lightbox_show_counter:1,
              lightbox_keyboard_nav:1, lightbox_allow_set_featured:1, lightbox_animation:'fade' },
  i18n: {}
};
window.jQuery = null;
</script></body></html>`;

(async () => {
    const errors = [];
    const browser = await puppeteer.launch({
        executablePath: findChrome(),
        headless: true,
        protocolTimeout: 20000,
        args: ['--no-sandbox', '--disable-gpu'],
    });
    const page = await browser.newPage();
    await page.setViewport({ width: VIEW_W, height: VIEW_H });
    page.on('pageerror', (e) => errors.push(String(e)));

    const htmlPath = '/tmp/wpg-lb-fit-toggle.html';
    fs.writeFileSync(htmlPath, HTML);
    await page.goto('file://' + htmlPath, { waitUntil: 'load' });
    await page.addScriptTag({ content: jq });
    await page.addScriptTag({ content: js });
    await new Promise((r) => setTimeout(r, 700));

    await page.evaluate(() => { window.wpgLightbox.open(0); });
    await new Promise((r) => setTimeout(r, 900));

    const result = { viewport: [VIEW_W, VIEW_H], intrinsic: [IMG_W, IMG_H], steps: [], errors };

    const snap = async (label) => {
        const s = await page.evaluate(() => {
            const img = document.querySelector('.wpg-lightbox-content img');
            const r = img.getBoundingClientRect();
            const btn = document.querySelector('[data-action="fit-toggle"]');
            return {
                actualSize: window.wpgLightbox.actualSize,
                rendered: [Math.round(r.width), Math.round(r.height)],
                intrinsic: [img.naturalWidth, img.naturalHeight],
                imgClass: img.classList.contains('actual-size'),
                wrapClass: document.querySelector('.wpg-lightbox-content').classList.contains('actual-size'),
                btnActive: btn ? btn.classList.contains('active') : null,
                btnTitle: btn ? btn.getAttribute('title') : null,
                overflowsViewport: r.width > window.innerWidth || r.height > window.innerHeight,
            };
        });
        result.steps.push({ label, ...s });
        return s;
    };

    const s1 = await snap('default = fit to window');
    await page.click('[data-action="fit-toggle"]');
    await new Promise((r) => setTimeout(r, 600));
    const s2 = await snap('1st click = 1:1 actual size');
    await page.click('[data-action="fit-toggle"]');
    await new Promise((r) => setTimeout(r, 600));
    const s3 = await snap('2nd click = back to fit');

    // Cmd+F must be swallowed and must reach setAsFeatured while the button
    // exists. Stub the method rather than intercepting XHR (no network here).
    const cmdF = await page.evaluate(() => {
        let calls = 0;
        const lb = window.wpgLightbox;
        const orig = lb.setAsFeatured;
        lb.setAsFeatured = function (...a) { calls++; };
        const ev = new KeyboardEvent('keydown', { key: 'f', metaKey: true, bubbles: true, cancelable: true });
        document.dispatchEvent(ev);
        lb.setAsFeatured = orig;
        return { prevented: ev.defaultPrevented, calls };
    });

    // Alt+F (Windows) must work the same way.
    const altF = await page.evaluate(() => {
        let calls = 0;
        const lb = window.wpgLightbox;
        const orig = lb.setAsFeatured;
        lb.setAsFeatured = function () { calls++; };
        const ev = new KeyboardEvent('keydown', { key: 'f', altKey: true, bubbles: true, cancelable: true });
        document.dispatchEvent(ev);
        lb.setAsFeatured = orig;
        return { prevented: ev.defaultPrevented, calls };
    });

    // With the button gone, the key must pass through to the browser.
    const passthrough = await page.evaluate(() => {
        document.querySelector('[data-action="set-featured"]').remove();
        const ev = new KeyboardEvent('keydown', { key: 'f', metaKey: true, bubbles: true, cancelable: true });
        document.dispatchEvent(ev);
        return ev.defaultPrevented === false;
    });

    const A = [
        ['default state is fit-to-window (clamped below intrinsic)',
            s1.rendered[0] < IMG_W && s1.actualSize === false && !s1.imgClass],
        ['1st click renders at exact intrinsic 1:1 size',
            s2.rendered[0] === s2.intrinsic[0] && s2.rendered[1] === s2.intrinsic[1]],
        ['1:1 image intentionally overflows the viewport', s2.overflowsViewport === true],
        ['actual-size class applied to both image and wrapper', s2.imgClass && s2.wrapClass],
        ['toolbar button shows active state', s2.btnActive === true],
        ['button title flips to "Fit to Window"', /fit/i.test(s2.btnTitle || '')],
        ['2nd click returns to fit-to-window',
            s3.rendered[0] < IMG_W && s3.actualSize === false && !s3.imgClass],
        ['Cmd+F triggers set-as-featured and is preventDefault-ed',
            cmdF.prevented === true && cmdF.calls === 1],
        ['Alt+F (Windows) works the same way',
            altF.prevented === true && altF.calls === 1],
        ['Cmd+F passes through when the action is unavailable', passthrough === true],
        ['no JS errors', errors.length === 0],
    ];

    result.shortcut = { cmdF, altF, passthrough };
    result.assertions = A.map(([name, pass]) => ({ name, pass }));
    result.allPassed = A.every(([, p]) => p);

    fs.writeFileSync(OUT, JSON.stringify(result, null, 2));
    console.log(JSON.stringify(result, null, 2));

    await browser.close();
    process.exit(result.allPassed ? 0 : 1);
})().catch((e) => {
    console.error('FATAL', e);
    process.exit(2);
});
