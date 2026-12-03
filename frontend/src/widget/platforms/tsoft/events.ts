import type { Consent, EventInput } from '../../events/collector';

// Sprint Bölüm 3 — T-Soft mağaza sayfasından alışveriş olayları (06 karar J: T-Soft'a özgü adlar sadece
// platforms/tsoft/ altında). Kaynak: demo mağazanın herkese açık sayfaları ve T-Soft'un kendi analitik betiğinin
// (tsa) kullandığı yollar (Claude, 2026-11-22, sadece okuma):
//   - Sayfa tipi PAGE_TYPE: 'home', 'category', 'product', 'search', 'cart', 'other'…
//   - Ürün sayfası: PRODUCT_DATA[0] {id, code, category_id, total_sale_price, …}.
//   - Kategori sayfası: CATEGORY_DATA {id, name, path, code}.
//   - Arama: #search-word kutusunun değeri (yoksa adresteki ?q=).
//   - Sepet: window.callbacks.cart.add / delete — tema her başarılı eklemede/silmede çağırır (temanın butonu,
//     sepet sayfası, hızlı ekleme); cevapta addedProduct {code, id?, change, quantity, price}.
//   - Sipariş: window.callbacks.order.approve(orderData) — {transaction, products[{code, identifier, quantity}]}.
//     Sadece ürün kimliği ve adet alınır; sipariş no, tutar, adres, kişi bilgisi alınmaz. (Gerçek siparişle
//     doğrulanmadı: demo mağazada sipariş verilmez.)
//   - İzin: window.TSOFT_CONSENT (T-Soft çerez bandı) — allows('analytics'). Yoksa toplama yok (varsayılan).

declare const PAGE_TYPE: unknown;
declare const PRODUCT_DATA: unknown;
declare const CATEGORY_DATA: unknown;

// Toplama için gereken çerez izni kategorisi (KARARLAR.md → açık soru: analytics mi, marketing mi).
export const REQUIRED_CONSENT = 'analytics';

type ConsentApi = { allows?: (category: string) => unknown; whenAllowed?: (category: string, cb: () => void) => void };
type CallbackLists = { cart?: { add?: unknown; delete?: unknown }; order?: { approve?: unknown } };

const ORDER_SEEN_PREFIX = 'tsoftchat:order:';

// T-Soft'un izin nesnesi yoksa null: çağıran hiç toplamaz.
export function tsoftConsent(): Consent | null {
  const api = readWindow<ConsentApi>('TSOFT_CONSENT');
  if (!api || typeof api.allows !== 'function') return null;

  return {
    granted: () => {
      try {
        return api.allows?.(REQUIRED_CONSENT) === true;
      } catch {
        return false;
      }
    },
    onGrant: (callback) => {
      try {
        api.whenAllowed?.(REQUIRED_CONSENT, callback);
      } catch {
        // İzin değişimini dinleyemezsek bu sayfada toplanmaz.
      }
    },
  };
}

// Sayfanın kendi olayı (sayfa başına bir tane).
export function tsoftPageEvent(): EventInput | null {
  const pageType = readGlobal(() => (typeof PAGE_TYPE === 'undefined' ? undefined : PAGE_TYPE));
  if (typeof pageType !== 'string' || pageType.trim() === '') return null;
  const page = pageType.trim().slice(0, 50);

  if (page === 'product') {
    const data = readGlobal(() => (typeof PRODUCT_DATA === 'undefined' ? undefined : PRODUCT_DATA));
    const item = Array.isArray(data) && data.length === 1 && isRecord(data[0]) ? data[0] : null;
    if (item) {
      return compact({
        type: 'product_view',
        page_type: page,
        product_id: toId(item.id),
        product_code: toId(item.code),
        category_id: toId(item.category_id),
        price: toNumber(item.total_sale_price ?? item.total_price),
      });
    }
  }

  if (page === 'category') {
    const category = readGlobal(() => (typeof CATEGORY_DATA === 'undefined' ? undefined : CATEGORY_DATA));
    if (isRecord(category) && toId(category.id)) {
      return { type: 'category_view', page_type: page, category_id: toId(category.id) };
    }
  }

  if (page === 'search') {
    const query = searchWord();
    if (query) return { type: 'search', page_type: page, query };
  }

  return { type: 'page_view', page_type: page };
}

