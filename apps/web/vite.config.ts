/// <reference types="vitest/config" />
import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// The dashboard talks to the Laravel API on the same origin (Sanctum cookie session).
// In development Vite proxies the API paths, so cookies and CSRF behave as in production.
const api = process.env.FATOORA_API_URL ?? 'http://localhost:8000'
const proxied = { target: api, changeOrigin: false }

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    port: 5173,
    proxy: {
      '/app': proxied,
      '/api': proxied,
      '/sanctum': proxied,
    },
  },
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./src/test/setup.ts'],
    css: false,
    // Browser tests run with Playwright (npm run e2e).
    include: ['src/**/*.test.{ts,tsx}'],
  },
})
