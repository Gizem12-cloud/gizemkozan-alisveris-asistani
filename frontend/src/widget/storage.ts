import { parseFlowRef } from './flows/types';
import { isMessageId, newMessageId } from './messageId';
import { maskPersonalData } from './personalData';
import type { CardVariant, CartAddState, CartAddStatus, CartRequest, ProductCard, WidgetMessage } from './types';

// Depolama erişimi her an hata verebilir (çerezler kapalı, gizli mod, iframe) — widget yine çalışmalı.
// Anahtarlar tsoftchat: önekli: mağazanın kendi anahtarlarıyla çakışmasın.

const VISITOR_KEY = 'tsoftchat:visitor_id';
const SESSION_KEY = 'tsoftchat:session';
const MAX_STORED_MESSAGES = 30;

// Backend'in uuid kuralıyla aynı biçim; bozuk değer her istekte 422 almasın.
const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

let visitorId: string | null = null;

// Girişsiz ziyaretçi kimliği: localStorage'da kalıcı (karar 5). Yazılamazsa sayfa ömrü boyunca hafızada.
export function getVisitorId(): string {
  if (visitorId) return visitorId;

  const stored = readLocal(VISITOR_KEY);
  if (stored && UUID_PATTERN.test(stored)) {
    visitorId = stored;
    return stored;
  }

  visitorId = newUuid();
  writeLocal(VISITOR_KEY, visitorId);
  return visitorId;
}

export type StoredSession = {
  conversationId: number | null;
  messages: WidgetMessage[];
  open: boolean;
  // Mağazanın platformu (son cevaptan): geri gelen kartların sepet adaptörü.
  platform: string | null;
  // Sohbet içi son onay bayrağı (son cevaptan; kişisel veri değil). Eski kayıtlarda yok → kapalı.
  inChatOrder?: boolean;
};

const PLATFORM_PATTERN = /^[a-z0-9_-]{1,32}$/;

// Sayfa geçişlerinde sohbet: sessionStorage'da (karar 5 — sekme kapanınca silinir). Tek anahtar: tek yazma,
// yarım kalmış kayıt olmaz. Başka mağazanın anahtarıyla yazılmış kayıt yok sayılır.
export function loadSession(storeKey: string): StoredSession | null {
  try {
    const raw = window.sessionStorage.getItem(SESSION_KEY);
    return raw === null ? null : parseSession(JSON.parse(raw), storeKey);
  } catch {
    // Depolama kapalı ya da kayıt bozuk: sıfırdan başlanır.
    return null;
  }
}

export function saveSession(storeKey: string, session: StoredSession): void {
  // Müşterinin sohbete yazdığı e-posta, telefon, T.C. no, kart no ve kod kayda maskeli yazılır (backend'deki kurallarla
  // aynı — personalData.ts). Ekrandaki mesaj bu sayfada yazıldığı gibi kalır; sayfa değişince maskeli gelir.
  const messages = session.messages
    .filter((m) => !m.error)
    .slice(-MAX_STORED_MESSAGES)
    .map(({ storeAs, ...m }) => (m.role === 'user' ? { ...m, content: storeAs ?? maskPersonalData(m.content) } : m));
  const payload = {
    storeKey,
    conversationId: session.conversationId,
    open: session.open,
    platform: session.platform,
    inChatOrder: session.inChatOrder === true,
    messages,
  };

  if (writeSession(payload)) return;
  // Kota dolu (varyantlı kartlar büyüyebilir): ürün kartları olmadan bir kez daha; o da olmazsa sohbet sadece
  // bu sayfada kalır.
  writeSession({ ...payload, messages: messages.map(({ id, role, content }) => ({ id, role, content })) });
}

export function clearSession(): void {
  try {
    window.sessionStorage.removeItem(SESSION_KEY);
  } catch {
    // Depolama kapalı: silinecek bir şey de yok.
  }
}

function writeSession(payload: object): boolean {
  try {
    window.sessionStorage.setItem(SESSION_KEY, JSON.stringify(payload));
    return true;
  } catch {
    return false;
  }
}

