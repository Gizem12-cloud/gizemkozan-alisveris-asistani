import type { PageContext } from '../types';

// T-Soft sayfa bağlamı (06 karar J: T-Soft'a özgü adlar sadece platforms/tsoft/ altında). Biçim: demo mağaza konsol
// kontrolleri (Gizem, 2026-10-06 ve 2026-10-18) ve temanın common.js'i. Sadece backend'in kabul ettiği alanlar okunur.
// CART_CSRF_TOKEN burada hiç okunmaz (sadece sepet adaptöründe, ekleme anında — STATE.md → KURALLAR).

// Değişkenler window'da da var ama adıyla okunur: T-Soft ileride let/const'a geçerse de çalışsın.
declare const PAGE_TYPE: unknown;
declare const PRODUCT_DATA: unknown;
declare const MEMBER_INFO: unknown;
declare const CART_INFO: unknown;
declare const CART_COUNT: unknown;
declare const CART_TOTAL: unknown;
declare const SEP_THO: unknown;
declare const SEP_DEC: unknown;

// Backend sınırları (WidgetChatRequest).
const MAX_PAGE_TYPE = 50;
const MAX_PRODUCT_ID = 64;
const MAX_PRODUCT_NAME = 200;
const MAX_CART_COUNT = 1000;

// Sayfada T-Soft'un sayfa değişkenlerinden biri varsa T-Soft sayfasıdır (bağlam okuyucusunun seçimi, karar J).
export function isTsoftPage(): boolean {
  return [
    () => (typeof PAGE_TYPE === 'undefined' ? undefined : PAGE_TYPE),
    () => (typeof PRODUCT_DATA === 'undefined' ? undefined : PRODUCT_DATA),
    () => (typeof MEMBER_INFO === 'undefined' ? undefined : MEMBER_INFO),
    () => (typeof CART_INFO === 'undefined' ? undefined : CART_INFO),
  ].some((read) => readGlobal(read) !== undefined);
}

// Her mesajda okunur (sayfa değişkenleri güncel kalsın). Biçime uymayan alan atlanır: yanlış bir varsayım
// sohbeti 422 ile kırmasın, en kötü ihtimalle bağlam eksik gitsin.
export function readTsoftPageContext(): PageContext {
  const context: PageContext = {};

  const pageType = readPageType();
  if (pageType !== undefined) context.page_type = pageType;

  const product = pageType === 'product' ? readProduct() : undefined;
  if (product !== undefined) context.product = product;

  const cart = readCart();
  if (cart !== undefined) context.cart = cart;

  const loggedIn = readLoggedIn();
  if (loggedIn !== undefined) context.logged_in = loggedIn;

  return context;
}

// Gözlenen: ürün sayfasında 'product', sepette 'cart'; diğer sayfalar görülmedi — herhangi bir metin.
function readPageType(): string | undefined {
  const value = readGlobal(() => (typeof PAGE_TYPE === 'undefined' ? undefined : PAGE_TYPE));
  if (typeof value !== 'string') return undefined;

  const trimmed = value.trim();
  return trimmed !== '' && trimmed.length <= MAX_PAGE_TYPE ? trimmed : undefined;
}

// Gözlenen: PRODUCT_DATA her sayfada bir liste — ürün sayfasında 1 elemanlı, sepette boş. Sadece ürün
// sayfasında ve tam 1 elemansa "açık ürün" sayılır.
// Eleman: id (string, ör. "774"), name, price (KDV HARİÇ — kullanılmaz), total_price (KDV dahil, müşterinin
// gördüğü), subproduct_id (varyant), category, category_path.
function readProduct(): PageContext['product'] {
  const data = readGlobal(() => (typeof PRODUCT_DATA === 'undefined' ? undefined : PRODUCT_DATA));
  if (!Array.isArray(data) || data.length !== 1 || !isRecord(data[0])) return undefined;

  const item = data[0];
  const id = toId(item.id);
  if (id === undefined) return undefined;

  const product: NonNullable<PageContext['product']> = { id };

  if (typeof item.name === 'string' && item.name.trim() !== '') {
    product.name = item.name.trim().slice(0, MAX_PRODUCT_NAME);
  }

  const price = toPrice(item.total_price);
  if (price !== undefined) product.price = price;

  return product;
}

