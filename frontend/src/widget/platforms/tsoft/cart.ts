import { productImage } from '../../cardMedia';
import type { AddToCartInput, AddToCartResult, CartAdapter, CartChangeResult, CartContents, CartLine } from '../../cart/types';
import { markOrderSessionStale } from './orderSession';
import { syncThemeCart } from './themeCart';

// T-Soft sepet adaptörü (06): sepete ekleme mağazanın kendi ucuna, aynı origin'den ve müşterinin çerezleriyle
// (tarayıcı ekler) gider — backend T-Soft'a sepet için hiç bağlanmaz (ana kural). Biçim temanın common.js →
// addToCart() fonksiyonundan ve demo mağazadaki cevaptan (KARARLAR.md → Adım 7 → 06).
// CART_CSRF_TOKEN sadece burada, ekleme anında okunur; saklanmaz, loglanmaz, bizim backend'e gitmez (KURALLAR).

declare const CART_CSRF_TOKEN: unknown;
declare const PAGE_LINK: unknown;
declare const LANGUAGE: unknown;
declare const getEndpoint: unknown;

const NOT_ADDED = 'Ürün sepete eklenemedi, birazdan tekrar dener misin?';
const ADDED = 'Ürün sepete eklendi.';
const CART_LOCKED = 'Ödeme adımında bekleyen bir işlem var.';

// Temanın başarı saydığı durumlar (1 eklendi, 3 eklendi + pencere, 4 eklendi + bildirim).
const SUCCESS_STATUSES = [1, 3, 4];

export function createTsoftCart(): CartAdapter {
  return {
    available: () => csrfToken() !== null,

    async add(input: AddToCartInput): Promise<AddToCartResult> {
      const token = csrfToken();
      if (token === null) return { ok: false, message: NOT_ADDED };

      // Temanın gönderdiği alanlar; varyantsız üründe tema da variantId=0 gönderir.
      const form = new FormData();
      form.append('productId', input.productId);
      form.append('variantId', input.variantId ?? '0');
      form.append('quantity', String(input.quantity));
      form.append('relatedProductId', '');
      form.append('csrfToken', token);

      let body: unknown;
      try {
        const res = await fetch(addToCartUrl(), {
          method: 'POST',
          body: form,
          credentials: 'same-origin',
          headers: { 'Accept-Language': language() },
        });
        // Content-Type'a güvenilmez (T-Soft JSON'u "text/html" başlığıyla da dönebiliyor): gövde JSON olarak denenir.
        body = JSON.parse(await res.text());
      } catch {
        // Ağ hatası ya da JSON olmayan cevap (bakım sayfası vb.). Ayrıntı loglanmaz (cevapta müşteri verisi olabilir).
        return { ok: false, message: NOT_ADDED };
      }

      const result = toResult(body);
      // G7: başarılı eklemede sitenin sepet göstergeleri (sayaç toResult'ta) — mini sepet, sepet sayfası.
      if (result.ok) await syncAfterChange(body, false);
      return result;
    },

    async getBasket() {
      const loaded = await loadCart();
      return loaded === null || loaded === 'locked' ? null : { count: sumQuantities(loaded.rows), total: loaded.total };
    },

    cartUrl: () => pageLink('CART'),

    // Tur 8 (karar N): satırlar cart/load'dan; paket satırları temanın kişiselleştirme formundan ayırt edilir.
    async getContents(): Promise<CartContents | null> {
      const loaded = await loadCart();
      // Ödeme adımında kilitli sepet (/order açıldıktan sonra cart/load EOC0001 döner — 2026-11-24 demo): satırlar
      // ödeme sayfasının kendi özetinden (order-v5/get-summary → PRODUCTS), sadece bilgi.
      if (loaded === 'locked') return loadLockedContents();
      if (loaded === null) return null;

      const lines = await markPackages(loaded.rows);
      return { lines, count: sumQuantities(loaded.rows), total: loaded.total };
    },

    async setQuantity(productId, variantId, quantity) {
      return changeLine(productId, variantId, (row) => updateItemUrl(row.cartId, quantity));
    },

    async removeLine(productId, variantId) {
      return changeLine(productId, variantId, (row) => deleteUrl(row.cartId));
    },

    // Karar 6 "Geri al": eklenen adet düşülür; satırda başka adet kalmıyorsa satır silinir (ürün önceden sepette
    // varsa satır kalır).
    async undoAdd(input) {
      return changeLine(input.productId, input.variantId, (row) => {
        const remaining = row.line.quantity - input.quantity;
        return remaining > 0 ? updateItemUrl(row.cartId, remaining) : deleteUrl(row.cartId);
      });
    },
  };
}

