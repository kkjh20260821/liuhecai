import { defineConfig } from '@playwright/test'
import dashboard from './playwright.dashboard.config.js'

export default defineConfig({
  ...dashboard,
  testMatch: 'dashboard-window.spec.js',
  webServer: dashboard.webServer.map(server => ({
    ...server,
    command: server.command.replace('browser-server.php dashboard', 'browser-server.php dashboard-window'),
  })),
})
