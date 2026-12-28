import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'
const apiTarget = process.env.DFH_API_TARGET || 'http://127.0.0.1:8787'
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const valid = value => typeof value === 'string' && /^\/[A-Za-z0-9][A-Za-z0-9_-]*$/.test(value) ? value : null
  const adminPath = valid(env.VITE_ADMIN_PATH) || '/dfh-control-75d3957c717019e8'
  const ledgerPath = valid(env.VITE_LEDGER_PATH) || '/dfh-ledger-4f87c2a91b6d'
  return {
    plugins: [vue()],
    define: {
      __ADMIN_PATH__: JSON.stringify(adminPath),
      __LEDGER_PATH__: JSON.stringify(ledgerPath)
    },
    server: { port: 5173, proxy: { '/api': apiTarget, '/health': apiTarget } },
    build: {
      sourcemap: false,
      minify: false,
      rollupOptions: {
        output: {
          manualChunks: (id) => {
            if (id.includes('node_modules')) return 'vendor'
          },
          chunkFileNames: 'chunks/[name].[hash].js',
          entryFileNames: '[name].[hash].js',
        }
      },
      chunkSizeWarningLimit: 500
    }
  }
})