// --- Tur 8: sepet satırları (KARARLAR.md → Adım 7 → 06 → N) ---
// Uçlar demo mağazada gözlendi (tema v4): GET cart/load, update-item/{CART_ID}/{adet}, delete/{CART_ID}; csrfToken
// taşımazlar. CART_ID 0'dan başlar ve satırlar silinince kayar: her işlemden önce taze load okunur.

const NOT_CHANGED = 'Sepet güncellenemedi, birazdan tekrar dener misin?';
const CART_LOCKED_CHANGE = 'Sepet ödeme adımında; değişikliği sitenin sepet sayfasından yapabilirsin.';
const LINE_GONE = 'Bu ürün artık sepette görünmüyor.';

type LoadedRow = { cartId: number; personalizationId: number; line: CartLine };

async function loadCart(): Promise<{ rows: LoadedRow[]; total: number | null } | 'locked' | null> {
  const body = await getJson(`/srv/service/cart/load?language=${encodeURIComponent(language())}`);
  if (isRecord(body) && body.statusCode === 'EOC0001') return 'locked';
  if (!isRecord(body) || !Array.isArray(body.PRODUCTS)) return null;

  return { rows: body.PRODUCTS.flatMap(parseRow), total: money(body.PRICE_GENERAL) };
}

// Kilitli sepet: ödeme sayfasının özeti (_order.js → getSummary: PRODUCTS, TYPE == 'product'; AMOUNTS.TOTAL). Ürün
// satırının alan adları JS'te okunmuyor (şablonda): sepet satırıyla aynı adlar önce, bilinen başka adlar sonra denenir.
async function loadLockedContents(): Promise<CartContents | null> {
  const body = await getJson(`/srv/service/order-v5/get-summary/?language=${encodeURIComponent(language())}`);
  if (!isRecord(body) || !Array.isArray(body.PRODUCTS)) return null;

  const lines = body.PRODUCTS.flatMap((row): CartLine[] => {
    if (!isRecord(row) || (row.TYPE !== undefined && row.TYPE !== 'product')) return [];
    const id = row.ID ?? row.PRODUCT_ID;
    const productId = typeof id === 'string' || typeof id === 'number' ? String(id) : '';
    const quantity = Number(row.COUNT ?? row.QUANTITY ?? row.AMOUNT);
    if (productId === '' || !Number.isFinite(quantity) || quantity <= 0) return [];
    const text = (...keys: string[]) => keys.map((key) => row[key]).find((value): value is string => typeof value === 'string' && value.trim() !== '') ?? '';
    const variant = Number(row.VARIANT_ID ?? row.SUBPRODUCT_ID);
    const image = isRecord(row.IMAGE) ? row.IMAGE.SMALL : row.IMAGE;

    return [{
      productId,
      variantId: Number.isInteger(variant) && variant > 0 ? String(variant) : null,
      title: text('TITLE', 'NAME', 'PRODUCT_NAME'),
      variantName: text('VARIANT_NAME', 'SUBPRODUCT_NAME'),
      quantity,
      lineTotal: money(row.PRICE_TOTAL ?? row.TOTAL_PRICE ?? row.TOTAL),
      imageUrl: productImage(typeof image === 'string' ? image : null),
      url: null,
      min: 1,
      max: null,
      step: 1,
      role: 'item',
    }];
  });
  const amounts = isRecord(body.AMOUNTS) ? body.AMOUNTS : {};

  return { lines, count: lines.reduce((sum, line) => sum + line.quantity, 0), total: money(amounts.TOTAL), locked: true };
}

