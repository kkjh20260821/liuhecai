import { defineConfig } from '@playwright/test'
import quick from './playwright.quick.config.js'
export default defineConfig({ ...quick, testMatch:'order-view-limit.spec.js', timeout:60000,
  webServer:[
    {...quick.webServer[0],command:'php ../backend/scripts/browser-server.php order-view-limit'},quick.webServer[1]
  ]
})
