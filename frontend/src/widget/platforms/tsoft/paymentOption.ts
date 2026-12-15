import { isRecord, pageLink, readGlobal } from './common';

// T-Soft: ödeme alt seçeneğinin (ör. kapıda ödemede nakit / kart) mağazanın ödeme sayfasında seçili kalması (Gizem,
// 2026-11-23; 2026-11-24'te genişletildi). Tema (block/_order.js, GET ile okundu) alt seçeneği sunucuya kaydetmiyor:
// ödeme yöntemlerini her açılışta get-payment-types'tan alır, alt seçeneği kendi hafızasında tutar
// (PAYMENT_LIST[].SELECT_OPTION; varsayılan DEFAULT_VALUE == '1') ve sadece müşteri siparişi onaylarken paymentSubId
// olarak gönderir. /order yenilenince (sitenin kendi bağlantısıyla geçince de) seçim varsayılana döner. Bu yüzden:
//   1. Seçim sessionStorage'a yazılır — sadece kimlikler ({payment: '-3', option: '2'}), kişisel veri yok. Widget'ta
//      seçilince ve müşteri ödeme sayfasında alt seçeneği (ya da yöntemi) elle değiştirince güncellenir.
//   2. Ödeme sayfası HER yüklendiğinde ve tema ödeme listesini her yeniden kurduğunda (callbacks.order.payment — kargo
//      değişince de) widget, temanın sipariş uygulamasında (BLOCK_JS._ORDER) aynı yöntemin SELECT_OPTION'ını işaretler.
//      Mağazaya istek atılmaz; müşteri siparişi her zaman kendisi onaylar.

declare const BLOCK_JS: unknown;
declare const callbacks: unknown;
declare const PAGE_TYPE: unknown;

const KEY = 'tsoftchat:payment-option';
// Eski bir seçim (sekme saatlerce açık kaldıysa) sonraki bir siparişte sürpriz yapmasın; her güncellemede yenilenir.
const MAX_AGE_MS = 2 * 60 * 60 * 1000;
const ID_PATTERN = /^-?[A-Za-z0-9_]{1,24}$/;

export type PaymentOptionChoice = { payment: string; option: string };

let started = false;
let watcher: (() => void) | null = null;

export function rememberPaymentOption(choice: PaymentOptionChoice | null): void {
  try {
    if (choice === null) window.sessionStorage.removeItem(KEY);
    else window.sessionStorage.setItem(KEY, JSON.stringify({ payment: choice.payment, option: choice.option, at: Date.now() }));
  } catch {
    // Depolama kapalı: ödeme sayfasında mağazanın varsayılanı kalır.
  }
}

export function pendingPaymentOption(): PaymentOptionChoice | null {
  try {
    const raw = window.sessionStorage.getItem(KEY);
    if (raw === null) return null;
    const data: unknown = JSON.parse(raw);
    if (!isRecord(data) || typeof data.payment !== 'string' || typeof data.option !== 'string') return null;
    if (!ID_PATTERN.test(data.payment) || !ID_PATTERN.test(data.option)) return null;
    if (typeof data.at !== 'number' || Date.now() - data.at > MAX_AGE_MS || data.at > Date.now() + 60_000) return null;
    return { payment: data.payment, option: data.option };
  } catch {
    return null;
  }
}

