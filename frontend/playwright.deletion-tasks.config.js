import {defineConfig} from '@playwright/test'
import deletion from './playwright.issue-deletion.config.js'
export default defineConfig({...deletion,testMatch:['deletion-tasks.spec.js','deletion-tasks-visual.spec.js']})
