import {defineConfig} from '@playwright/test'
import dashboard from './playwright.dashboard.config.js'
export default defineConfig({...dashboard,testMatch:'dashboard-entitlement-change.spec.js'})
