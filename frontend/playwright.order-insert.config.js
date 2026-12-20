import {defineConfig} from '@playwright/test'
import orders from './playwright.orders.config.js'
export default defineConfig({...orders,testMatch:'order-insert-dialog.spec.js'})
