import type { Address, AddressField, AddressValues, Agreement, CheckoutAdapter, Choice, CheckoutSummary, PlaceOrderResult, SaveAddressResult } from '../../checkout/types';

// Geliştirme sipariş hazırlığı (platform json): hiçbir mağazaya istek atmaz. Satırlar geliştirme sepetinden
// (sessionStorage 'tsoftchat:devcart'), tutarlar SAHTE (her ürün 100 TL — gerçek platformda tutarı mağaza hesaplar).
// T-Soft'la aynı akış: adres (kayıtlı, düzenlenen ya da widget'ta yeni) → kargo → ödeme (kapıda: nakit / kart alt
// seçeneği) → sipariş özeti → ödeme sayfası (#siparis). İndirim kodu: INDIRIM10 → %10; CAPTCHA → sepet sayfası. Yeni ve
// düzenlenen adres sadece bu adaptörün hafızasında (sayfa yenilenince gider); adres başlığında "hata" geçerse kayıt hatası
// senaryosu. Kayıtlı adres yoksa ?adres=yok ile.
// Sohbet içi son onay (2026-11-24, bayrakla): sözleşmeler sahte metin; placeOrder geliştirme sepetini boşaltır ve sahte bir
// sipariş numarası döner (hiçbir yere istek yok). ?siparis=hata ile hata senaryosu (ödeme sayfasına yönlendirme).

const CART_KEY = 'tsoftchat:devcart';
const UNIT_PRICE = 100;

// Kayıtlı adreslerin formdaki değerleri (sahte); butonda başlık, ilçe / il, ad soyad ve açık adresin başı.
const SAVED_VALUES: Record<string, AddressValues> = {
  ev: {
    title: 'Ev', fullname: 'Deneme Kullanıcı', mobile_phone: '05321234547', identity_number: '10000000146', nationality: '0',
    city_code: '34', city: 'İstanbul', town_code: '341', town: 'Kadıköy', district_code: '3411', district: 'Moda',
    post_code: '34710', address: 'Moda Caddesi No 5 Daire 2', is_company_active: '0', country_code: 'TR',
  },
  is: {
    title: 'İş', fullname: 'Deneme Kullanıcı', mobile_phone: '', identity_number: '10000000146', nationality: '0',
    city_code: '6', city: 'Ankara', town_code: '61', town: 'Çankaya', district_code: '611', district: 'Kızılay',
    post_code: '', address: 'Atatürk Bulvarı No 100 Kat 4', is_company_active: '0', country_code: 'TR',
  },
};

const CARGO: Choice[] = [
  { id: 'aras', label: 'Aras Kargo', detail: 'Ücretsiz', preselected: true },
  { id: 'yurtici', label: 'Yurtiçi Kargo', detail: '49,90 TL' },
];

const PAYMENT: Choice[] = [
  { id: '-1', label: 'Havale / EFT', detail: '10,00 TL indirim', inChatOrder: true },
  {
    id: '-3',
    label: 'Kapıda ödeme',
    detail: '+19,90 TL hizmet bedeli',
    inChatOrder: true,
    options: [
      { id: '1', label: 'Nakit', preselected: true },
      { id: '2', label: 'Kredi kartı (kapıda)' },
    ],
  },
  { id: '-2', label: 'Kredi kartı', detail: null, note: 'Kart bilgilerini güvenli ödeme sayfasında gireceksin.' },
];

const AGREEMENTS: Agreement[] = [
  {
    title: 'Ön Bilgilendirme Formu',
    text: 'SAHTE METİN (geliştirme). Satıcı: Geliştirme Mağazası.\nÜrünler, toplam tutar, teslimat ve ödeme bilgileri sipariş özetinde yer alır.\nCayma hakkı: teslimattan itibaren 14 gün.',
  },
  {
    title: 'Mesafeli Satış Sözleşmesi',
    text: 'SAHTE METİN (geliştirme). Madde 1 — Taraflar: Geliştirme Mağazası ve alıcı.\nMadde 2 — Konu: sipariş özetindeki ürünlerin satışı ve teslimi.\nMadde 3 — Ödeme: seçilen ödeme yöntemiyle.',
  },
];

