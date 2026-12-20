import {defineConfig} from '@playwright/test'
import quick from './playwright.quick.config.js'

export default defineConfig({...quick,testMatch:'manual-context.spec.js',timeout:45000})
