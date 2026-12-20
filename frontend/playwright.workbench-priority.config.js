import {defineConfig} from '@playwright/test'
import quick from './playwright.quick.config.js'
export default defineConfig({...quick,testMatch:'workbench-priority.spec.js',timeout:60000})
