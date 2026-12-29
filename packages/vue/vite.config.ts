import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import dts from 'vite-plugin-dts'

export default defineConfig({
  plugins: [
    vue(),
    dts({ tsconfigPath: './tsconfig.json', include: ['src'], insertTypesEntry: true }),
  ],
  build: {
    lib: {
      entry: fileURLToPath(new URL('./src/index.ts', import.meta.url)),
      name: 'VaulterPdfVue',
      fileName: 'vaulter-pdf-vue',
      formats: ['es'],
    },
    cssCodeSplit: false,
    rollupOptions: {
      external: ['vue', '@vaulter/pdf-runtime'],
      output: {
        exports: 'named',
        assetFileNames: (assetInfo) => {
          if (assetInfo.name && assetInfo.name.endsWith('.css')) {
            return 'vaulter-pdf-vue.css'
          }
          return assetInfo.name ?? 'asset.[ext]'
        },
      },
    },
  },
})
