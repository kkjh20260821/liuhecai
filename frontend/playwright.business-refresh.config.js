import {defineConfig} from '@playwright/test'
import workbench from './playwright.workbench.config.js'
export default defineConfig({...workbench,testMatch:'business-refresh.spec.js',timeout:60000})
