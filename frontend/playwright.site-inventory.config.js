import { defineConfig } from '@playwright/test'
import quick from './playwright.quick.config.js'

export default defineConfig({
  ...quick,
  testMatch: 'site-inventory.spec.js',
  timeout: 60000,
})