// Kayıt güvenilmez veri: aynı sayfadaki her script sessionStorage'a yazabilir. Alan alan doğrulanır,
// biçimi bozuk mesaj ya da kart atılır.
function parseSession(data: unknown, storeKey: string): StoredSession | null {
  if (!isRecord(data) || data.storeKey !== storeKey) return null;

  const id = data.conversationId;
  const conversationId = typeof id === 'number' && Number.isInteger(id) && id > 0 ? id : null;
  const messages = Array.isArray(data.messages)
    ? data.messages.flatMap(parseMessage).slice(-MAX_STORED_MESSAGES)
    : [];

  const platform = typeof data.platform === 'string' && PLATFORM_PATTERN.test(data.platform) ? data.platform : null;

  return { conversationId, messages, open: data.open === true, platform, inChatOrder: data.inChatOrder === true };
}

// Sprint Bölüm 2: geçmiş ucundan gelen mesajlar da aynı doğrulamadan geçer (sunucu cevabı da güvenilmez sayılır).
export function parseMessages(data: unknown): WidgetMessage[] {
  return Array.isArray(data) ? data.flatMap(parseMessage).slice(-MAX_STORED_MESSAGES) : [];
}

function parseMessage(m: unknown): WidgetMessage[] {
  if (!isRecord(m) || (m.role !== 'user' && m.role !== 'assistant') || typeof m.content !== 'string') {
    return [];
  }

  // Kimliği olmayan (eski) ya da bozuk kimlikli kayda yenisi verilir.
  const message: WidgetMessage = { id: isMessageId(m.id) ? m.id : newMessageId(), role: m.role, content: m.content };

  const products = Array.isArray(m.products) ? m.products.flatMap(parseCard) : [];
  if (products.length > 0) message.products = products;

  const cartRequests = Array.isArray(m.cartRequests) ? m.cartRequests.filter(isCartRequest) : [];
  if (cartRequests.length > 0) message.cartRequests = cartRequests;
  if (m.cartLink === true) message.cartLink = true;
  if (isRecord(m.cartSummary)) {
    const { items, quantity, total } = m.cartSummary;
    if (typeof items === 'number' && Number.isInteger(items) && items >= 0 && typeof quantity === 'number' && Number.isInteger(quantity) && quantity >= 0
      && (total === null || (typeof total === 'number' && Number.isFinite(total)))) {
      message.cartSummary = { items, quantity, total };
    }
  }

  const cartAdd = parseCartAdd(m.cartAdd);
  if (cartAdd) message.cartAdd = cartAdd;

  // Sipariş akışı kartının işareti (tür + adım; kişisel veri yok).
  const flow = parseFlowRef(m.flow);
  if (flow) message.flow = flow;

  // Bağlantı: sadece aynı sitenin yolu ("/uye-siparisleri") ya da sayfa içi (#…); etiket kısa düz yazı.
  if (isRecord(m.link) && typeof m.link.label === 'string' && typeof m.link.url === 'string') {
    const { label, url } = m.link;
    if (label.trim() !== '' && label.length <= 40 && /^(\/(?!\/)|#)[^\s<>"']{0,300}$/.test(url)) message.link = { label, url };
  }

  // Seçenekli sorunun butonları (en çok 8, her biri en çok 80 karakter).
  if (Array.isArray(m.options)) {
    const options = m.options.filter((o): o is string => typeof o === 'string' && o.trim() !== '' && o.length <= 80).slice(0, 8);
    if (options.length > 0) message.options = options;
  }
  if (m.favorites === true) message.favorites = true;

  return [message];
}

const CART_ADD_STATUSES: CartAddStatus[] = ['pending', 'added', 'failed', 'undone', 'unknown'];
let restoredCartAdds = 0;

// Doğrudan eklemenin sonucu (karar 6). Yarıda kalmış ekleme ("pending") geri yüklenince "unknown" olur: widget
// eklemeyi yeniden denemez, sadece "Sepete git" gösterir.
function parseCartAdd(value: unknown): CartAddState | null {
  if (
    !isRecord(value) ||
    typeof value.productId !== 'number' ||
    typeof value.externalId !== 'string' ||
    !(value.variantId === null || typeof value.variantId === 'string') ||
    typeof value.quantity !== 'number' ||
    !CART_ADD_STATUSES.includes(value.status as CartAddStatus)
  ) {
    return null;
  }

  const state: CartAddState = {
    id: typeof value.id === 'string' ? value.id : `restored-${++restoredCartAdds}`,
    productId: value.productId,
    externalId: value.externalId,
    variantId: value.variantId,
    quantity: value.quantity,
    status: value.status === 'pending' ? 'unknown' : (value.status as CartAddStatus),
  };
  if (typeof value.message === 'string') state.message = value.message;
  if (typeof value.url === 'string') state.url = value.url;
  if (typeof value.label === 'string' && value.label.length <= 200) state.label = value.label;

  return state;
}

// Bilinen alanlarla yeni bir kart kurulur (kayıttaki fazladan alanlar taşınmaz). Sepet alanlarından biri bozuksa
// sadece o alan düşer: kart yine görünür, sepet butonu çıkmaz.
function parseCard(p: unknown): ProductCard[] {
  if (
    !isRecord(p) ||
    typeof p.id !== 'number' ||
    typeof p.name !== 'string' ||
    !(p.brand === null || typeof p.brand === 'string') ||
    !(p.color === null || typeof p.color === 'string') ||
    !(p.price === null || typeof p.price === 'number' || typeof p.price === 'string') ||
    typeof p.stock !== 'number' ||
    !(p.stock_quantity_known === undefined || typeof p.stock_quantity_known === 'boolean')
  ) {
    return [];
  }

  const card: ProductCard = { id: p.id, name: p.name, brand: p.brand, color: p.color, price: p.price, stock: p.stock };
  if (p.stock_quantity_known !== undefined) card.stock_quantity_known = p.stock_quantity_known;
  if (typeof p.external_id === 'string') card.external_id = p.external_id;

  // Bir varyant bile bozuksa liste kullanılmaz: eksik liste yanlış stok/kombinasyon gösterebilir.
  if (Array.isArray(p.variants) && p.variants.every(isVariant)) card.variants = p.variants.map(copyVariant);

  if (isRecord(p.preselected) && Object.values(p.preselected).every((v) => typeof v === 'string')) {
    card.preselected = { ...(p.preselected as Record<string, string>) };
  }

  // Tur 5b: tip denetimi burada; bağlantının ve resmin adresi kartta ayrıca denetlenir (cardMedia.ts).
  if (p.image_url === null || typeof p.image_url === 'string') card.image_url = p.image_url;
  if (p.url === null || typeof p.url === 'string') card.url = p.url;
  if (typeof p.requires_product_page === 'boolean') card.requires_product_page = p.requires_product_page;
  if (p.price_requires_login === true) card.price_requires_login = true;
  // G3: indirimli fiyat ve satışa kapalı.
  if (typeof p.discount_price === 'number' || typeof p.discount_price === 'string') card.discount_price = p.discount_price;
  if (p.not_for_sale === true) card.not_for_sale = true;
  // Öneri sebebi (karşılama): kısa metin.
  if (typeof p.reason === 'string' && p.reason.trim() !== '') card.reason = p.reason.trim().slice(0, 60);

  return [card];
}

function isVariant(v: unknown): v is CardVariant {
  return (
    isRecord(v) &&
    typeof v.id === 'string' &&
    Array.isArray(v.options) &&
    v.options.every((o) => isRecord(o) && typeof o.name === 'string' && typeof o.value === 'string') &&
    typeof v.in_stock === 'boolean' &&
    (v.price === null || typeof v.price === 'number' || typeof v.price === 'string')
  );
}

function copyVariant(v: CardVariant): CardVariant {
  return {
    id: v.id,
    options: v.options.map(({ name, value }) => ({ name, value })),
    in_stock: v.in_stock,
    price: v.price,
    ...(typeof v.discount_price === 'number' || typeof v.discount_price === 'string' ? { discount_price: v.discount_price } : {}),
  };
}

function isCartRequest(r: unknown): r is CartRequest {
  return (
    isRecord(r) &&
    typeof r.product_id === 'number' &&
    typeof r.quantity === 'number' &&
    Number.isInteger(r.quantity) &&
    r.quantity >= 1 &&
    r.quantity <= 10
  );
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function readLocal(key: string): string | null {
  try {
    return window.localStorage.getItem(key);
  } catch {
    return null;
  }
}

function writeLocal(key: string, value: string): void {
  try {
    window.localStorage.setItem(key, value);
  } catch {
    // Depolama kapalı: değer sadece hafızada kalır.
  }
}

// crypto.randomUUID sadece güvenli bağlamda (https/localhost) var; yoksa getRandomValues ile v4.
function newUuid(): string {
  if (typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }

  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');

  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}
