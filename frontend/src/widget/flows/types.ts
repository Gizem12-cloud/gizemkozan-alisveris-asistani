// Sohbetten sipariş akışının kartları (Tur A + Tur B). Akışı kod yönetir: her kart, widget'ın kendi eklediği bir
// asistan mesajına bağlı küçük bir işarettir (flow). İşaret sessionStorage'a mesajla birlikte yazılır ama içinde
// kişisel veri yoktur — sadece kartın türü ve adımı. Formlara yazılanlar (ad, e-posta, şifre, adres…) bileşenin
// hafızasında kalır, mesaja da oturuma da yazılmaz.

export type CheckoutStep = 'summary' | 'address' | 'phone' | 'shipping' | 'payment' | 'finish';

export const CHECKOUT_STEPS: CheckoutStep[] = ['summary', 'address', 'phone', 'shipping', 'payment', 'finish'];

export type FlowRef =
  // Karşılama (2026-11-24 tonu): member false → "Merhaba! Bugün ne bakıyorsun?" + Giriş yap / Üye ol / Üye olmadan devam
  // et; true → "Merhaba {Ad}! Bugün ne bakıyorsun?" + ürünler (mesajın products'ı). done: butonlar kullanıldı.
  | { type: 'welcome'; member: boolean; done?: true }
  // then: giriş/üyelikten sonra sayfa yenilenince siparişe devam; done: müşteri formu kapattı.
  | { type: 'login'; then?: 'checkout'; done?: true }
  | { type: 'register'; then?: 'checkout'; done?: true }
  // step: en son ulaşılan adım (araya soru girince oradan devam); done: kart kapandı (vazgeçildi ya da tamamlandı);
  // completed: müşteri mağazanın ödeme sayfasına geçti — akış bitti, kart bir daha açılmaz (Gizem, 2026-11-23).
  // cartLocked (gece işi S, 2026-12-01): bu akışta ödeme yöntemi seçildi ve kart Özet'e dönmedi — akış açıkken sepet
  // widget'tan değiştirilemez (yenilemede de). Özet'e dönünce ya da kart kapanınca kalkar.
  | { type: 'checkout'; step?: CheckoutStep; done?: true; completed?: true; cartLocked?: boolean }
  // Sipariş sırasında araya serbest soru girdi: "Siparişe devam edelim mi?" (kilit kartla birlikte taşınır).
  | { type: 'resume'; step: CheckoutStep; done?: true; cartLocked?: boolean }
  // "adreslerim" (2026-11-24): kayıtlı adresler kartı (Düzenle, yeni adres); done: kapatıldı. newForm (gün işi G6): kart
  // yeni adres formu boş açık başlar ("Adres eklemek mi istiyorsun?" → Evet).
  | { type: 'addresses'; done?: true; newForm?: true }
  // G6: adres işaretli mesaj backend'e gitmedi — "Adres eklemek mi istiyorsun?" [Evet] [Hayır]; done: cevaplandı.
  | { type: 'addressAsk'; done?: true };

export function parseFlowRef(value: unknown): FlowRef | null {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) return null;
  const v = value as Record<string, unknown>;
  const done = v.done === true ? { done: true as const } : {};
  const then = v.then === 'checkout' ? { then: 'checkout' as const } : {};
  const cartLocked = v.cartLocked === true ? { cartLocked: true } : {};

  switch (v.type) {
    case 'welcome':
      return typeof v.member === 'boolean' ? { type: 'welcome', member: v.member, ...done } : null;
    case 'login':
    case 'register':
      return { type: v.type, ...then, ...done };
    case 'checkout': {
      // Tamamlanan kart her zaman kapalıdır.
      const completed = v.completed === true ? { done: true as const, completed: true as const } : done;
      return isStep(v.step) ? { type: 'checkout', step: v.step, ...completed, ...cartLocked } : { type: 'checkout', ...completed, ...cartLocked };
    }
    case 'resume':
      return isStep(v.step) ? { type: 'resume', step: v.step, ...done, ...cartLocked } : null;
    case 'addresses':
      return { type: 'addresses', ...done, ...(v.newForm === true ? { newForm: true as const } : {}) };
    case 'addressAsk':
      return { type: 'addressAsk', ...done };
    default:
      return null;
  }
}

function isStep(value: unknown): value is CheckoutStep {
  return typeof value === 'string' && (CHECKOUT_STEPS as string[]).includes(value);
}
