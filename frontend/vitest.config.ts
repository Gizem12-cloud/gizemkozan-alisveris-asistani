import { defineConfig } from 'vitest/config'

// Frontend testleri (widget mantığı, adaptörler ve sipariş akışı bileşenleri): npm test. Tarayıcıyı happy-dom
// taklit eder (window, sessionStorage, FormData). .tsx testleri React bileşenlerini react-dom ile çizer (2026-10-21,
// akış testleri — Gizem onayı). Vite 8'in dönüştürücüsü JSX'i kendiliğinden (otomatik çalışma zamanı) çevirir.
export default defineConfig({
  test: {
    environment: 'happy-dom',
    include: ['tests/**/*.test.ts', 'tests/**/*.test.tsx'],
  },
})
