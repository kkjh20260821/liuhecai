import {defineConfig} from '@playwright/test'
import receipt from './playwright.order-receipt.config.js'
export default defineConfig({...receipt,testMatch:'workbench-read-failure.spec.js'})
