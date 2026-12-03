// POST /api/widget/chat cevabı (KARARLAR.md → Adım 7 → 03 + 04 planı ve 06).
import type { FlowRef } from './flows/types';

// Mağaza ürününün varyantı (06): id platformdaki varyant kimliği; seçenekler sıralı ({ name: 'Renk', value: 'Siyah' }).
export type CardVariant = {
  id: string;
  options: { name: string; value: string }[];
  in_stock: boolean;
  // Varyantın kendi fiyatı yoksa backend ürünün fiyatını yazar. null (gece işi 7c-2): fiyat gizli (bayi girişi) ya da 0.
  price: number | string | null;
  // Gün işi G3: varyantın indirimli fiyatı (liste fiyatından düşükse); yoksa alan yok.
  discount_price?: number | string | null;
};

export type ProductCard = {
  id: number;
  name: string;
  brand: string | null;
  color: string | null;
  // Laravel decimal'i string olarak dönebilir. null (gece işi 7c-2): fiyat bayi girişiyle görünüyor ya da 0 / boş —
  // kartta fiyat satırı yazılmaz.
  price: number | string | null;
  // 7c-2: fiyat bayi girişiyle görünüyor — kartta "Fiyatı görmek için bayi girişi gerekiyor", "Sepete ekle" ve seçenekler yok.
  price_requires_login?: boolean;
  // Gün işi G3: indirimli fiyat (sitede misafire gösterilen; liste fiyatı `price`) — kartta liste fiyatı üstü çizili.
  discount_price?: number | string | null;
  // G3: satışa kapalı — kartta fiyat ve "Sepete ekle" yok, "Bu ürün şu an satışta değil".
  not_for_sale?: boolean;
  stock: number;
  // Backend'den: false ise stok sadece var/yok demektir (mağaza katalogları, stok 1/0).
  // Bu alan olmadan kaydedilmiş eski oturum mesajlarında yok; o zaman da adet gösterilmez.
  stock_quantity_known?: boolean;
  // 06 — sadece mağaza ürünlerinde: platformdaki ürün kimliği ve varyantlar (sepete ekleme için).
  external_id?: string;
  variants?: CardVariant[];
  // Sohbetteki renkle hazır seçili değer: { 'Renk': 'Siyah' } (karar 2).
  preselected?: Record<string, string>;
  // Tur 5b — sadece mağaza ürünlerinde: küçük fotoğraf, ürün sayfasının mağaza içindeki yolu ("/ornek-urun-9") ve
  // seçimin ürün sayfasında yapılması gerekip gerekmediği (karar K). json mağazada fotoğraf ve sayfa null.
  image_url?: string | null;
  url?: string | null;
  requires_product_page?: boolean;
  // Öneride neden gösterildiği ("Sepetine eklemiştin"); öneri servisinden (karşılama). Sohbet kartlarında yok.
  reason?: string;
};

// product_id bizim DB ID'mizdir; kartın external_id'si platforma gider.
// add_to_cart: onay kartı (müşteri butona basar). cart_add (karar 6, Tur 7): kod her şeyden emin — widget sepet
// kullanılabilirse doğrudan ekler; variant_id platformdaki varyant kimliği (varyantsızda null).
export type WidgetAction =
  | { type: 'get_cart' }
  | { type: 'add_to_cart'; product_id: number; variant_id: number | null; quantity: number }
  | { type: 'cart_add'; product_id: number; variant_id: string | null; quantity: number }
  | { type: 'remove_from_cart'; product_id: number }
  // Sohbetten sipariş akışı, Tur B: müşteri siparişi tamamlamak istiyor (backend CheckoutIntent) → sipariş kartı.
  | { type: 'start_checkout' };

// Doğrudan eklemenin sonucu (karar 6). Oturuma eylem değil sonuç yazılır: "pending" (yarıda kalmış) geri
// yüklenince "unknown" olur ve ekleme tekrar çalışmaz.
export type CartAddStatus = 'pending' | 'added' | 'failed' | 'undone' | 'unknown';

export type CartAddState = {
  // Mesajı güncellemek için widget'ın verdiği kimlik.
  id: string;
  productId: number;
  externalId: string;
  variantId: string | null;
  quantity: number;
  status: CartAddStatus;
  // Mağazanın hata mesajı (eklenemedi) ve varsa seçim için mağaza sayfası.
  message?: string;
  url?: string;
  // "Sepete eklendi: Ürün (Siyah, M) ×1" yazısı için ürün adı ve seçenekler (kişisel veri değil).
  label?: string;
};

// Botun seçenekli sorusu ("Hangisine bakıyorsun: Kadın / Erkek?", "Hangi beden: M, L, XL?"): seçenekler widget'ta buton
// olarak da gösterilir (2026-11-23 gece; Dilim 5'in widget kısmı). Butona basmak seçeneğin adını mesaj olarak gönderir —
// yazmak ve söylemek aynen çalışır.
export type WidgetQuestion = {
  text: string;
  options?: { label: string }[];
};

export type WidgetChatResponse = {
  conversation_id: number;
  reply: string;
  products: ProductCard[];
  question?: WidgetQuestion;
  actions: WidgetAction[];
  // Mağazanın platformu ('tsoft', 'json'): sepet adaptörünü seçer (06 karar A).
  platform?: string;
  // Mağazaya / kuruluma göre açılan özellikler (2026-11-24): in_chat_order — sohbet içi son onay (varsayılan kapalı).
  features?: WidgetFeatures;
};

export type WidgetFeatures = { in_chat_order?: boolean };

// Sohbetten gelen sepete ekleme isteği (add_to_cart aksiyonu): o ürünün kartı onay kartı olur (karar 6).
export type CartRequest = {
  product_id: number;
  quantity: number;
};

export type WidgetMessage = {
  // Kalıcı kimlik (messageId.ts): liste anahtarı ve akış kartının hedeflenmesi. Eski kayıtlarda yoksa yüklenirken verilir.
  id?: string;
  role: 'user' | 'assistant';
  content: string;
  products?: ProductCard[];
  cartRequests?: CartRequest[];
  // get_cart / remove_from_cart aksiyonu: cevabın altında sepet listesi (Tur 8; en son mesajda) ya da "Sepete git".
  cartLink?: true;
  // Liste en son okunduğunda sepetin kısa özeti (kalem, adet, tutar — kişisel veri değil): liste artık canlı değilken
  // balonda "Sepetin: 4 ürün · 2.448,70 TL" (2026-11-24).
  cartSummary?: { items: number; quantity: number; total: number | null };
  // cart_add aksiyonu: doğrudan eklemenin sonucu (karar 6).
  cartAdd?: CartAddState;
  // Widget'ın kendi hata mesajı: sessionStorage'a yazılmaz (sayfa değişince eski hata görünmesin).
  error?: true;
  // Botun seçenekli sorusunun butonları (sadece etiketler); en son mesajdaysa gösterilir.
  options?: string[];
  // "favorilerimi göster": cevabın altında favori listesi (en son favori mesajında canlı).
  favorites?: true;
  // Sohbetten sipariş akışının kartı (flows/types.ts): sadece türü ve adımı, kişisel veri yok.
  flow?: FlowRef;
  // Mesajın altındaki bağlantı (ör. sipariş sonrası "Siparişlerim"); sadece aynı sitenin yolu ya da #.
  link?: { label: string; url: string };
  // Gece işi B3: sipariş kartının yakaladığı müşteri mesajı — oturum kaydına metni yerine bu yazılır ("[adres bilgisi]",
  // "[telefon]"); kendisi kaydedilmez.
  storeAs?: string;
};
