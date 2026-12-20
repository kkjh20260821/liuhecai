// Read-only source/local visual comparison. Credentials come only from the environment.
const fs = require('fs');
const path = require('path');
const { chromium } = require('../../frontend/node_modules/playwright');
const root = path.resolve(__dirname, '../..');
const out = path.join(root, 'docs/verification/help-visual-2026-11-27');
async function login(page, origin, prefix) {
  const access = process.env[`${prefix}_ACCESS`];
  const email = process.env[`${prefix}_EMAIL`];
  const password = process.env[`${prefix}_PASSWORD`];
  if (!access || !email || !password) throw Error(`Missing ${prefix} login environment`);
  await page.goto(`${origin}/login`, { waitUntil: 'domcontentloaded' });
  await page.getByRole('textbox', { name: 'access', exact: true }).fill(access);
  await page.getByRole('button', { name: '下一步', exact: true }).click();
  await page.locator('input[type=password]').waitFor();
  await page.locator('input[type=email],input[autocomplete=email],input').first().fill(email);
  await page.locator('input[type=password]').fill(password);
  await page.getByRole('button').filter({ hasText: /登录|进入/ }).first().click();
  await page.waitForURL(url => url.pathname === '/');
}
(async () => {
  fs.mkdirSync(out, { recursive: true });
  const browser = await chromium.launch({ executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', headless: true });
  const results = [];
  try {
    for (const [name, origin, prefix] of [['source', 'https://www.dafuhao.co', 'SOURCE'], ['local', 'http://127.0.0.1:5180', 'LOCAL']]) {
      const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
      const page = await context.newPage();
      await login(page, origin, prefix);
      const blocked = [], errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/api/**', async route => {
        const request = route.request();
        if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
          blocked.push({ method: request.method(), path: new URL(request.url()).pathname });
          return route.abort('blockedbyclient');
        }
        if (name === 'local' && request.method() === 'GET') {
          const url = new URL(request.url());
          if (url.pathname === '/api/feedback' || url.pathname === '/api/feedback/overview') {
            const response = await route.fetch();
            const payload = await response.json();
            if (url.pathname.endsWith('/overview')) {
              payload.data.archived = 0;
              payload.data.unread = 0;
              payload.data.counts = { open: 0, processing: 0, confirm: 0, closed: 0, adminClosed: 0 };
            } else {
              payload.data.items = [];
              payload.data.total = 0;
            }
            return route.fulfill({ response, json: payload });
          }
        }
        return route.continue();
      });
      for (const [size, viewport] of [['desktop', { width: 1440, height: 900 }], ['mobile', { width: 390, height: 844 }]]) {
        await page.setViewportSize(viewport);
        for (const route of ['/tutorials', '/download', '/feedback', '/subscription', '/devices', '/rewards']) {
          const response = await page.goto(origin + route, { waitUntil: 'domcontentloaded' });
          await page.locator('h1,h2,h3').first().waitFor();
          await page.waitForTimeout(600);
          let streamState = null;
          if (route === '/feedback') {
            await page.waitForFunction(() => !document.querySelector('.fc-list-empty h3')?.textContent.includes('正在读取'), null, { timeout: 10000 });
            await page.waitForTimeout(300);
            try { await page.locator('.fc-hero-actions small').getByText('实时更新').waitFor({ timeout: 5000 }); } catch {}
            streamState = await page.locator('.fc-hero-actions small').innerText().catch(() => null);
          }
          await page.evaluate(() => document.fonts.ready);
          const file = `${name}-${route.slice(1)}-${size}.png`;
          await page.screenshot({ path: path.join(out, file), fullPage: true, animations: 'disabled' });
          results.push({ name, route, viewport, status: response.status(), file, streamState, visualFixture: name === 'local' && route === '/feedback' ? 'empty feedback GET projection for source empty-state comparison; no writes' : null, text: await page.locator('body').innerText(), geometry: await page.locator('h1,h2,h3').evaluateAll(nodes => nodes.map(n => { const r=n.getBoundingClientRect(); return { text:n.innerText, x:r.x, y:r.y, width:r.width, height:r.height }; })) });
        }
      }
      results.push({ name, blocked, errors });
      await context.close();
    }
    fs.writeFileSync(path.join(out, 'observations.json'), JSON.stringify({ capturedAt: new Date().toISOString(), scope: 'Read-only account/help page screenshots; non-read API calls blocked after login', results }, null, 2));
    console.log(JSON.stringify({ directory: out, screenshots: results.filter(r => r.file).length, errors: results.flatMap(r => r.errors || []) }));
  } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exit(1); });
