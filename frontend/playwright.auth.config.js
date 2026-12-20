import { defineConfig } from '@playwright/test'
export default defineConfig({
  testDir: './tests/browser', testMatch: 'auth-entry.spec.js', workers: 1, timeout: 45000,
  use: { baseURL: 'http://127.0.0.1:5174', headless: true, channel: process.env.PLAYWRIGHT_CHANNEL || 'msedge', viewport: { width: 1280, height: 720 }, timezoneId: 'Asia/Shanghai', locale: 'zh-CN', trace: 'retain-on-failure' },
  webServer: [
    { command: 'php ../backend/scripts/browser-server.php accounts', url: 'http://127.0.0.1:8789/health', reuseExistingServer: false },
    { command: 'npm run dev -- --host 127.0.0.1 --port 5174 --strictPort', url: 'http://127.0.0.1:5174', reuseExistingServer: false, env: { DFH_API_TARGET: 'http://127.0.0.1:8789' } }
  ]
})
