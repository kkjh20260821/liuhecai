import {defineConfig} from '@playwright/test'
import admin from './playwright.admin-security.config.js'
export default defineConfig({...admin,testMatch:'opening-times.spec.js',webServer:[{...admin.webServer[0],command:'php ../backend/scripts/browser-server.php admin-opening-times'},admin.webServer[1]]})
