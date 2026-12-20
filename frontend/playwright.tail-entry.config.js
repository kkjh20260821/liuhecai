import {defineConfig} from '@playwright/test'
import quick from './playwright.quick.config.js'
export default defineConfig({...quick,testMatch:'tail-entry.spec.js',timeout:60000})
