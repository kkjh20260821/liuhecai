import { defineConfig } from '@playwright/test'
import quick from './playwright.quick.config.js'

export default defineConfig({ ...quick, testMatch: 'workbench.spec.js', timeout: 45000 })
