import {defineConfig} from '@playwright/test'
import rewards from './playwright.rewards.config.js'
export default defineConfig({...rewards,testMatch:'stream-retry.spec.js'})
