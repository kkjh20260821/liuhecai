const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch({ executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', headless: true, args: ['--no-sandbox'] });
  const page = await browser.newPage({ viewport: { width: 1280, height: 720 } });
  await page.goto('http://127.0.0.1:5180/wechat-bind', { waitUntil: 'networkidle' });
  await page.screenshot({ path: 'docs/verification/local-wechat-bind-invalid-2026-11-27.png' });
  console.log(await page.locator('body').innerText());
  await browser.close();
})().catch(error => { console.error(error); process.exit(1); });
