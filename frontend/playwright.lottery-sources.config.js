import {defineConfig} from '@playwright/test'
import admin from './playwright.admin-security.config.js'
export default defineConfig({...admin,testMatch:'lottery-sources.spec.js',webServer:[
 {command:'node ../tools/verification/lottery-source-fixture.mjs',url:'http://127.0.0.1:8794/health',reuseExistingServer:false},
 {...admin.webServer[0],command:'php ../backend/scripts/browser-server.php admin-lottery-sources'},admin.webServer[1]
]})
