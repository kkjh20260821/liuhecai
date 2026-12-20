import {defineConfig} from '@playwright/test'
import orders from './playwright.orders.config.js'
export default defineConfig({...orders,testMatch:'continuous-intake.spec.js',webServer:[
 {...orders.webServer[0],command:'php ../backend/scripts/browser-server.php continuous-intake'},orders.webServer[1]
]})