const CITIES = [
  { code: '34', name: 'İstanbul' },
  { code: '6', name: 'Ankara' },
];
const TOWNS: Record<string, { code: string; name: string }[]> = {
  '34': [{ code: '341', name: 'Kadıköy' }, { code: '342', name: 'Beşiktaş' }],
  '6': [{ code: '61', name: 'Çankaya' }, { code: '62', name: 'Akyurt' }],
};
// Akyurt'ta mahalle listesi yok: alan yazı kutusuna döner (T-Soft'ta da bazı ilçelerde liste boş).
const DISTRICTS: Record<string, { code: string; name: string }[]> = {
  '341': [{ code: '3411', name: 'Moda' }, { code: '3412', name: 'Fenerbahçe' }],
  '342': [{ code: '3421', name: 'Levent' }],
  '61': [{ code: '611', name: 'Kızılay' }],
};

const FIELDS: AddressField[] = [
  { name: 'title', label: 'Adres başlığı', kind: 'text', required: true, placeholder: 'Ev, İş…' },
  { name: 'fullname', label: 'Ad Soyad', kind: 'text', required: true },
  { name: 'mobile_phone', label: 'Cep Telefonu', kind: 'tel', required: true, pattern: '^(?:90|0)?5\\d{9}$', patternMessage: 'Cep telefonunu 05XX XXX XX XX biçiminde yaz.' },
  { name: 'identity_number', label: 'T.C. Kimlik No', kind: 'text', required: true, hiddenWhen: 'nationality', pattern: '^[1-9]\\d{10}$', patternMessage: 'T.C. kimlik numarası 11 haneli olmalı.' },
  { name: 'nationality', label: 'T.C. uyruklu değilim', kind: 'checkbox', required: false },
  { name: 'city', label: 'İl', kind: 'city', required: true },
  { name: 'town', label: 'İlçe', kind: 'town', required: true },
  { name: 'district', label: 'Mahalle / Semt', kind: 'district', required: false },
  { name: 'post_code', label: 'Posta Kodu', kind: 'text', required: false },
  { name: 'address', label: 'Adres', kind: 'textarea', required: true },
  { name: 'is_company_active', label: 'Kurumsal fatura istiyorum', kind: 'checkbox', required: false },
  { name: 'company', label: 'Firma adı', kind: 'text', required: true, visibleWhen: 'is_company_active' },
  { name: 'tax_office', label: 'Vergi dairesi', kind: 'list', required: true, visibleWhen: 'is_company_active' },
  { name: 'tax_number', label: 'Vergi no', kind: 'text', required: true, visibleWhen: 'is_company_active', pattern: '^\\d{10,11}$', patternMessage: 'Vergi numarası 10 (T.C. no ise 11) haneli olmalı.' },
];

