import {defineConfig} from '@playwright/test'
import quick from './playwright.quick.config.js'
export default defineConfig({...quick,testMatch:'combination-entry.spec.js',timeout:120000})
