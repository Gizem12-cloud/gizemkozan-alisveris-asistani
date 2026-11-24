import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// https://vite.dev/config/
export default defineConfig({
  plugins: [react()],
  // Port hep 5173; doluysa başka porta geçmek yerine hata versin.
  server: {
    port: 5173,
    strictPort: true,
  },
})
