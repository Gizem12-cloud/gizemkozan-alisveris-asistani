import { navigation } from '../../flows/navigation';

// Gün işi G7 (2026-12-01) — TEMAYA ÖZGÜ (v4 "Tailwind Theme", demo mağaza; common.js → Cart.update / Cart.delete ve
// block/cart.js, GET ile okundu; KARARLAR → Gün işi → G7): widget'ın her başarılı sepet değişikliğinden sonra (ekleme,
// çıkarma, adet, geri al, sipariş sonrası boşalma) sitenin sepet göstergeleri temanın kendi sırasıyla güncellenir:
//   1. mini sepet / sepet çekmecesi: SNIPPET_JS.CART_PREVIEW.getCart(), SNIPPET_JS.CART_DRAWER.getCart() (varsa);
//   2. sayaç: CART_COUNT = toplam adet, CART_TOTAL = toplam tutar, components.cartCountPrice();
//   3. sepet sayfasında (PAGE_TYPE 'cart'): temanın sepet uygulamasının yenilemesi BLOCK_JS.CART.load(); yoksa sayfa bir kez
//      yeniden yüklenir (sohbet ve kart oturumdan geri gelir).
// Cart.setStorage ve callbacks.cart.* çağrılmaz (06 karar C).

declare const PAGE_TYPE: unknown;
declare const BLOCK_JS: unknown;
declare const SNIPPET_JS: unknown;

export type ThemeTotals = { count: unknown; total: unknown };

export function syncThemeCart(totals: ThemeTotals | null): void {
  const page = globalThis as Record<string, unknown>;
  const snippets = readGlobal(() => (typeof SNIPPET_JS === 'undefined' ? undefined : SNIPPET_JS));
  for (const name of ['CART_PREVIEW', 'CART_DRAWER']) {
    call(isRecord(snippets) ? snippets[name] : undefined, 'getCart');
  }

  if (totals !== null) {
    if (totals.count !== undefined) page.CART_COUNT = totals.count;
    if (totals.total !== undefined) page.CART_TOTAL = totals.total;
    call(page.components, 'cartCountPrice');
  }

  if (isCartPage()) {
    const blocks = readGlobal(() => (typeof BLOCK_JS === 'undefined' ? undefined : BLOCK_JS));
    if (!call(isRecord(blocks) ? blocks.CART : undefined, 'load')) navigation.reload();
  }
}

export function isCartPage(): boolean {
  const type = readGlobal(() => (typeof PAGE_TYPE === 'undefined' ? undefined : PAGE_TYPE));
  return typeof type === 'string' && type.trim() === 'cart';
}

// Temanın işlevi varsa çağrılır (hata yutulur: gösterge güncellenemese de sepet değişti). true = çağrıldı.
function call(target: unknown, method: string): boolean {
  if (!isRecord(target) || typeof target[method] !== 'function') return false;
  try {
    const result = (target[method] as () => unknown).call(target);
    if (result instanceof Promise) result.catch(() => {});
    return true;
  } catch {
    return true;
  }
}

function readGlobal(read: () => unknown): unknown {
  try {
    return read();
  } catch {
    return undefined;
  }
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null;
}
