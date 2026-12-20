import {defineConfig} from '@playwright/test'
import security from './playwright.admin-security.config.js'
export default defineConfig({...security,testMatch:'admin-resources.spec.js'})
