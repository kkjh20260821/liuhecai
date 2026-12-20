import {defineConfig} from '@playwright/test'
import quick from './playwright.quick.config.js'

export default defineConfig({
  ...quick,
  testMatch: 'http-entry.spec.js', timeout: 90000,
  use: {...quick.use, baseURL: 'http://dfh-http.test:5174',
    launchOptions: {args: ['--host-resolver-rules=MAP dfh-http.test 127.0.0.1', '--proxy-server=direct://', '--proxy-bypass-list=*']}},
  webServer: [
    {...quick.webServer[0], env: {DOMAIN_PLATFORM_HOSTS: 'dfh-http.test,localhost,127.0.0.1', APP_ORIGIN: 'http://dfh-http.test:5174'}},
    {...quick.webServer[1], env: {...quick.webServer[1].env, __VITE_ADDITIONAL_SERVER_ALLOWED_HOSTS: 'dfh-http.test'}}
  ]
})
