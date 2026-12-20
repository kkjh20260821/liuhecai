import {defineConfig} from '@playwright/test'
import deletion from './playwright.issue-deletion.config.js'
export default defineConfig({...deletion,testMatch:'catalog-deletion.spec.js'})
