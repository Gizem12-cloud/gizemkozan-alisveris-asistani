// Platformdan bağımsız sepet arayüzü (06). Her platformun adaptörü src/widget/platforms/<platform>/ altında;
// widget'ın geri kalanı sadece bu arayüzü bilir.

export type AddToCartInput = {
  // Platformdaki kimlikler (kartın external_id'si ve varyantın id'si); varyantsız üründe variantId null.
  productId: string;
  variantId: string | null;
  quantity: number;
};

// Eklenmediyse url: müşterinin seçim yapacağı mağaza sayfası (sadece aynı mağazanın adresi).
export type AddToCartResult = { ok: true; message: string } | { ok: false; message: string; url?: string };

export type BasketSummary = {
  count: number;
  total: number | null;
};

// Tur 8 (karar N): sepetin bir satırı. Satır ürün + varyant kimliğiyle tanınır (CART_ID satırlar silinince kayar,
// her işlemden önce tazesi okunur). role: 'package' paket ürünün kendisi, 'package-part' paketin içindeki ürün —
// ikisi de sadece bilgi (butonsuz); adedi ya da silinmesi paketi bozabilir.
export type CartLine = {
  productId: string;
  variantId: string | null;
  title: string;
  variantName: string;
  quantity: number;
  // Satır tutarı (KDV dahil, indirimli); bilinmiyorsa null.
  lineTotal: number | null;
  imageUrl: string | null;
  url: string | null;
  min: number;
  max: number | null;
  step: number;
  role: 'item' | 'package' | 'package-part';
};

export type CartContents = {
  lines: CartLine[];
  // Sepet ödeme adımında kilitli (2026-11-24): satırlar sadece bilgi (adet / çıkarma yok), değişiklik sepet sayfasında.
  locked?: true;
  // Toplam adet (satır adetlerinin toplamı) ve genel toplam (bilinmiyorsa null).
  count: number;
  total: number | null;
};

export type CartChangeResult = { ok: true } | { ok: false; message: string };

export interface CartAdapter {
  // Sayfada sepete ekleme için gerekenler var mı (yoksa kartta buton çıkmaz).
  available(): boolean;
  add(input: AddToCartInput): Promise<AddToCartResult>;
  getBasket(): Promise<BasketSummary | null>;
  // Sepet sayfasının adresi; bilinmiyorsa null (bağlantı gösterilmez).
  cartUrl(): string | null;
  // Tur 8: sepet listesi ve satır işlemleri; okunamazsa null.
  getContents(): Promise<CartContents | null>;
  setQuantity(productId: string, variantId: string | null, quantity: number): Promise<CartChangeResult>;
  removeLine(productId: string, variantId: string | null): Promise<CartChangeResult>;
  // Karar 6 "Geri al": sadece eklenen adet geri alınır (satırda daha fazlası varsa adet düşer, yoksa satır silinir).
  undoAdd(input: AddToCartInput): Promise<CartChangeResult>;
}
