// Platformdan bağımsız sipariş hazırlığı arayüzü (sohbetten sipariş akışı, Tur B). Her platformun uygulaması
// src/widget/platforms/<platform>/checkout.ts'te; widget'ın geri kalanı sadece bu arayüzü bilir (KARARLAR.md →
// "Sepet ve sipariş: sektörden ve altyapıdan bağımsızlık").
//
// Akış: özet (+ indirim kodu) → adres (kayıtlı ya da widget'ta yeni) siparişe bağlanır → kargo → ödeme yöntemi →
// mağazanın sipariş özeti → mağazanın ödeme sayfası. Kart bilgisi HER ZAMAN mağazanın ödeme sayfasında (PCI-DSS, 3D
// Secure). Son onay da varsayılan olarak orada; sohbet içi son onay (2026-11-24) sadece bayrakla açılır
// (WIDGET_IN_CHAT_ORDER, varsayılan kapalı — canlıda açmak için mentor / hukuk onayı gerekir) ve sadece kart dışı
// yöntemlerde (havale / EFT, kapıda nakit, kapıda kart): agreements() + placeOrder().
//
// Tutarları mağaza hesaplar; widget sadece mağazanın satırlarını gösterir. Adres, ad, telefon, T.C. no, vergi no sadece
// widget'ın hafızasında kalır ve doğrudan mağazaya gider; bizim backend'e, modele, loglara, sessionStorage /
// localStorage'a ve olay toplamaya gitmez.

// G7b: sipariş olayı için satır (ürün ve varyantın platform kimliği, adet).
export type OrderLine = { productId: string; variantId: string | null; quantity: number };

export type SummaryLine = {
  title: string;
  variantName: string;
  quantity: number;
  // Satır tutarı (mağazanın hesabı); bilinmiyorsa null.
  lineTotal: number | null;
};

// Özet satırı: etiket mağazanın alanından, tutar mağazanın hesabı (indirimlerde eksi). note: tutar yerine metin
// ("Ücretsiz", "12 puan").
export type SummaryRow = {
  kind: 'subtotal' | 'coupon' | 'campaign' | 'gift' | 'shipping' | 'payment' | 'discount' | 'total' | 'points';
  label: string;
  amount: number | null;
  note?: string;
};

export type CheckoutSummary = {
  lines: SummaryLine[];
  rows: SummaryRow[];
  couponCode: string | null;
  couponAvailable: boolean;
  // Mağazanın alt sınırı karşılanmıyorsa o tutar; değilse null.
  minimumOrder: number | null;
  // Sepet ödeme adımında kilitli (mağazanın ödeme sayfasında yarım kalmış işlem).
  locked: boolean;
};

export type CheckoutNotice = { status: 'ok' | 'error' | 'site'; message: string; url?: string | null };

export type Address = {
  id: string;
  // Butonda müşterinin verdiği ad ("Ev", "İş"), ilçe / il, ad soyad ve kısaltılmış açık adres (Gizem, 2026-11-23:
  // müşteri adresini tanısın). T.C. no, vergi no, ev telefonu, koordinat YOK. Ad soyad ve açık adres sadece widget'ın
  // hafızasında (butonda); mesaja, oturuma, bizim backend'e, modele, olaylara gitmez.
  title: string;
  detail: string;
  name?: string | null;
  line?: string | null;
  // Telefon onayı için (sadece maskeli gösterilir); görüntüleme biçiminde ("05321234547"). Yoksa null.
  phone: string | null;
};

// Havale / EFT'de mağazanın banka hesabı (2026-12-15, H4 / H6): mağazanın bilgisi (müşterinin değil); kartta gösterilir,
// IBAN kopyalanabilir.
export type BankAccount = { bank: string; branch: string | null; owner: string | null; iban: string | null; accountNumber: string | null; currency: string | null };

// Ödeme yönteminin alt seçeneği (ör. kapıda ödemede nakit / kart; havalede banka hesabı). preselected: mağazanın varsayılanı.
export type ChoiceOption = { id: string; label: string; preselected?: boolean; bank?: BankAccount };

