import {defineConfig} from '@playwright/test'
import admin from './playwright.admin-security.config.js'
export default defineConfig({...admin,testMatch:'lottery-manual.spec.js',webServer:[{...admin.webServer[0],command:'php ../backend/scripts/browser-server.php admin-lottery-manual'},admin.webServer[1]]})
