import { createRoot } from 'react-dom/client';
import { readConfig, type WidgetConfig } from './config';
import ErrorBoundary from './ErrorBoundary';
import { startEvents } from './events';
import { startPlacement } from './placement';
import { startPlatformPage } from './platforms';
import { loadSession } from './storage';
import WidgetChat from './WidgetChat';
import css from './widget.css?inline';

declare global {
  interface Window {
    __tsoftChatLoaded?: boolean;
  }
}

// En üstte ve senkron: B yönteminde document.currentScript sadece script ilk çalışırken dolu.
const config = readConfig();

boot();

function boot() {
  // İzleme kodu sayfada iki kez varsa ikinci kopya hiçbir şey yapmaz.
  if (window.__tsoftChatLoaded) return;
  // Mağaza sayfası bir çerçevenin (iframe) içindeyse widget çizilmez: aynı sekmenin sessionStorage'ını paylaşan ikinci
  // bir widget aynı sohbeti ikinci kez gösterir ve kaydı karşılıklı ezer (ödeme sayfası, 2026-11-23).
  if (inFrame()) return;

  if (!config) {
    console.warn('[tsoftchat] Widget ayarları bulunamadı (data-api / data-store); widget yüklenmedi.');
    return;
  }

  window.__tsoftChatLoaded = true;
  const start = () => {
    try {
      mount(config);
    } catch (err) {
      // Widget çökse bile mağaza sayfası çalışmaya devam etmeli.
      console.warn('[tsoftchat] Widget başlatılamadı.', err);
    }
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start, { once: true });
  } else {
    start();
  }
}

// Başka kökenli üst pencerede erişim hata verebilir: o da çerçeve demektir.
function inFrame(): boolean {
  try {
    return window.self !== window.top;
  } catch {
    return true;
  }
}

function mount(config: WidgetConfig) {
  // Özel etiket: temanın div/section kuralları host'a uymasın.
  const host = document.createElement('tsoft-chat-root');
  // Inline + important: temanın * { position: … !important } gibi kuralları konumu bozmasın.
  host.style.setProperty('position', 'fixed', 'important');
  host.style.setProperty('right', '20px', 'important');
  host.style.setProperty('bottom', '20px', 'important');
  host.style.setProperty('z-index', '2147483000', 'important');

  const shadow = host.attachShadow({ mode: 'open' });
  const style = document.createElement('style');
  style.textContent = css;
  shadow.appendChild(style);

  const container = document.createElement('div');
  container.className = 'tc-root';
  shadow.appendChild(container);

  document.body.appendChild(host);
  // Tur 5b (c): sayfanın altındaki sabit öğelerin (çerez onayı) üstüne binmesin.
  startPlacement(host);
  // Sprint Bölüm 3: alışveriş olayları (izin varsa); widget'ın çizilmesinden bağımsız, hata verse de widget çalışır.
  try {
    startEvents(config);
  } catch (err) {
    console.warn('[tsoftchat] Olay toplayıcı başlatılamadı.', err);
  }
  // Sipariş akışı: ödeme sayfasında widget'ta seçilen ödeme alt seçeneği (platforms/index.ts).
  try {
    startPlatformPage();
  } catch (err) {
    console.warn('[tsoftchat] Sayfa hazırlığı yapılamadı.', err);
  }

  const root = createRoot(container, {
    // React'in kendi console.error'u yerine tek satır uyarı; widget ErrorBoundary'de kapanır.
    onCaughtError: (error) => console.warn('[tsoftchat] Widget hata verdi ve kapatıldı.', error),
  });
  root.render(
    <ErrorBoundary>
      <WidgetChat config={config} initialSession={loadSession(config.storeKey)} />
    </ErrorBoundary>,
  );
}
