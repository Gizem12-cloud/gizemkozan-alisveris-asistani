import { endpointUrl, isRecord, pageLink, storeRequest, type StoreResponse } from './common';
import { isTsoftOrderSuccessPage } from './paymentOption';
import { noteTsoftStep, reportTsoftFailure } from './orderDiagnostics';

// T-Soft: mağazanın sipariş sürecini (sunucu tarafındaki sipariş oturumu) widget'tan tazeleme (2026-12-15, H2).
//
// Kanıt (demo mağaza, Gizem): sohbetten sepete ürün eklendikten sonra kart adresi bağlarken POST order-v5/set-address iki
// kez {"status":0,"statusText":"Lütfen sayfayı yenileyiniz.","reason":"sayfayı yenileyin"} döndü; kart kargo / ödeme
// adımlarını sessizce atladı.
//
// Temanın sırası (block/_order.js ve common.js, GET ile okundu): set-address'i YALNIZ sunucunun az önce çizdiği ödeme
// sayfasında (/order) çağırır. Sayfa çizilirken sunucu sipariş sürecini kurar (gizli alanlar #checkoutCSRFToken,
// #currentPage, #orderState; o andan sonra sepet "Sipariş süreci devam ederken sepette değişiklik yapılamaz" — EOC0001);
// sayfa açılınca: GET order-v5/get-summary → GET order-v5/get-address-list → GET order-v5/get-summary → (seçim) POST
// set-address/{tür}/{id}. set-address CSRF taşımaz (temanın request()'i yalnız Accept-Language gönderir). Temanın sipariş
// adımlarındaki genel kurtarma yolu sayfayı yenilemektir (next-order → window.location.reload()). Widget ise kartı başka
// sayfada açar; /order hiç çizilmediği (ya da süreç sepet değişikliği / tamamlanan siparişle bittiği) için sunucu "sayfayı
// yenileyin" der. Widget'ın "yenilemesi": /order sayfası GET ile okunur (sunucu süreci kurar; HTML'in kendisi
// kullanılmaz, hiçbir yere yazılmaz), sonra temanın açılış sırası (get-summary, get-address-list).
//
// Ne zaman: (1) widget bu sayfada sepeti değiştirdiyse ya da sipariş tamamlandıysa (süreç bayat) set-address'ten ÖNCE;
// (2) set-address "sayfayı yenileyin" türü bir cevap verirse bir kez, yeniden denemeden önce. Yan etki (temanın kendisinde
// de aynı): süreç kurulunca mağaza sepet değişikliğini kilitleyebilir (EOC0001); widget bunu zaten tanıyor (cart.ts).

// Bu sayfada widget'ın yaptığı sepet değişiklikleri (ekleme, adet, silme, geri al, indirim kodu) ve sohbette oluşan
// siparişler: sayaç. Sipariş adaptörü (sayfada bir tane — checkout/adapters.ts) son tazelemede gördüğü değeri tutar.
let changes = 0;

export function markOrderSessionStale(): void {
  changes++;
}

// token (2026-12-15, H4): son tazelemede ödeme sayfasından okunan sipariş anahtarı (#checkoutCSRFToken) — o açılıştan
// sonra sepet değişmediyse. Tema anahtarı sayfa açılışında alır ve adres / kargo / ödeme seçimi o açılışın üstüne
// yapılır; widget anahtar için ödeme seçildikten SONRA /order'ı yeniden açarsa mağaza süreci yeniden kurar ve ödeme
// seçimi sıfırlanır (demo: özette PAYMENT {ID: 0}). Değer yalnız hafızada; yalnız order-v5/checkout'a gider.
export type OrderSessionTracker = { stale: () => boolean; refresh: () => Promise<void>; token: () => string | null };

// Adaptör başına: oluşturulduktan / son tazelemeden sonra sepet değiştiyse ya da sayfa siparişin başarı sayfasıysa (süreç
// tamamlandı; sayfadaki ilk set-address'ten önce bir kez) bayat.
export function orderSessionTracker(): OrderSessionTracker {
  let seen = changes;
  let refreshedHere = false;
  let token: string | null = null;
  return {
    stale: () => changes !== seen || (!refreshedHere && isTsoftOrderSuccessPage()),
    refresh: async () => {
      seen = changes;
      refreshedHere = true;
      token = await refreshOrderSession();
    },
    token: () => (refreshedHere && changes === seen ? token : null),
  };
}

// Mağaza cevabı sayfanın yenilenmesini istiyor mu: status 0 ve "reason" alanı ya da yenileme isteyen metin.
export function asksPageRefresh(response: StoreResponse | null): boolean {
  if (response === null || !isRecord(response.body)) return false;
  const body = response.body;
  if (body.status === true || Number(body.status) === 1) return false;
  const reason = typeof body.reason === 'string' ? body.reason : '';
  const text = typeof body.statusText === 'string' ? body.statusText : '';
  return /yenile|refresh|reload/i.test(`${reason} ${text}`);
}

// Temanın sayfa açılışı: /order (sunucu süreci kurar) → get-summary → get-address-list. Başarısız olsa da devam edilir
// (set-address'in kendi cevabı belirleyicidir); başarısız adım teşhis kaydına girer. Dönüş: sayfanın sipariş anahtarı
// (okunamazsa null); HTML'in geri kalanı kullanılmaz.
export async function refreshOrderSession(): Promise<string | null> {
  const orderPath = pageLink('ORDER');
  let token: string | null = null;
  if (orderPath !== null) {
    const page = await storeRequest('GET', orderPath);
    if (page === null || page.httpStatus >= 400) reportTsoftFailure('order sayfası', page);
    else {
      noteTsoftStep('order sayfası');
      token = checkoutTokenOf(page.body);
    }
  }
  for (const [key, path, step] of [
    ['ORDER_GET_SUMMARY', '/srv/service/order-v5/get-summary/', 'get-summary'],
    ['ADDRESS_GET_LIST', '/srv/service/order-v5/get-address-list/', 'get-address-list'],
  ] as const) {
    const response = await storeRequest('GET', endpointUrl(key, path));
    if (response === null || response.httpStatus >= 400) reportTsoftFailure(step, response);
    else noteTsoftStep(step);
  }
  return token;
}

// Ödeme sayfasının HTML'inden gizli sipariş anahtarı.
export function checkoutTokenOf(html: unknown): string | null {
  if (typeof html !== 'string') return null;
  try {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const value = doc.querySelector('#checkoutCSRFToken')?.getAttribute('value')?.trim();
    return value ? value : null;
  } catch {
    return null;
  }
}
