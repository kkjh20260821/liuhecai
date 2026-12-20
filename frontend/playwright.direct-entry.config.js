import {defineConfig} from '@playwright/test'
import quick from './playwright.quick.config.js'
export default defineConfig({...quick,testMatch:'direct-entry.spec.js',timeout:90000})