function parseRow(row: unknown): LoadedRow[] {
  if (!isRecord(row)) return [];

  const cartId = row.CART_ID;
  const productId = typeof row.ID === 'string' || typeof row.ID === 'number' ? String(row.ID) : '';
  const quantity = Number(row.COUNT);
  if (typeof cartId !== 'number' || !Number.isInteger(cartId) || cartId < 0 || productId === '' || !Number.isFinite(quantity)) {
    return [];
  }

  const variant = Number(row.VARIANT_ID);
  const max = Number(row.MAX_ORDER_COUNT);
  const image = isRecord(row.IMAGE) ? row.IMAGE.SMALL : null;

  return [
    {
      cartId,
      personalizationId: Number(row.PERSONALIZATION_ID) || 0,
      line: {
        productId,
        // Varyantsız satırda VARIANT_ID 0.
        variantId: Number.isInteger(variant) && variant > 0 ? String(variant) : null,
        title: typeof row.TITLE === 'string' ? row.TITLE : '',
        variantName: typeof row.VARIANT_NAME === 'string' ? row.VARIANT_NAME : '',
        quantity,
        lineTotal: money(row.PRICE_TOTAL),
        imageUrl: productImage(image),
        url: typeof row.URL === 'string' && row.URL.trim() !== '' ? sameOriginPath(`/${row.URL.trim().replace(/^\/+/, '')}`) : null,
        min: Math.max(1, parseInt(String(row.MIN_ORDER_COUNT ?? '1'), 10) || 1),
        max: Number.isFinite(max) && max > 0 ? max : null,
        step: Math.max(1, Number(row.STOCK_INCREMENT) || 1),
        role: 'item',
      },
    },
  ];
}

// Paket satırları (karar N): PERSONALIZATION_ID dolu satırın formu temanın kendi okuma ucundan okunur; form tipi
// "package" ise o satır paket, ondan sonra gelen ve kimliği paket seçeneklerinde olan satırlar paketin parçası.
// Form okunamazsa satır yine paket sayılır (butonsuz) — güvenli taraf.
async function markPackages(rows: LoadedRow[]): Promise<CartLine[]> {
  const lines = rows.map((row) => ({ ...row.line }));

  for (let index = 0; index < rows.length; index++) {
    const row = rows[index];
    if (row.personalizationId <= 0) continue;

    const form = await getJson(`/srv/service/personalization/get/${row.personalizationId}/${row.cartId}/${encodeURIComponent(row.line.productId)}`);
    const parts = packageParts(form);

    if (parts === null) {
      // Form okundu ve paket değil (ör. kişiselleştirme metni): normal satır.
      if (isRecord(form)) continue;
      lines[index].role = 'package';
      continue;
    }

    lines[index].role = 'package';
    for (let next = index + 1; next < rows.length; next++) {
      if (lines[next].role === 'item' && parts.has(rows[next].line.productId)) {
        lines[next].role = 'package-part';
      }
    }
  }

  return lines;
}

// Formda "package" tipli alan varsa seçenek ürün kimlikleri; yoksa null.
function packageParts(form: unknown): Set<string> | null {
  if (!isRecord(form) || !Array.isArray(form.data)) return null;

  for (const field of form.data) {
    if (isRecord(field) && field.tip === 'package' && Array.isArray(field.secenekler)) {
      return new Set(
        field.secenekler.flatMap((option) =>
          isRecord(option) && (typeof option.product_id === 'number' || typeof option.product_id === 'string')
            ? [String(option.product_id)]
            : [],
        ),
      );
    }
  }

  return null;
}

