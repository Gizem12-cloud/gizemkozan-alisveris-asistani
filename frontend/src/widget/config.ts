export type WidgetConfig = {
  apiBase: string;
  storeKey: string;
};

const SCRIPT_PATH = '/api/widget/widget.js';

// Senkron çağrılmalı: B yönteminde document.currentScript sadece script ilk çalışırken dolu.
export function readConfig(): WidgetConfig | null {
  if (import.meta.env.DEV) {
    return readDevConfig();
  }

  const script = findScript();
  if (!script) return null;

  const src = script.getAttribute('src');
  let srcUrl: URL | null = null;
  if (src) {
    try {
      srcUrl = new URL(src, document.baseURI);
    } catch {
      srcUrl = null;
    }
  }

  const apiBase = script.dataset.api ?? srcUrl?.origin;
  const storeKey = script.dataset.store ?? srcUrl?.searchParams.get('store') ?? undefined;

  return apiBase && storeKey ? { apiBase: trimSlash(apiBase), storeKey } : null;
}

// currentScript → B'nin eklediği script (src'si yok, data-store'u var) → A'nın <script src>'si.
function findScript(): HTMLScriptElement | null {
  const current = document.currentScript;
  if (current instanceof HTMLScriptElement) return current;

  return (
    document.querySelector<HTMLScriptElement>('script[data-store]') ??
    document.querySelector<HTMLScriptElement>(`script[src*="${SCRIPT_PATH}"]`)
  );
}

// Geliştirme (widget-dev.html): Vite widget'ı module script'iyle yükler — currentScript null, src'nin origin'i
// Vite'ın kendisi. Ayarlar sayfa adresinden: ?store=st_… (zorunlu), ?api=… (yoksa http://localhost).
// Build'de import.meta.env.DEV false olur, bu dal koddan atılır.
function readDevConfig(): WidgetConfig | null {
  const params = new URLSearchParams(window.location.search);
  const storeKey = params.get('store');
  if (!storeKey) return null;

  return { apiBase: trimSlash(params.get('api') ?? 'http://localhost'), storeKey };
}

function trimSlash(url: string): string {
  return url.replace(/\/+$/, '');
}
