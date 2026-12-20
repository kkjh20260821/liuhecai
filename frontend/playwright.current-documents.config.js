import {defineConfig} from '@playwright/test'
import admin from './playwright.admin-security.config.js'
export default defineConfig({...admin,testMatch:'current-documents.spec.js',webServer:[{...admin.webServer[0],command:'php ../backend/scripts/browser-server.php current-documents'},admin.webServer[1]]})
