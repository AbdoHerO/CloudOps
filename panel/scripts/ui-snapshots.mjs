// Screenshots of every panel page for visual review, in light, dark and phone sizes, with a check
// for script errors and horizontal overflow. Uses an installed Chrome or Edge (no browser download).
//
//   1. npm run build
//   2. CLOUDOPS_UI_SNAPSHOTS=/tmp/ui-html php vendor/bin/pest --filter=UiSnapshot   (renders the pages)
//   3. node scripts/ui-snapshots.mjs /tmp/ui-html /tmp/ui-shots [page ...]
import { createServer } from 'node:http';
import { readFile, readdir, mkdir } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { extname, join, normalize } from 'node:path';
import { chromium } from 'playwright-core';

const [htmlDir, out, ...only] = process.argv.slice(2);
if (!htmlDir || !out) {
    console.error('usage: node scripts/ui-snapshots.mjs <rendered-html-dir> <screenshot-dir> [page ...]');
    process.exit(2);
}
const types = { '.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.svg': 'image/svg+xml' };
const roots = { '/build/': 'public/build/', '/html/': `${htmlDir}/` };
const CSP = readFileSync('app/Http/Middleware/SecurityHeaders.php', 'utf8').match(/CSP = "([^"]+)"/)[1];
const server = createServer(async (req, res) => {
    const path = normalize(decodeURIComponent(new URL(req.url, 'http://x').pathname)).replaceAll('\\', '/');
    const prefix = Object.keys(roots).find((p) => path.startsWith(p));
    try {
        if (!prefix || path.includes('..')) throw new Error('not found');
        const body = await readFile(roots[prefix] + path.slice(prefix.length));
        const headers = { 'content-type': types[extname(path)] || 'application/octet-stream' };
        // Pages get the panel's own Content-Security-Policy, so anything it would block shows
        // up here as an error (an inline style injected by a library, for example).
        if (extname(path) === '.html') headers['content-security-policy'] = CSP;
        res.writeHead(200, headers);
        res.end(body);
    } catch {
        res.writeHead(404);
        res.end();
    }
});
// The pages were rendered with APP_URL http://localhost:8000.
await new Promise((resolve) => server.listen(8000, '127.0.0.1', resolve));
await mkdir(out, { recursive: true });

const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL || (process.platform === 'win32' ? 'msedge' : 'chrome') });
const names = only.length ? only : (await readdir(htmlDir)).filter((f) => f.endsWith('.html')).map((f) => f.slice(0, -5));
const variants = [
    { suffix: '', viewport: { width: 1440, height: 900 }, colorScheme: 'light' },
    { suffix: '-mobile', viewport: { width: 390, height: 844 }, colorScheme: 'light', isMobile: true, deviceScaleFactor: 2 },
    { suffix: '-dark', viewport: { width: 1440, height: 900 }, colorScheme: 'dark' },
];
const problems = [];
for (const v of variants) {
    const context = await browser.newContext({ viewport: v.viewport, colorScheme: v.colorScheme, isMobile: v.isMobile, deviceScaleFactor: v.deviceScaleFactor || 1 });
    await context.route('**/favicon.ico', (route) => route.fulfill({ status: 204 }));
    for (const name of names) {
        const page = await context.newPage();
        page.on('pageerror', (e) => problems.push(`${name}${v.suffix}: ${e.message}`));
        page.on('console', (m) => m.type() === 'error' && problems.push(`${name}${v.suffix}: console: ${m.text()}`));
        await page.goto(`http://localhost:8000/html/${name}.html`, { waitUntil: 'networkidle' });
        await page.evaluate(() => document.fonts.ready);
        if (await page.evaluate((width) => document.documentElement.scrollWidth > width + 1, v.viewport.width)) {
            problems.push(`${name}${v.suffix}: horizontal overflow`);
        }
        await page.screenshot({ path: join(out, `${name}${v.suffix}.png`), fullPage: true });
        // Every dialog of the page opens centred and entirely on screen.
        const misplaced = await page.evaluate(() => [...document.querySelectorAll('dialog')].flatMap((d) => {
            d.showModal();
            const r = d.getBoundingClientRect();
            d.close();
            const centred = Math.abs(r.left + r.width / 2 - window.innerWidth / 2) < 2 && r.top >= 0 && r.bottom <= window.innerHeight;
            return centred ? [] : [d.id || d.className];
        }));
        misplaced.forEach((id) => problems.push(`${name}${v.suffix}: dialog ${id} is not centred on screen`));
        await page.close();
    }
    await context.close();
}
await browser.close();
server.close();
console.log(problems.length ? problems.join('\n') : `${names.length} page(s) x ${variants.length}: no script error, no horizontal overflow`);
process.exitCode = problems.length ? 1 : 0;
