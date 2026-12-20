import {defineConfig} from '@playwright/test'
import exportsConfig from './playwright.exports.config.js'
export default defineConfig({...exportsConfig,testMatch:'history-statistics.spec.js',webServer:[
 {...exportsConfig.webServer[0],command:'php ../backend/scripts/browser-server.php history-statistics'},exportsConfig.webServer[1]
]})