// Temanın sepet ve sipariş kancalarına bağlanır. Kancalar her başarılı işlemde çağrılır; hata olursa mağazanın
// akışı bozulmasın diye her şey try/catch içinde.
export function watchTsoftCart(track: (event: EventInput) => void): void {
  const callbacks = readWindow<CallbackLists>('callbacks');
  if (!callbacks) return;

  const addList = callbacks.cart?.add;
  if (Array.isArray(addList)) {
    addList.push((response: unknown) => {
      try {
        for (const item of Array.isArray(response) ? response : [response]) {
          if (!isRecord(item) || (typeof item.status === 'number' && item.status < 1)) continue;
          track({ type: 'add_to_cart', ...resolveProduct(item) });
        }
      } catch {
        // Olay kaybolur, mağaza etkilenmez.
      }
    });
  }

  const deleteList = callbacks.cart?.delete;
  if (Array.isArray(deleteList)) {
    deleteList.push((response: unknown) => {
      try {
        const item = Array.isArray(response) ? response[0] : response;
        track({ type: 'remove_from_cart', ...(isRecord(item) ? resolveProduct(item) : {}) });
      } catch {
        // Olay kaybolur, mağaza etkilenmez.
      }
    });
  }

  const approveList = callbacks.order?.approve;
  if (Array.isArray(approveList)) {
    approveList.push((order: unknown) => {
      try {
        if (!isRecord(order) || !order.transaction || alreadySeen(String(order.transaction))) return;
        const products = Array.isArray(order.products) ? order.products : [];
        for (const product of products) {
          if (!isRecord(product)) continue;
          track(
            compact({
              type: 'order_complete',
              product_id: toId(product.product_id ?? product.productId ?? product.identifier),
              product_code: toId(product.code),
              quantity: toQuantity(product.quantity),
            }),
          );
        }
      } catch {
        // Olay kaybolur, mağaza etkilenmez.
      }
    });
  }
}

// Gün işi G7b: sohbetten verilen siparişte (tsoftPlaceOrder) sipariş öncesi sepetin her satırı için order_complete —
// temanın onay kancası bu yolda çalışmaz. Aynı sipariş numarası iki kez sayılmaz (onay sayfası açılırsa kanca da aynı
// özeti görür). Numara bilinmiyorsa (onay verisi okunamadı) yine bir kez gönderilir.
export function trackChatOrder(
  transaction: string | null,
  lines: { productId: string; variantId: string | null; quantity: number }[],
  track: (event: EventInput) => void,
): void {
  try {
    if (lines.length === 0 || (transaction !== null && alreadySeen(transaction))) return;
    for (const line of lines) {
      track(compact({ type: 'order_complete', product_id: toId(line.productId), variant_id: toId(line.variantId), quantity: toQuantity(line.quantity) }));
    }
  } catch {
    // Olay kaybolur, sipariş etkilenmez.
  }
}

// Sepet cevabındaki ürün: addedProduct (kod, varsa id, eklenen adet) ya da productId; kod sayfadaki PRODUCT_DATA'dan
// ürün kimliğine çevrilir (ürün sayfası ve kategori listesi kodu ve id'yi birlikte verir).
function resolveProduct(item: Record<string, unknown>): Omit<EventInput, 'type'> {
  const added = isRecord(item.addedProduct) ? item.addedProduct : null;
  const code = toId(added?.code ?? added?.sku);
  const listed = code ? pageProducts().find((p) => toId(p.code) === code) : undefined;
  const id = toId(added?.id ?? added?.product_id ?? added?.productId ?? item.productId ?? listed?.id);
  const change = toQuantity(added?.change);

  return compact({
    product_id: id,
    product_code: code,
    variant_id: toId(added?.variant_id ?? added?.subproduct_id ?? item.variantId),
    quantity: change ?? toQuantity(added?.quantity ?? item.quantity),
    price: toNumber(added?.price),
  });
}

