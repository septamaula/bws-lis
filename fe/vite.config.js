import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { VitePWA } from 'vite-plugin-pwa';
import { fileURLToPath, URL } from 'node:url';

const basePath = process.env.VITE_BASE_PATH || '/';
// Employee area lives under the same SPA build, so the installed PWA
// must open directly on the employee portal route.
const employeePath = `${basePath.replace(/\/?$/, '/')}employee`;

export default defineConfig({
  base: basePath,
  plugins: [
    vue(),
    tailwindcss(),
    VitePWA({
      // The service worker is registered manually ONLY inside the employee
      // area (views/employee/EmployeePortalView.vue), never on admin routes.
      registerType: 'autoUpdate',
      injectRegister: null,
      includeAssets: ['favicon.svg'],
      manifest: {
        name: 'Bank Woori Saudara — LIS',
        short_name: 'BWS LIS',
        description: 'Portal Pembelajaran Pegawai PT Bank Woori Saudara Indonesia 1906 Tbk',
        theme_color: '#002855',
        background_color: '#ffffff',
        display: 'standalone',
        orientation: 'portrait-primary',
        start_url: employeePath,
        scope: basePath,
        icons: [
          {
            src: 'favicon.svg',
            sizes: 'any',
            type: 'image/svg+xml',
            purpose: 'any maskable',
          },
        ],
      },
      workbox: {
        // Banking security policy: cache the static app shell ONLY.
        // Never cache /api data, credentials or learner records.
        globPatterns: ['**/*.{js,css,html,svg,png,ico,woff2}'],
        navigateFallback: `${basePath}index.html`,
        navigateFallbackDenylist: [/^\/api\//, /^\/sanctum\//, /\/api\//],
      },
    }),
  ],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  server: {
    host: '0.0.0.0',
    port: 5173,
    hmr: {
      clientPort: process.env.VITE_HMR_PORT ? Number(process.env.VITE_HMR_PORT) : undefined,
    },
    watch: {
      usePolling: true,
      interval: 100,
    },
    proxy: {
      '/api': {
        target: process.env.VITE_BACKEND_URL || 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
      '/storage': {
        target: process.env.VITE_BACKEND_URL || 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
    },
  },
});
