import {defineConfig} from '@playwright/test'
import workbench from './playwright.workbench.config.js'
export default defineConfig({...workbench,testMatch:'workbench-scheduler.spec.js'})
