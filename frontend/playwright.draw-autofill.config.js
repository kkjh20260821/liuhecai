import {defineConfig} from '@playwright/test'
import manual from './playwright.lottery-manual.config.js'
export default defineConfig({...manual,testMatch:'draw-autofill.spec.js'})
