import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

// 部署在 5174 的 /s/ 下（nginx alias 到 h5/dist），所以 base 固定 /s/
export default defineConfig({
  base: '/s/',
  plugins: [vue()],
  server: {
    port: 5175,
    proxy: {
      '/api': { target: 'http://114.66.45.215:5174', changeOrigin: true },
    },
  },
  build: {
    target: 'es2018',
    cssTarget: 'chrome80',
    outDir: 'dist',
    emptyOutDir: true,
    sourcemap: false,
  },
});