export function createDevCheckout(): CheckoutAdapter {
  let coupon: string | null = null;
  // Hafızada: kayıtlı adreslerin form değerleri (yeni eklenen ve düzenlenen dahil) ve seçimler; hiçbir yere yazılmaz.
  const saved = new Map<string, AddressValues>(
    new URLSearchParams(window.location.search).get('adres') === 'yok' ? [] : Object.entries(SAVED_VALUES).map(([id, v]) => [id, { ...v }]),
  );
  let selected = { address: null as string | null, cargo: null as string | null, payment: null as string | null, option: null as string | null };
  const addresses = (): Address[] => [...saved].map(([id, values]) => toAddress(id, values));

  function subtotal(): number {
    return readItems().reduce((sum, item) => sum + item.quantity * UNIT_PRICE, 0);
  }

  return {
    capabilities: () => ({ setAddress: true, shipping: true, payment: true, addAddress: true, editAddress: true, placeOrder: true }),

    async summary(): Promise<CheckoutSummary> {
      const items = readItems();
      const lines = items.map((item) => ({
        title: `Ürün ${item.productId}`,
        variantName: item.variantId ?? '',
        quantity: item.quantity,
        lineTotal: item.quantity * UNIT_PRICE,
      }));
      const sum = subtotal();
      const discount = coupon && sum > 0 ? Math.round(sum * 10) / 100 : 0;

      return {
        lines,
        rows: [
          { kind: 'subtotal', label: 'Ara toplam (sahte)', amount: sum },
          ...(discount > 0 ? [{ kind: 'coupon' as const, label: `İndirim kodu (${coupon})`, amount: -discount }] : []),
          { kind: 'shipping', label: 'Kargo', amount: 0, note: 'Ücretsiz' },
          { kind: 'total', label: 'Genel toplam (sahte)', amount: sum - discount },
        ],
        couponCode: coupon,
        couponAvailable: true,
        minimumOrder: null,
        locked: false,
      };
    },

    async applyCoupon(code) {
      const trimmed = code.trim().toUpperCase();
      if (trimmed === '') {
        coupon = null;
        return { status: 'ok', message: 'İndirim kodu kaldırıldı.' };
      }
      if (trimmed === 'CAPTCHA') return { status: 'site', message: 'İndirim kodunu sepet sayfasında girebilirsin.', url: '#sepet' };
      if (trimmed !== 'INDIRIM10') return { status: 'error', message: 'Geçersiz indirim kodu.' };

      coupon = trimmed;
      return { status: 'ok', message: 'İndirim kodu uygulandı.' };
    },

    async addresses() {
      return addresses();
    },
    async setAddress(id) {
      if (!saved.has(id)) return { ok: false, message: 'Adres bulunamadı.' };
      selected = { address: id, cargo: null, payment: null, option: null };
      return { ok: true };
    },
    async shippingOptions() {
      return selected.address === null ? null : { choices: CARGO, message: null };
    },
    async setShipping(id) {
      if (!CARGO.some((choice) => choice.id === id)) return { ok: false, message: 'Kargo seçilemedi.' };
      selected.cargo = id;
      return { ok: true };
    },
    async paymentMethods() {
      return selected.cargo === null ? null : { choices: PAYMENT, message: null };
    },
    async setPayment(id, optionId) {
      const choice = PAYMENT.find((item) => item.id === id);
      if (!choice) return { ok: false, message: 'Ödeme yöntemi seçilemedi.' };
      if (choice.options && !choice.options.some((option) => option.id === optionId)) return { ok: false, message: 'Ödeme seçeneğini seç.' };
      selected.payment = id;
      selected.option = choice.options ? (optionId ?? null) : null;
      return { ok: true };
    },

    async orderSummary() {
      const sum = subtotal();
      const cargo = selected.cargo === 'yurtici' ? 49.9 : 0;
      const service = selected.payment === '-1' ? -10 : selected.payment === '-3' ? 19.9 : 0;
      return {
        lines: [],
        rows: [
          cargo === 0 ? { kind: 'shipping', label: 'Kargo', amount: 0, note: 'Ücretsiz' } : { kind: 'shipping', label: 'Kargo', amount: cargo },
          ...(service !== 0 ? [{ kind: 'payment' as const, label: service < 0 ? 'Ödeme yöntemi indirimi' : 'Ödeme yöntemi hizmet bedeli', amount: service }] : []),
          { kind: 'total', label: 'Genel toplam (sahte)', amount: Math.round((sum + cargo + service) * 100) / 100 },
        ],
        couponCode: coupon,
        couponAvailable: false,
        minimumOrder: null,
        locked: false,
      };
    },

    async addressSchema() {
      return { fields: FIELDS };
    },
    async regions(kind, parent) {
      if (kind === 'city') return CITIES;
      if (kind === 'town') return parent.city ? (TOWNS[parent.city] ?? []) : null;
      return parent.town ? (DISTRICTS[parent.town] ?? []) : null;
    },
    async listOptions(field) {
      return field === 'tax_office' ? ['Kadıköy Vergi Dairesi', 'Çankaya Vergi Dairesi', 'Maltepe Vergi Dairesi'] : null;
    },
    async address(id) {
      const values = saved.get(id);
      return values ? { ...values } : null;
    },
    async saveAddress(values, id): Promise<SaveAddressResult> {
      if (/hata/i.test(values.title ?? '')) return { status: 'error', message: null, errors: { title: 'Bu adres başlığı zaten kullanılıyor.' } };
      if (id !== undefined && !saved.has(id)) return { status: 'error', message: 'Adres bulunamadı.', errors: {} };

      const key = id ?? `yeni-${saved.size + 1}`;
      saved.set(key, { ...values });
      return { status: 'ok', id: key };
    },

    async agreements() {
      return AGREEMENTS.map((item) => ({ ...item }));
    },
    async placeOrder(input): Promise<PlaceOrderResult> {
      const choice = PAYMENT.find((item) => item.id === input.paymentId);
      if (new URLSearchParams(window.location.search).get('siparis') === 'hata' || !choice?.inChatOrder || selected.address === null || selected.cargo === null) {
        return { status: 'site', message: 'Sipariş burada tamamlanamadı; ödeme sayfasında devam edebilirsin.', url: '#siparis' };
      }
      if (choice.options && !choice.options.some((option) => option.id === input.optionId)) {
        return { status: 'site', message: 'Ödeme seçeneğini ödeme sayfasında seçmelisin.', url: '#siparis' };
      }
      // Sahte sipariş: sepet boşalır (gerçek mağazada sipariş sonrası olduğu gibi).
      try {
        window.sessionStorage.removeItem(CART_KEY);
      } catch {
        // Depolama kapalı: geliştirme sepeti zaten okunamıyor.
      }
      selected = { address: null, cargo: null, payment: null, option: null };
      coupon = null;
      return { status: 'ok', orderNumber: `DEV-${String(Date.now()).slice(-6)}`, ordersUrl: '#siparislerim' };
    },

    orderUrl: () => '#siparis',
    newAddressUrl: () => '#adres',
    cartUrl: () => null,
    isOrderPage: () => window.location.hash === '#siparis',
  };
}

