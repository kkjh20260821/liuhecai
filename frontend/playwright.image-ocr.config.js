import { defineConfig } from '@playwright/test'
import quick from './playwright.quick.config.js'
export default defineConfig({...quick,testMatch:'image-ocr.spec.js',timeout:60000,
  webServer:[{...quick.webServer[0],command:'php ../backend/scripts/browser-server.php image-ocr'},quick.webServer[1]]
})