function pageProducts(): Record<string, unknown>[] {
  const data = readGlobal(() => (typeof PRODUCT_DATA === 'undefined' ? undefined : PRODUCT_DATA));
  return Array.isArray(data) ? data.filter(isRecord) : [];
}

function searchWord(): string | undefined {
  const input = document.getElementById('search-word');
  const fromInput = input instanceof HTMLInputElement ? input.value : '';
  const value = (fromInput || urlQuery()).trim();

  return value === '' ? undefined : value;
}

function urlQuery(): string {
  try {
    return new URLSearchParams(window.location.search).get('q') ?? '';
  } catch {
    return '';
  }
}

// Aynı siparişin onay kancası iki kez çalışırsa (sayfa yenileme) bir kez sayılır. sessionStorage'a sipariş numarasının
// kendisi değil özeti yazılır (bağımsız inceleme, 2026-11-22): aynı sayfadaki başka betikler depoyu okuyabilir.
function alreadySeen(transaction: string): boolean {
  try {
    const key = ORDER_SEEN_PREFIX + orderDigest(transaction);
    if (window.sessionStorage.getItem(key)) return true;
    window.sessionStorage.setItem(key, '1');
  } catch {
    // Depolama kapalı: tekrar sayılabilir.
  }
  return false;
}

// Sipariş numarasının özeti: FNV-1a 64 bit (senkron — kanca içinde beklemeden tekrar denetimi; crypto.subtle asenkron
// ve sadece güvenli bağlamda). Amaç numarayı düz yazmamak; numara tahmin edilebilir (sıralı) olduğu için hiçbir özet
// geri çevrilmeye karşı tam koruma sağlamaz — depoya düşen değer yalnızca "bu sipariş sayıldı" işaretidir.
export function orderDigest(transaction: string): string {
  const prime = BigInt('0x100000001b3');
  const mask = BigInt('0xffffffffffffffff');
  let hash = BigInt('0xcbf29ce484222325');

  for (const byte of new TextEncoder().encode(`tsoftchat-order:${transaction}`)) {
    hash ^= BigInt(byte);
    hash = (hash * prime) & mask;
  }

  return hash.toString(16).padStart(16, '0');
}

function compact(event: EventInput): EventInput;
function compact(event: Omit<EventInput, 'type'>): Omit<EventInput, 'type'>;
function compact(event: Record<string, unknown>): Record<string, unknown> {
  return Object.fromEntries(Object.entries(event).filter(([, value]) => value !== undefined));
}

function toId(value: unknown): string | undefined {
  const id = typeof value === 'number' && Number.isFinite(value) ? String(value) : value;
  if (typeof id !== 'string') return undefined;
  const trimmed = id.trim();

  return trimmed !== '' && trimmed !== '0' && trimmed.length <= 64 ? trimmed : undefined;
}

function toQuantity(value: unknown): number | undefined {
  const n = typeof value === 'number' ? value : typeof value === 'string' ? Number(value) : NaN;
  return Number.isInteger(n) && n >= 1 && n <= 999 ? n : undefined;
}

// Sayı, "799.90" ya da Türkçe biçimli "1.299,90".
function toNumber(value: unknown): number | undefined {
  if (typeof value === 'number') return Number.isFinite(value) && value >= 0 ? value : undefined;
  if (typeof value !== 'string' || value.trim() === '') return undefined;

  let text = value.trim();
  text = text.lastIndexOf(',') > text.lastIndexOf('.') ? text.replace(/\./g, '').replace(',', '.') : text.replace(/,/g, '');
  const n = Number(text);

  return Number.isFinite(n) && n >= 0 ? n : undefined;
}

function readWindow<T>(name: string): T | null {
  try {
    const value = (window as unknown as Record<string, unknown>)[name];
    return typeof value === 'object' && value !== null ? (value as T) : null;
  } catch {
    return null;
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
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}