// Butondaki bilgi (T-Soft'taki gibi): başlık, ilçe / il, ad soyad, açık adresin başı; telefon maskeli onay için.
function toAddress(id: string, values: AddressValues): Address {
  const line = (values.address ?? '').trim();
  return {
    id,
    title: values.title || 'Yeni adres',
    detail: [values.town, values.city].filter(Boolean).join(' / '),
    name: values.fullname?.trim() || null,
    line: line === '' ? null : line.length > 32 ? `${line.slice(0, 31).trimEnd()}…` : line,
    phone: values.mobile_phone?.trim() || null,
  };
}

type Item = { productId: string; variantId: string | null; quantity: number };

// Geliştirme sepetiyle aynı kayıt; aynı ürün + varyant birleşir.
function readItems(): Item[] {
  try {
    const data: unknown = JSON.parse(window.sessionStorage.getItem(CART_KEY) ?? '[]');
    if (!Array.isArray(data)) return [];

    const merged: Item[] = [];
    for (const value of data) {
      if (typeof value !== 'object' || value === null) continue;
      const item = value as Record<string, unknown>;
      if (typeof item.productId !== 'string' || typeof item.quantity !== 'number') continue;
      const variantId = typeof item.variantId === 'string' ? item.variantId : null;
      const existing = merged.find((line) => line.productId === item.productId && line.variantId === variantId);
      if (existing) existing.quantity += item.quantity;
      else merged.push({ productId: item.productId, variantId, quantity: item.quantity });
    }
    return merged;
  } catch {
    return [];
  }
}
