// Sayfa bağlamı: backend'in kabul ettiği alanlar (WidgetChatRequest: page_type, product{id,name,price},
// cart{count,total}, logged_in — fazladan anahtar 422 alır). Platformdan bağımsız biçim; her platformun
// okuyucusu (src/widget/platforms/<platform>/pageContext.ts) kendi sayfa değişkenlerinden doldurur.
export type PageContext = {
  page_type?: string;
  product?: { id: string; name?: string; price?: number };
  cart?: { count: number; total?: number };
  logged_in?: boolean;
  // 2026-11-23 gece: müşterinin en son seçim yaptığı ürün kartı (bizim ürün kimliği) ve kartta seçtikleri; backend
  // sadece bu sohbette gösterilmiş bir ürünse "bunu / M ekle" gibi komutlarda odak sayar. Platform değil widget doldurur.
  focus?: { product_id: number; options?: Record<string, string> };
};

// Sprint Bölüm 3: platformun olay kaynağı (platforms/<platform>/events.ts). Çekirdek (events/) sadece bunu bilir.
export type PlatformEventSource = {
  consent: import('../events/collector').Consent;
  pageEvent(): import('../events/collector').EventInput | null;
  watchCart(track: (event: import('../events/collector').EventInput) => void): void;
};