async function changeLine(productId: string, variantId: string | null, urlFor: (row: LoadedRow) => string): Promise<CartChangeResult> {
  const loaded = await loadCart();
  if (loaded === 'locked') return { ok: false, message: CART_LOCKED_CHANGE };
  if (loaded === null) return { ok: false, message: NOT_CHANGED };

  const row = loaded.rows.find((candidate) => candidate.line.productId === productId && candidate.line.variantId === variantId);
  if (row === undefined) return { ok: false, message: LINE_GONE };

  const body = await getJson(urlFor(row));
  if (!isRecord(body)) return { ok: false, message: NOT_CHANGED };

  if (Number(body.status) === 1) {
    await syncAfterChange(body, true);
    return { ok: true };
  }

  const statusText = typeof body.statusText === 'string' && body.statusText.trim() !== '' ? body.statusText.trim() : null;
  return { ok: false, message: statusText ?? NOT_CHANGED };
}

function updateItemUrl(cartId: number, quantity: number): string {
  return `/srv/service/cart/update-item/${cartId}/${quantity}?language=${encodeURIComponent(language())}`;
}

function deleteUrl(cartId: number): string {
  return `/srv/service/cart/delete/${cartId}?language=${encodeURIComponent(language())}`;
}

// Mağazanın kendi ucuna, müşterinin çerezleriyle GET; gövde Content-Type'a bakılmadan JSON olarak denenir.
// Ağ hatası ya da JSON olmayan cevap: null (ayrıntı loglanmaz, cevapta müşteri verisi olabilir).
async function getJson(url: string): Promise<unknown> {
  try {
    // no-store: sepet her soruda mağazadan taze okunur (tarayıcı önbelleğindeki eski cart/load cevabı kullanılmaz).
    const res = await fetch(url, { method: 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'Accept-Language': language() } });
    return JSON.parse(await res.text());
  } catch {
    return null;
  }
}

function sumQuantities(rows: LoadedRow[]): number {
  return rows.reduce((sum, row) => sum + row.line.quantity, 0);
}

// load'daki tutarlar küsuratlı sayı (798.999999996): 2 haneye yuvarlanır.
function money(value: unknown): number | null {
  const number = typeof value === 'number' ? value : typeof value === 'string' ? Number(value) : NaN;
  return Number.isFinite(number) ? Math.round(number * 100) / 100 : null;
}

function toResult(body: unknown): AddToCartResult {
  if (!isRecord(body)) return { ok: false, message: NOT_ADDED };

  const statusText = typeof body.statusText === 'string' && body.statusText.trim() !== '' ? body.statusText.trim() : null;

  // Ödeme adımında kilitli sepet: tema sipariş sayfasına yönlendiriyor; biz bağlantı veriyoruz.
  if (body.statusCode === 'EOC0001') {
    const orderUrl = pageLink('ORDER');
    const message = statusText ?? CART_LOCKED;
    return orderUrl !== null ? { ok: false, message, url: orderUrl } : { ok: false, message };
  }

  if (SUCCESS_STATUSES.includes(Number(body.status))) {
    updateThemeCounter(body);
    return { ok: true, message: statusText ?? ADDED };
  }

  // Eklenmedi (0 hata, -1 varyant seçilmeli, 2 yönlendirme, -2 adres/mağaza seçimi): T-Soft'un mesajı ve
  // varsa mağazanın kendi sayfasına bağlantı (karar K; personalization_error gibi alanlara dayanılmaz).
  const url = sameOriginPath(body.url);
  const message = statusText ?? NOT_ADDED;
  return url !== null ? { ok: false, message, url } : { ok: false, message };
}

