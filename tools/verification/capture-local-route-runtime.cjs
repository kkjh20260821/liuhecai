const fs = require('fs');
const path = require('path');
const { createRequire } = require('node:module');
const requireFrontend = createRequire(path.resolve(__dirname, '../../frontend/package.json'));
const { chromium } = requireFrontend('playwright');

const root = path.resolve(__dirname, '..', '..');
const source = JSON.parse(fs.readFileSync(path.join(root, 'docs/evidence/live-route-runtime-2026-11-27.json'), 'utf8'));
const routes = source.routes.map(row => row.requestedPath);

function schema(value, depth = 0) {
  if (value === null) return { type: 'null' };
  if (Array.isArray(value)) return { type: 'array', length: value.length, item: depth < 2 && value.length ? schema(value[0], depth + 1) : null };
  if (typeof value !== 'object') return { type: typeof value };
  const keys = Object.keys(value).sort();
  return { type: 'object', keys: keys.slice(0, 80).map(key => ({ key, value: depth < 2 ? schema(value[key], depth + 1) : { type: typeof value[key] } })), truncated: keys.length > 80 };
}

(async () => {
  const browser = await chromium.launch({ executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', headless: true, args: ['--no-sandbox'] });
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const pageErrors = [];
  const blockedMutations = [];
  page.on('pageerror', error => pageErrors.push(`PAGEERROR ${error.message}`));
  await page.goto('http://127.0.0.1:5180/login', { waitUntil: 'networkidle', timeout: 30000 });
  await page.getByRole('textbox', { name: 'access' }).fill(process.env.LOCAL_ACCESS);
  await page.getByRole('button', { name: '下一步' }).click();
  await page.waitForTimeout(300);
  await page.locator('input[type=email],input[autocomplete=email],input').first().fill(process.env.LOCAL_EMAIL);
  await page.locator('input[type=password]').fill(process.env.LOCAL_PASSWORD);
  await page.getByRole('button').filter({ hasText: /登录|进入/ }).first().click();
  await page.waitForTimeout(700);
  if (!(await page.locator('body').innerText()).includes('数据中心')) throw new Error('Local demo login did not reach the home page');
  await page.route('**/api/**', async route => {
    const request = route.request();
    if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
      blockedMutations.push({ method: request.method(), path: new URL(request.url()).pathname });
      await route.abort('blockedbyclient');
      return;
    }
    await route.continue();
  });

  const rows = [];
  for (const requestedPath of routes) {
    const responses = [];
    const onResponse = response => {
      const url = new URL(response.url());
      if (url.pathname.startsWith('/api/')) responses.push({ response, method: response.request().method(), path: url.pathname, status: response.status() });
    };
    page.on('response', onResponse);
    let navigationStatus = null;
    let navigationError = null;
    try {
      const response = await page.goto(`http://127.0.0.1:5180${requestedPath}`, { waitUntil: 'domcontentloaded', timeout: 30000 });
      navigationStatus = response?.status() ?? null;
      await page.waitForTimeout(2000);
    } catch (error) { navigationError = error.message; }
    const apiResponses = [];
    for (const item of responses.slice(-40)) {
      const contentType = item.response.headers()['content-type'] || '';
      let responseSchema = null;
      if (contentType.toLowerCase().includes('json')) {
        try { responseSchema = schema(await item.response.json()); } catch { responseSchema = { type: 'unreadable-json' }; }
      }
      apiResponses.push({ method: item.method, path: item.path, status: item.status, contentType, schema: responseSchema });
    }
    rows.push({ requestedPath, finalPath: new URL(page.url()).pathname + new URL(page.url()).search, navigationStatus, navigationError, title: await page.title(), navState: await page.locator('header nav a').evaluateAll(nodes => nodes.map(node => ({ text: node.innerText.trim(), className: node.className, href: node.getAttribute('href') }))), headings: await page.locator('h1,h2,h3').evaluateAll(nodes => [...new Set(nodes.map(node => node.innerText.replace(/\s+/g, ' ').trim()).filter(Boolean))].slice(0, 12)), apiResponses });
    page.off('response', onResponse);
  }
  const output = { capturedAt: new Date().toISOString(), source: 'http://127.0.0.1:5180', routeCount: rows.length, routes: rows, pageErrors, blockedMutations };
  fs.writeFileSync(path.join(root, 'docs/evidence/local-route-runtime-2026-11-27.json'), JSON.stringify(output, null, 2));
  const sourceApi = new Map(source.routes.flatMap(row => row.apiResponses).map(item => [`${item.method} ${item.path}`, item]));
  const localApi = new Map(rows.flatMap(row => row.apiResponses).map(item => [`${item.method} ${item.path}`, item]));
  const sourceOnly = [...sourceApi].filter(([key]) => !localApi.has(key)).map(([key, item]) => ({ endpoint: key, status: item.status, contentType: item.contentType, schema: item.schema })).sort((a, b) => a.endpoint.localeCompare(b.endpoint));
  const localOnly = [...localApi].filter(([key]) => !sourceApi.has(key)).map(([key, item]) => ({ endpoint: key, status: item.status, contentType: item.contentType, schema: item.schema })).sort((a, b) => a.endpoint.localeCompare(b.endpoint));
  const schemaDifferences = [...sourceApi.keys()].filter(key => sourceApi.has(key) && localApi.has(key) && sourceApi.get(key).schema && localApi.get(key).schema && JSON.stringify(sourceApi.get(key).schema) !== JSON.stringify(localApi.get(key).schema)).map(endpoint => ({ endpoint, sourceSchema: sourceApi.get(endpoint).schema, localSchema: localApi.get(endpoint).schema })).sort((a, b) => a.endpoint.localeCompare(b.endpoint));
  const diff = { capturedAt: new Date().toISOString(), sourceEvidence: 'docs/evidence/live-route-runtime-2026-11-27.json', localEvidence: 'docs/evidence/local-route-runtime-2026-11-27.json', scope: 'Observed route-load API traffic only; bodies and credentials excluded.', sourceOnly, localOnly, schemaDifferences };
  fs.writeFileSync(path.join(root, 'docs/evidence/live-local-api-diff-2026-11-27.json'), JSON.stringify(diff, null, 2));
  console.log(JSON.stringify({ routeCount: rows.length, pageErrors: pageErrors.length, blockedMutations: blockedMutations.length, sourceOnly: sourceOnly.length, localOnly: localOnly.length, schemaDifferences: schemaDifferences.length }, null, 2));
  await browser.close();
})().catch(error => { console.error(error); process.exit(1); });