// Kargo firması ya da ödeme yöntemi. preselected: mağazanın varsayılanı / seçili olanı. note: seçilince gösterilecek not
// (ör. kartla ödemede "Kart bilgilerini güvenli ödeme sayfasında gireceksin"). options: alt seçenekler (en az 2 varsa;
// müşteri birini seçer, seçim mağazanın ödeme sayfasına seçili gider). inChatOrder: bu ödeme yöntemiyle sipariş sohbette
// onaylanabilir (havale / EFT, kapıda ödeme); kartla / ödeme kuruluşuyla ödenenlerde ASLA (ödeme sayfası).
// bank (H4): kendiliğinden seçilen banka hesabı (tek hesap ya da mağazanın seçili hesabı); birden çok hesapta options.
// description (H6): mağazanın bu yöntem için sayfada gösterdiği açıklama, düz metin (havalede tutar / adımlar / not,
// kapıda ödemede hizmet bedeli). Müşterinin adını taşıyabilir: YALNIZ kartta gösterilir — mesaja, oturuma, backend'e,
// modele, konsola yazılmaz.
export type Choice = {
  id: string;
  label: string;
  detail: string | null;
  note?: string;
  preselected?: boolean;
  options?: ChoiceOption[];
  inChatOrder?: boolean;
  bank?: BankAccount;
  description?: string;
};

// Liste + mağazanın mesajı (ör. "Bu adrese kargo gönderimi yok").
export type ChoiceList = { choices: Choice[]; message: string | null };

// siteOnly (2026-12-15, H2): mağaza tazelemeye rağmen sayfanın yenilenmesini istiyor — kart sessizce ilerlemez, mağazanın
// mesajıyla "ödeme sayfasında devam et" seçeneğini gösterir.
export type StepResult = { ok: true } | { ok: false; message: string; siteOnly?: boolean };

export type CheckoutCapabilities = {
  // Seçilen adres mağazanın siparişine bağlanabiliyor mu; kargo ve ödeme widget'ta seçilebiliyor mu; adres widget'ta
  // eklenebiliyor / düzenlenebiliyor mu.
  setAddress: boolean;
  shipping: boolean;
  payment: boolean;
  addAddress: boolean;
  editAddress: boolean;
  // Sohbette son onay yapılabiliyor mu (agreements + placeOrder). Bayrak (WIDGET_IN_CHAT_ORDER) ayrıca açık olmalı.
  placeOrder?: boolean;
};

// Sözleşme metni (mağazanın kendi metni, düz yazıya çevrilmiş): ön bilgilendirme formu, mesafeli satış sözleşmesi…
export type Agreement = { title: string; text: string };

// Sohbet içi son onayın sonucu. ok: sipariş oluştu (numara mağazanın cevabından; okunamazsa null). site: sohbette
// tamamlanamadı (oturum, stok, banka seçimi, SMS onayı…) — müşteri mağazanın ödeme sayfasına yönlendirilir.
// H5 (2026-12-15): message — mağazanın sipariş sonrası metni (adsız, düz metin; okunamazsa null → widget'ın kendi
// mesajı); bank — havalede seçilen hesap (mesajın altında IBAN + "açıklamaya sipariş numarası" hatırlatması).
export type PlaceOrderResult =
  | { status: 'ok'; orderNumber: string | null; ordersUrl: string | null; message?: string | null; bank?: BankAccount | null }
  | { status: 'site'; message: string; url: string | null };

// H5: sipariş ödeme sayfasında verildi ve müşteri başarı sayfasında (platformun onay kancası).
export type OrderSuccess = { orderNumber: string | null; message: string | null; bank: BankAccount | null; ordersUrl: string | null };

// Adres formu (platformun formundan). kind: 'city' / 'town' / 'district' bölge açılır listeleri (üst bölgeye göre
// dolar; liste boşsa yazı alanı), 'list' sabit bir listeden seçim (ör. vergi dairesi).
export type AddressFieldKind = 'text' | 'tel' | 'textarea' | 'checkbox' | 'city' | 'town' | 'district' | 'list';

