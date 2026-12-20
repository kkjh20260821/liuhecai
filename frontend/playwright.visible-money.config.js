import {defineConfig} from '@playwright/test'
import receipt from './playwright.order-receipt.config.js'
export default defineConfig({...receipt,testMatch:'visible-money.spec.js'})