// Mağazanın ödeme sayfası mı: temanın sipariş bloğu sayfada ya da adres PAGE_LINK.ORDER'ın yolu — ama siparişin başarı
// sayfası (/order/approve, "Siparişiniz Başarıyla Oluşturuldu") DEĞİL (2026-12-15, H3: başarı sayfası da aynı sipariş
// bloğunu taşıyor ve /order altında; widget orayı ödeme sayfası sanıp yeni sipariş kartını açmıyordu).
export function isTsoftOrderPage(orderPath: string | null = pageLink('ORDER')): boolean {
  if (isTsoftOrderSuccessPage(orderPath)) return false;
  try {
    if (document.querySelector('[data-toggle="order-page"]')) return true;
  } catch {
    // Seçici desteklenmiyorsa adrese bakılır.
  }
  if (orderPath === null) return false;
  const path = orderPath.split(/[?#]/)[0].replace(/\/+$/, '');
  const current = window.location.pathname.replace(/\/+$/, '');
  return path !== '' && (current === path || current.startsWith(`${path}/`));
}

// Siparişin başarı sayfası mı. Temanın kendi ayrımı (block/_order.js, GET ile okundu — 2026-12-15):
//   - Sunucu sayfayı gizli alanlarla çizer: #currentPage ('address' | 'payment' | 'approve') ve #orderState
//     ('completed', 'error', 'confirmcustomer'…). Tema mounted'da `currentPage == 'approve' || orderState == 'completed'`
//     ise ödeme adımlarını hiç kurmaz, onay ekranını gösterir (getApprove).
//   - Sipariş aynı sayfada tamamlanınca (sayfa yenilenmeden) getApproveRequest `window.PAGE_TYPE = 'approve'` yapar;
//     adım düzeninde yönlendirici '/approve'a geçer, tek sayfa düzeninde adres `<sipariş yolu>/approve` olur
//     (history.replaceState).
export function isTsoftOrderSuccessPage(orderPath: string | null = pageLink('ORDER')): boolean {
  const field = (id: string): string => {
    try {
      const element = document.getElementById(id);
      return element instanceof HTMLInputElement ? element.value.trim().toLowerCase() : '';
    } catch {
      return '';
    }
  };
  if (field('currentPage') === 'approve' || field('orderState') === 'completed') return true;
  if (readGlobal(() => (typeof PAGE_TYPE === 'undefined' ? undefined : PAGE_TYPE)) === 'approve') return true;
  if (window.location.hash.replace(/\/+$/, '') === '#/approve') return true;
  if (orderPath === null) return false;
  const path = orderPath.split(/[?#]/)[0].replace(/\/+$/, '');
  const current = window.location.pathname.replace(/\/+$/, '');
  return path !== '' && current === `${path}/approve`;
}

// Ödeme sayfasında, widget yüklenince (platforms/index.ts → startPlatformPage). Saklı seçim her ödeme listesi
// kurulumunda yeniden işaretlenir; müşterinin sayfadaki değişikliği saklanana yazılır.
export function startPaymentOptionCarryOver(): void {
  if (!isTsoftOrderPage() || started) return;
  started = true;

  const apply = () => {
    const pending = pendingPaymentOption();
    if (pending !== null) applyPaymentOption(pending);
  };
  apply();

  const hooks = readGlobal(() => (typeof callbacks === 'undefined' ? undefined : callbacks));
  const list = isRecord(hooks) && isRecord(hooks.order) ? hooks.order.payment : undefined;
  if (Array.isArray(list)) list.push(apply);

  // Müşteri sayfada alt seçeneği ya da yöntemi değiştirdi: Vue güncellendikten sonra temanın durumundan okunur.
  // Listede o yöntem / alt seçenek yoksa (ör. başka kargoda kapıda ödeme yok) saklanan silinmez: kargo değişince geri
  // gelebilir; 2 saatte kendiliğinden düşer.
  watcher = () => setTimeout(syncFromPage, 0);
  document.addEventListener('change', watcher, true);
  document.addEventListener('click', watcher, true);
}

// Temanın şu an seçili yöntemi ve alt seçeneği saklanana yazılır: alt seçenekli yöntemde {yöntem, alt seçenek}; alt
// seçeneksiz yönteme geçildiyse saklanan silinir.
export function syncFromPage(): void {
  const app = orderApp();
  if (!app || !Array.isArray(app.paymentList) || app.paymentList.length === 0) return;
  const selectedId = app.paymentId !== undefined && app.paymentId !== null ? String(app.paymentId) : '';
  if (selectedId === '') return;

  const item = app.paymentList.find((payment) => isRecord(payment) && String(payment.ID) === selectedId);
  if (!isRecord(item)) return;
  const hasOptions = Array.isArray(item.OPTIONS) && item.OPTIONS.length > 0;
  const pending = pendingPaymentOption();

  if (!hasOptions) {
    if (pending !== null) rememberPaymentOption(null);
    return;
  }
  if (item.SELECT_OPTION === undefined || item.SELECT_OPTION === null || item.SELECT_OPTION === '') return;
  const option = String(item.SELECT_OPTION);
  if (pending?.payment !== selectedId || pending.option !== option) rememberPaymentOption({ payment: selectedId, option });
}

// 'applied': işaretlendi; 'missing': yöntem ya da alt seçenek bu listede yok (dokunulmaz); 'waiting': liste henüz yok.
export function applyPaymentOption(choice: PaymentOptionChoice): 'applied' | 'missing' | 'waiting' {
  const app = orderApp();
  if (!app || !Array.isArray(app.paymentList) || app.paymentList.length === 0) return 'waiting';

  const payment = app.paymentList.find((item) => isRecord(item) && String(item.ID) === choice.payment);
  if (!isRecord(payment) || !Array.isArray(payment.OPTIONS)) return 'missing';

  const option = payment.OPTIONS.find((item) => isRecord(item) && String(item.ID) === choice.option);
  if (!isRecord(option)) return 'missing';

  // Temanın kendi değeri (ör. sayı) korunur: sayfadaki seçim kutusu onunla karşılaştırıyor.
  payment.SELECT_OPTION = option.ID;
  return 'applied';
}

function orderApp(): Record<string, unknown> | null {
  const blocks = readGlobal(() => (typeof BLOCK_JS === 'undefined' ? undefined : BLOCK_JS));
  const app = isRecord(blocks) ? blocks._ORDER : undefined;
  return isRecord(app) ? app : null;
}

// Testler için: bir sonraki startPaymentOptionCarryOver yeniden kurulsun.
export function resetPaymentOptionCarryOver(): void {
  started = false;
  if (watcher) {
    document.removeEventListener('change', watcher, true);
    document.removeEventListener('click', watcher, true);
    watcher = null;
  }
}