// G7: başarılı değişiklikten sonra temanın göstergeleri (themeCart.ts). Cevapta toplamlar yoksa (cevap biçimi değişirse)
// sayaç taze cart/load'dan hesaplanır; sayaç eklemede toResult'ta zaten güncellendi (counter false).
async function syncAfterChange(body: unknown, counter: boolean): Promise<void> {
  // H2 (2026-12-15): sepet değişti — mağazanın sipariş süreci bayat; sipariş kartı adresi bağlamadan önce tazeler.
  markOrderSessionStale();
  if (!counter) {
    syncThemeCart(null);
    return;
  }
  if (isRecord(body) && 'totalQuantity' in body && 'totalPrice' in body) {
    syncThemeCart({ count: body.totalQuantity, total: body.totalPrice });
    return;
  }
  const loaded = await loadCart();
  syncThemeCart(loaded !== null && loaded !== 'locked' ? { count: sumQuantities(loaded.rows), total: loaded.total ?? 0 } : null);
}

// Temanın başarılı eklemeden sonra yaptığının aynısı (karar C): CART_COUNT = totalQuantity, CART_TOTAL = totalPrice
// (Türkçe biçimli metin; tema gösterirken kendisi çevirir), components.cartCountPrice(). Cart.setStorage ve
// callbacks.cart.add çağrılmaz. Alan yoksa eski değer korunur.
function updateThemeCounter(body: Record<string, unknown>): void {
  const page = globalThis as Record<string, unknown>;

  if ('totalQuantity' in body) page.CART_COUNT = body.totalQuantity;
  if ('totalPrice' in body) page.CART_TOTAL = body.totalPrice;

  try {
    const components = page.components;
    if (isRecord(components) && typeof components.cartCountPrice === 'function') {
      components.cartCountPrice();
    }
  } catch {
    // Temanın sayacı güncellenemezse ürün yine sepettedir; kartta "Sepete git" bağlantısı kalır.
  }
}

function csrfToken(): string | null {
  const token = readGlobal(() => (typeof CART_CSRF_TOKEN === 'undefined' ? undefined : CART_CSRF_TOKEN));
  return typeof token === 'string' && token.trim() !== '' ? token : null;
}

// Temanın kendi adres üreticisi (dil ve alt klasör önekini o biliyor); yoksa ya da beklenmeyen bir şey dönerse
// demo mağazada gözlenen sabit yol. Sadece aynı mağaza içindeki yollar kabul edilir.
function addToCartUrl(): string {
  const fromTheme = readGlobal(() => (typeof getEndpoint === 'function' ? getEndpoint('ADD_TO_CART') : undefined));

  if (typeof fromTheme === 'string' && fromTheme.startsWith('/') && !fromTheme.startsWith('//')) {
    return fromTheme;
  }

  return `/srv/service/cart/add-to-cart/?language=${encodeURIComponent(language())}`;
}

function language(): string {
  const value = readGlobal(() => (typeof LANGUAGE === 'undefined' ? undefined : LANGUAGE));
  return typeof value === 'string' && /^[a-z]{2}(-[A-Za-z]{2})?$/.test(value) ? value : 'tr';
}

// PAGE_LINK.CART ("sepet") → "/sepet". Başka bir siteye işaret eden değer kullanılmaz.
function pageLink(key: string): string | null {
  const links = readGlobal(() => (typeof PAGE_LINK === 'undefined' ? undefined : PAGE_LINK));
  const value = isRecord(links) ? links[key] : undefined;
  if (typeof value !== 'string' || value.trim() === '') return null;

  return sameOriginPath(`/${value.trim().replace(/^\/+/, '')}`);
}

// Cevaptaki adres ("ornek-urun-9", "/sepet" ya da tam adres) sadece bu mağazanın kendisiyse yol olarak döner.
function sameOriginPath(value: unknown): string | null {
  if (typeof value !== 'string' || value.trim() === '' || value.trim().startsWith('//')) return null;

  try {
    const origin = window.location.origin;
    const url = new URL(value.trim(), `${origin}/`);
    return url.origin === origin ? `${url.pathname}${url.search}${url.hash}` : null;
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
