import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
const apiTarget = process.env.DFH_API_TARGET || 'http://127.0.0.1:8787'
export default defineConfig({
  plugins: [vue()],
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
})