// Sepet adedi ve tutarı (06 karar B; get-basket çağrılmaz). Tema eklemeden sonra CART_COUNT'a totalQuantity
// (sayı; 99 üstünde "99+", boşaltınca "0"), CART_TOTAL'a totalPrice (Türkçe biçimli metin, ör. "2.397,00")
// yazar; sayfa yüklenirken ikisi ve CART_INFO {COUNT, TOTAL} sayıdır. Adet geçersizse CART_INFO.COUNT; tutar
// sadece CART_TOTAL hiç yoksa CART_INFO.TOTAL'dan (bayat bir değerle eşleşmesin). Tutar 2 haneye yuvarlanır;
// çözülemezse sadece adet gider, adet yoksa sepet hiç gönderilmez.
function readCart(): PageContext['cart'] {
  const info = readGlobal(() => (typeof CART_INFO === 'undefined' ? undefined : CART_INFO));
  const infoRecord = isRecord(info) ? info : {};

  const count =
    toCount(readGlobal(() => (typeof CART_COUNT === 'undefined' ? undefined : CART_COUNT))) ?? toCount(infoRecord.COUNT);
  if (count === undefined) return undefined;

  const rawTotal = readGlobal(() => (typeof CART_TOTAL === 'undefined' ? undefined : CART_TOTAL));
  const total = toTotal(rawTotal !== undefined ? rawTotal : infoRecord.TOTAL);

  return total === undefined ? { count } : { count, total };
}

// Gözlenen: çıkış yapmışken ID 0 (number), giriş yapmışken dolu string. Sadece ID okunur; MEMBER_INFO'nun
// diğer alanları (telefon, e-posta, hash'ler — KVKK) okunmaz, kopyalanmaz, loglanmaz.
// MEMBER_INFO yoksa logged_in gönderilmez ("bilinmiyor" ≠ "giriş yapmamış").
function readLoggedIn(): boolean | undefined {
  const member = readGlobal(() => (typeof MEMBER_INFO === 'undefined' ? undefined : MEMBER_INFO));
  if (!isRecord(member)) return undefined;

  const id = member.ID;
  if (typeof id === 'number') return Number.isFinite(id) && id !== 0;
  if (typeof id === 'string') return id.trim() !== '' && id.trim() !== '0';
  return false;
}

// Değişken let/const ile tanımlanıp henüz değer almamışsa typeof bile hata verir.
function readGlobal(read: () => unknown): unknown {
  try {
    return read();
  } catch {
    return undefined;
  }
}

// Backend string bekliyor; T-Soft sayı verirse String() ile çevrilir (savunma — gözlenen biçim string).
function toId(value: unknown): string | undefined {
  const id = typeof value === 'number' && Number.isFinite(value) ? String(value) : value;
  if (typeof id !== 'string') return undefined;

  const trimmed = id.trim();
  return trimmed !== '' && trimmed.length <= MAX_PRODUCT_ID ? trimmed : undefined;
}

// Sayı ya da "799" / "799.90" biçiminde metin; Türkçe biçimli metin ("1.299,90") tahmin edilmez, atlanır.
function toPrice(value: unknown): number | undefined {
  const price =
    typeof value === 'number' ? value : typeof value === 'string' && /^\d+(\.\d+)?$/.test(value.trim()) ? Number(value) : NaN;

  return Number.isFinite(price) && price >= 0 ? Math.round(price * 100) / 100 : undefined;
}

// Adet: negatif olmayan tam sayı ya da rakam metni ("0"); "99+" ve backend sınırının üstü geçersiz.
function toCount(value: unknown): number | undefined {
  const count = typeof value === 'number' ? value : typeof value === 'string' && /^\d+$/.test(value.trim()) ? Number(value) : NaN;

  return Number.isInteger(count) && count >= 0 && count <= MAX_CART_COUNT ? count : undefined;
}

// Tutar: sayı ya da temanın biçimi — binlik/ondalık ayraçları sayfadan (SEP_THO / SEP_DEC; yoksa temanın
// varsayılanı "." / ","). Biçime tam uymayan metin tahmin edilmez.
function toTotal(value: unknown): number | undefined {
  if (typeof value === 'number') {
    return Number.isFinite(value) && value >= 0 ? Math.round(value * 100) / 100 : undefined;
  }
  if (typeof value !== 'string') return undefined;

  const thousands = separator(() => (typeof SEP_THO === 'undefined' ? undefined : SEP_THO), '.');
  const decimal = separator(() => (typeof SEP_DEC === 'undefined' ? undefined : SEP_DEC), ',');
  const th = escapeRegExp(thousands);
  const dec = escapeRegExp(decimal);
  const text = value.trim();

  if (!new RegExp(`^(\\d{1,3}(${th}\\d{3})+|\\d+)(${dec}\\d+)?$`).test(text)) return undefined;

  const total = Number(text.split(thousands).join('').replace(decimal, '.'));
  return Number.isFinite(total) ? Math.round(total * 100) / 100 : undefined;
}

function separator(read: () => unknown, fallback: string): string {
  const value = readGlobal(read);
  return typeof value === 'string' && value.length === 1 && !/\d/.test(value) ? value : fallback;
}

function escapeRegExp(text: string): string {
  return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}
