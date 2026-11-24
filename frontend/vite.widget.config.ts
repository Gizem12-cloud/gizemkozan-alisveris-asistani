import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// Mağaza sayfasına gömülen widget: tek dosyalık IIFE. Laravel GET /api/widget/widget.js ile sunar
// (Tur 0 kararı; dosya yolu backend'de services.widget.script_path).
export default defineConfig({
  plugins: [react()],
  // frontend/public/ widget klasörüne kopyalanmasın.
  publicDir: false,
  // Kütüphane modunda Vite bunu değiştirmiyor; değişmezse React tarayıcıda "process is not defined" verir.
  define: {
    'process.env.NODE_ENV': JSON.stringify('production'),
  },
  build: {
    // Sadece bu alt klasör: emptyOutDir içini boşaltır.
    outDir: '../backend/storage/app/widget',
    emptyOutDir: true,
    lib: {
      entry: 'src/widget/main.tsx',
      name: 'TsoftChat',
      formats: ['iife'],
      fileName: () => 'widget.js',
    },
  },
})