export type AddressField = {
  name: string;
  label: string;
  kind: AddressFieldKind;
  required: boolean;
  maxLength?: number;
  // Sadece bu kutu işaretliyken görünür (ör. kurumsal fatura alanları).
  visibleWhen?: string;
  // Bu kutu işaretliyken gizlenir ve zorunlu değildir (ör. "T.C. uyruklu değilim" → T.C. no).
  hiddenWhen?: string;
  // Biçim kuralı (tel alanında rakamlara uygulanır).
  pattern?: string;
  patternMessage?: string;
  placeholder?: string;
};

export type AddressSchema = { fields: AddressField[] };

export type RegionOption = { code: string; name: string };

// Formun değerleri: alan adı → metin; onay kutuları "1" / "0"; bölge alanlarında ad (city) ve kod (city_code).
export type AddressValues = Record<string, string>;

export type SaveAddressResult =
  | { status: 'ok'; id: string | null }
  | { status: 'error'; message: string | null; errors: Record<string, string> }
  | { status: 'site'; message: string; url: string | null };

export interface CheckoutAdapter {
  capabilities(): CheckoutCapabilities;
  // Mağazanın sepet özeti; okunamazsa null.
  summary(): Promise<CheckoutSummary | null>;
  // İndirim kodu; boş kod uygulanmış kodu kaldırır.
  applyCoupon(code: string): Promise<CheckoutNotice>;
  // Müşterinin teslimata uygun kayıtlı adresleri; okunamazsa null.
  addresses(): Promise<Address[] | null>;
  setAddress(addressId: string): Promise<StepResult>;
  // Seçilen adrese göre kargo firmaları; okunamazsa null.
  shippingOptions(): Promise<ChoiceList | null>;
  setShipping(choiceId: string): Promise<StepResult>;
  // Seçilen kargoya göre ödeme yöntemleri; okunamazsa null.
  paymentMethods(): Promise<ChoiceList | null>;
  // optionId: yöntemin alt seçeneği (varsa); ödeme sayfasına seçili gider.
  setPayment(choiceId: string, optionId?: string | null): Promise<StepResult>;
  // Adres, kargo ve ödeme seçildikten sonra mağazanın sipariş özeti (kargo, ödeme farkı, genel toplam); okunamazsa null.
  orderSummary(): Promise<CheckoutSummary | null>;
  // Widget'ta yeni adres.
  addressSchema(): Promise<AddressSchema | null>;
  regions(kind: 'city' | 'town' | 'district', parent: { city?: string; town?: string }): Promise<RegionOption[] | null>;
  listOptions(field: string): Promise<string[] | null>;
  // Kayıtlı adresi düzenlemek için formun mevcut değerleri (mağazadan, sadece forma); okunamazsa null.
  address(addressId: string): Promise<AddressValues | null>;
  // addressId: düzenlenen adres; yoksa yeni adres.
  saveAddress(values: AddressValues, addressId?: string): Promise<SaveAddressResult>;
  // Mağazanın ödeme sayfası (son onay ve ödeme orada), adres sayfası, sepet sayfası.
  orderUrl(): string | null;
  newAddressUrl(): string | null;
  cartUrl(): string | null;
  // Şu anki sayfa mağazanın ödeme sayfası mı (sipariş hazırlığı orada tamamlanmış sayılır).
  isOrderPage(): boolean;
  // Sohbet içi son onay (capabilities.placeOrder): mağazanın sözleşme metinleri (okunamazsa null — o zaman son onay
  // ödeme sayfasında) ve siparişi oluşturma. placeOrder sadece müşteri kutuyu işaretleyip butona elle basınca çağrılır.
  agreements?(): Promise<Agreement[] | null>;
  // lines (gün işi G7b): sipariş öncesi sepet satırları (Özet'te okunan; ödeme seçilince sepet kilitli) — platform
  // sipariş olaylarını bunlarla gönderir. Mağazaya gitmez.
  placeOrder?(input: { paymentId: string; optionId: string | null; lines?: OrderLine[] }): Promise<PlaceOrderResult>;
  // H5: siparişin başarı sayfasında (ödeme sayfasından verilen sipariş) sonuç bir kez bildirilir; dönüş aboneliği bırakır.
  watchOrderSuccess?(onSuccess: (result: OrderSuccess) => void): () => void;
}
