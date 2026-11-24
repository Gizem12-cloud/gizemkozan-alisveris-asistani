import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  addressForm,
  couponNotice,
  createTsoftCheckout,
  parseAddress,
  parseCargoList,
  parseOrderSummary,
  parsePaymentList,
  parseAddressValues,
  parseSummary,
  saveResult,
  shortAddress,
} from '../../src/widget/platforms/tsoft/checkout';

// T-Soft sipariş hazırlığı (Tur B, Salı sürümü). Biçimler: cart/load (demo mağaza örneği, Claude outputs/cart-load.json),
// block/cart.js (indirim kodu), block/customer-address.js (adres listesi). Mağazaya istek yok: fetch sahte.

const g = globalThis as unknown as Record<string, unknown>;
const PAGE_GLOBALS = ['PAGE_LINK', 'LANGUAGE', 'getEndpoint', 'MEMBER_INFO', 'LocalApi'];

// cart/load cevabının özet alanları (demo mağazadan, satırlar kısaltıldı).
const LOAD = {
  PRODUCTS: [
    { ID: '779', TITLE: 'Örnek Ürün 9', VARIANT_NAME: 'Siyah 512 GB', COUNT: 1, PRICE_TOTAL: 8999.0000001 },
    { ID: '771', TITLE: 'Örnek Ürün 1', VARIANT_NAME: '', COUNT: '2', PRICE_TOTAL: 998 },
  ],
  IS_DISCOUNT_COUPON_ACTIVE: 1,
  COUPON_CODE: '',
  PRICE_COUPON: 0,
  PRICE_CAMPAIGN: 0,
  PRICE_GIFT_PACKAGE: 0,
  PRICE_CART: 12797.999999979998,
  DISPLAY_CARGO: 1,
  IS_CARGO_FREE: 1,
  PRICE_CARGO: 0,
  PRICE_GENERAL: 12797.99999998,
  MIN_ORDER_PRICE: 0,
  EARN_POINT: 0,
};

function response(body: unknown): Response {
  return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'text/html; charset=UTF-8' } });
}

beforeEach(() => {
  g.PAGE_LINK = { CART: 'sepet', ORDER: 'order' };
});

afterEach(() => {
  for (const name of PAGE_GLOBALS) delete g[name];
  vi.unstubAllGlobals();
});

describe('T-Soft sipariş özeti', () => {
  it('satırlar ve mağazanın tutarları (biz hesaplamayız)', () => {
    const summary = parseSummary(LOAD);

    expect(summary?.lines).toEqual([
      { title: 'Örnek Ürün 9', variantName: 'Siyah 512 GB', quantity: 1, lineTotal: 8999 },
      { title: 'Örnek Ürün 1', variantName: '', quantity: 2, lineTotal: 998 },
    ]);
    expect(summary?.rows).toEqual([
      { kind: 'subtotal', label: 'Ara toplam', amount: 12798 },
      { kind: 'shipping', label: 'Kargo', amount: 0, note: 'Ücretsiz' },
      { kind: 'total', label: 'Genel toplam', amount: 12798 },
    ]);
    expect(summary).toMatchObject({ couponCode: null, couponAvailable: true, minimumOrder: null, locked: false });
  });

  it('indirim kodu, kampanya, hediye paketi, ücretli kargo ve kazanılacak puan satırları', () => {
    const summary = parseSummary({
      ...LOAD,
      COUPON_CODE: 'YAZ10',
      PRICE_COUPON: 100,
      PRICE_CAMPAIGN: 50,
      PRICE_GIFT_PACKAGE: 15,
      IS_CARGO_FREE: 0,
      PRICE_CARGO: 49.9,
      PRICE_GENERAL: 12712.9,
      EARN_POINT: 12,
    });

    expect(summary?.rows.map((row) => [row.label, row.amount, row.note])).toEqual([
      ['Ara toplam', 12798, undefined],
      ['İndirim kodu (YAZ10)', -100, undefined],
      ['Kampanya indirimi', -50, undefined],
      ['Hediye paketi', 15, undefined],
      ['Kargo', 49.9, undefined],
      ['Genel toplam', 12712.9, undefined],
      ['Kazanılacak puan', null, '12 puan'],
    ]);
    expect(summary?.couponCode).toBe('YAZ10');
  });

  it('mağazanın alt sınırı karşılanmıyorsa', () => {
    expect(parseSummary({ ...LOAD, MIN_ORDER_PRICE: 20000 })?.minimumOrder).toBe(20000);
  });

  it('ödeme adımında kilitli sepet (EOC0001)', () => {
    expect(parseSummary({ status: 0, statusCode: 'EOC0001' })).toMatchObject({ locked: true, lines: [] });
  });

  it('okunamayan cevap null', () => {
    expect(parseSummary('<html>bakım</html>')).toBeNull();
    expect(parseSummary({ status: 0 })).toBeNull();
  });

  it('özeti mağazanın sepet ucundan GET ile okur', async () => {
    const fetchMock = vi.fn().mockResolvedValue(response(LOAD));
    vi.stubGlobal('fetch', fetchMock);

    await createTsoftCheckout().summary();

    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/srv/service/cart/load?language=tr');
    expect(init.method).toBe('GET');
    expect(init.credentials).toBe('same-origin');
  });
});

describe('T-Soft indirim kodu', () => {
  it('kodu temanın ucuna gönderir; boş kod kaldırır', async () => {
    const fetchMock = vi.fn().mockResolvedValue(response({ status: 1, statusText: 'İndirim kodu uygulandı' }));
    vi.stubGlobal('fetch', fetchMock);
    const checkout = createTsoftCheckout();

    expect(await checkout.applyCoupon(' YAZ 10 ')).toEqual({ status: 'ok', message: 'İndirim kodu uygulandı' });
    await checkout.applyCoupon('');

    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/srv/service/cart/set-campaign-code/YAZ%2010?language=tr');
    expect(init.method).toBe('POST');
    expect(init.credentials).toBe('same-origin');
    expect((fetchMock.mock.calls[1] as unknown as [string])[0]).toBe('/srv/service/cart/set-campaign-code/?language=tr');
  });

  it('cevap dalları: geçersiz kod, captcha (sepet sayfası), okunamayan cevap', () => {
    expect(couponNotice({ status: 0, statusText: 'Geçersiz kupon' }, false)).toEqual({ status: 'error', message: 'Geçersiz kupon' });
    expect(couponNotice({ status: 0, field: 'security_code' }, false)).toEqual({
      status: 'site',
      message: 'İndirim kodunu sepet sayfasında girebilirsin.',
      url: '/sepet',
    });
    expect(couponNotice(null, false).status).toBe('error');
    expect(couponNotice({ status: true }, true)).toEqual({ status: 'ok', message: 'İndirim kodu kaldırıldı.' });
  });
});

// K3 — adres listesi cevabının alanları (demo mağaza, Gizem'in konsol çıktısı; değerler sahte).
const K3_ADDRESS = {
  ID: '11',
  CUSTOMER_ID: '55',
  SESSION_ID: 'oturum-sahte',
  TITLE: 'Ev',
  FULLNAME: 'Ayşegül Yıldırımoğlu',
  ADDRESS: 'Gizli Sokak No 7 Daire 3',
  WS_ADDRESS_CODE: '',
  POST_CODE: '34710',
  COUNTRY_CODE: 'TR',
  CITY_CODE: '34',
  TOWN_CODE: '341',
  DISTRICT_CODE: '3411',
  PROVINCE_CODE: '',
  COUNTRY: 'Türkiye',
  CITY: 'İstanbul',
  TOWN: 'Kadıköy',
  DISTRICT: 'Moda',
  PROVINCE: '',
  MOBILE_PHONE: '5327654321',
  HOME_PHONE: '2165554433',
  COMPANY: 'Gizli Ltd',
  TAX_OFFICE: 'Kadıköy',
  TAX_NUMBER: '1234567890',
  NATIONALITY: '0',
  IDENTITY_NUMBER: '10000000146',
  IS_COMPANY_ACTIVE: '0',
  STATUS: '1',
  IS_DEFAULT_INVOICE: '1',
  COORDINATE_X: '40.98',
  COORDINATE_Y: '29.03',
  PARTNER: '',
  PARTNERPARAMS: '',
  HAS_E_INVOICE: '0',
  UPDATETIME: '2026-11-23 10:00:00',
  STATUSDELIVERY: '1',
};
const PERSONAL = ['Ayşegül', 'Yıldırımoğlu', 'Gizli Sokak', '2165554433', 'Gizli Ltd', '1234567890', '10000000146', '40.98', '29.03', 'oturum-sahte'];

describe('T-Soft kayıtlı adresler (K3)', () => {
  it('butonda TITLE + TOWN / CITY + ad soyad + kısaltılmış açık adres; telefon sadece maskeli onay için; diğer alanlar okunmaz', async () => {
    const fetchMock = vi.fn().mockResolvedValue(response({ ADDRESSES: [K3_ADDRESS, { ...K3_ADDRESS, ID: '12', TITLE: 'Fatura', STATUSDELIVERY: '0' }] }));
    vi.stubGlobal('fetch', fetchMock);

    const addresses = await createTsoftCheckout().addresses();

    // Teslimata kapalı (STATUSDELIVERY 0) adres listelenmez.
    // Ad soyad ve açık adresin başı butonda (Gizem, 2026-11-23); T.C. no, vergi no, ev telefonu, firma, koordinat yok.
    expect(addresses).toEqual([
      { id: '11', title: 'Ev', detail: 'Kadıköy / İstanbul', name: 'Ayşegül Yıldırımoğlu', line: 'Gizli Sokak No 7 Daire 3', phone: '05327654321' },
    ]);
    const exported = JSON.stringify(addresses);
    for (const value of PERSONAL.filter((v) => !['Ayşegül', 'Yıldırımoğlu', 'Gizli Sokak'].includes(v))) expect(exported).not.toContain(value);
    expect((fetchMock.mock.calls[0] as unknown as [string])[0]).toBe('/srv/service/address/get-list/member?language=tr');
  });

  it('adreste telefon yoksa üyenin sayfadaki telefonu (sadece maskeli gösterim için)', async () => {
    g.MEMBER_INFO = { ID: '55', MOBILE_PHONE: '+90 532 111 22 33' };
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response({ ADDRESSES: [{ ID: 1, TITLE: 'Ev' }] })));

    expect((await createTsoftCheckout().addresses())?.[0].phone).toBe('05321112233');
  });

  it('adres adı yoksa sıra numarası', () => {
    expect(parseAddress({ ID: 3, ADDRESS: 'Gizli Sokak No 1', CITY: 'İzmir' }, 2, null)).toEqual([
      { id: '3', title: 'Adres 3', detail: 'İzmir', name: null, line: 'Gizli Sokak No 1', phone: null },
    ]);
  });

  it('liste okunamazsa null', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response({ status: 0 })));
    expect(await createTsoftCheckout().addresses()).toBeNull();
  });
});

describe('T-Soft adres → kargo → ödeme → özet (_order.js)', () => {
  it('adres siparişe bağlanır: POST order-v5/set-address/both/{ID}', async () => {
    const fetchMock = vi.fn().mockResolvedValue(response({ status: 1 }));
    vi.stubGlobal('fetch', fetchMock);

    expect(await createTsoftCheckout().setAddress('11')).toEqual({ ok: true });
    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/srv/service/order-v5/set-address/both/11?language=tr');
    expect(init.method).toBe('POST');
    expect(init.credentials).toBe('same-origin');
  });

  it('bağlanamazsa mağazanın mesajı', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response({ status: 0, statusText: 'Adres bulunamadı' })));
    expect(await createTsoftCheckout().setAddress('99')).toEqual({ ok: false, message: 'Adres bulunamadı' });
  });

  it('kargo firmaları: varsayılan işaretli, ücretsiz / ücretli; mağazanın mesajı', () => {
    expect(
      parseCargoList({
        CARGO_COMPANY_LIST: [
          { ID: '4', TITLE: 'Aras Kargo', RAWISDEFAULT: true, RAWTOTAL: 0, TOTAL: 0 },
          { ID: '7', NAME: 'Yurtiçi Kargo', RAWTOTAL: 49.9, TOTAL: '49,90' },
        ],
        SELECTED_COMPANY: { ID: '4' },
      }),
    ).toEqual({
      choices: [
        { id: '4', label: 'Aras Kargo', detail: 'Ücretsiz', preselected: true },
        { id: '7', label: 'Yurtiçi Kargo', detail: '49,90 TL', preselected: false },
      ],
      message: null,
    });
    expect(parseCargoList({ CARGO_COMPANY_LIST: [], MESSAGES: ['Bu adrese <b>gönderim yok</b>'] })).toEqual({ choices: [], message: 'Bu adrese gönderim yok' });
  });

  it('kargo seçimi: temanın yaptığı gibi o kargonun ödeme yöntemleri istenir ve kargo LocalApi’ye yazılır', async () => {
    const set = vi.fn();
    g.LocalApi = { set };
    const payments = {
      PAYMENT_LIST: [
        { ID: '-1', NAME: 'Havale / EFT', SERVICEAMOUNTRAW: -12.5 },
        { ID: '-3', NAME: 'Kapıda Ödeme', SERVICEAMOUNTRAW: 19.9 },
        { ID: '-21', NAME: 'Kredi Kartı (iyzico)', PAYMENTTYPE: 'Iyzico', SERVICEAMOUNTRAW: 0 },
      ],
      SELECTED_PAYMENT_TYPE: { id: '-1' },
    };
    const fetchMock = vi.fn().mockResolvedValue(response(payments));
    vi.stubGlobal('fetch', fetchMock);
    const checkout = createTsoftCheckout();

    expect(await checkout.setShipping('4')).toEqual({ ok: true });
    expect((fetchMock.mock.calls[0] as unknown as [string])[0]).toBe('/srv/service/order-v5/get-payment-types/4?language=tr');
    expect(set).toHaveBeenCalledWith('selectedCargoCompanies', '4');

    expect(await checkout.paymentMethods()).toEqual({
      choices: [
        { id: '-1', label: 'Havale / EFT', detail: '12,50 TL indirim', preselected: true, inChatOrder: true },
        { id: '-3', label: 'Kapıda Ödeme', detail: '+19,90 TL hizmet bedeli', preselected: false, inChatOrder: true },
        { id: '-21', label: 'Kredi Kartı (iyzico)', detail: null, note: 'Kart bilgilerini güvenli ödeme sayfasında gireceksin.', preselected: false },
      ],
      message: null,
    });
    delete g.LocalApi;
  });

  it('ödeme listesindeki kart ve bilinmeyen yöntemler ödeme sayfasında tamamlanır', () => {
    const list = parsePaymentList({ PAYMENT_LIST: [{ ID: '-2', NAME: 'Kredi Kartı' }, { ID: '-30', NAME: 'Yeni Yöntem' }] });
    expect(list?.choices.map((c) => c.note)).toEqual(['Kart bilgilerini güvenli ödeme sayfasında gireceksin.', 'Bu ödeme yöntemi ödeme sayfasında tamamlanır.']);
  });

  it('ödeme alt seçenekleri (OPTIONS, _order.js): en az 2 seçenek; varsayılan DEFAULT_VALUE 1; tek seçenek sorulmaz', () => {
    const list = parsePaymentList({
      PAYMENT_LIST: [
        { ID: '-3', NAME: 'Kapıda Ödeme', OPTIONS: [{ ID: 1, NAME: 'Nakit', DEFAULT_VALUE: '1' }, { ID: 2, TITLE: 'Kredi Kartı', DEFAULT_VALUE: '0' }] },
        { ID: '-30', NAME: 'Tek seçenekli', OPTIONS: [{ ID: 5, NAME: 'Tek' }] },
        { ID: '-31', NAME: 'Adsız seçenekler', OPTIONS: [{ ID: 'a' }, { ID: 'b' }] },
        { ID: '-1', NAME: 'Havale / EFT', OPTIONS: [] },
      ],
    });
    expect(list?.choices[0].options).toEqual([
      { id: '1', label: 'Nakit', preselected: true },
      { id: '2', label: 'Kredi Kartı', preselected: false },
    ]);
    expect(list?.choices[1].options).toBeUndefined();
    expect(list?.choices[2].options?.map((o) => o.label)).toEqual(['Seçenek 1', 'Seçenek 2']);
    expect(list?.choices[3].options).toBeUndefined();
  });

  it('alt seçenekli ödeme: seçim ödeme sayfasına taşınmak üzere sadece kimliklerle sessionStorage’a; alt seçeneksizde silinir', async () => {
    window.sessionStorage.clear();
    const fetchMock = vi.fn(async () => response(''));
    vi.stubGlobal('fetch', fetchMock);
    const checkout = createTsoftCheckout();

    expect(await checkout.setPayment('-3', '2')).toEqual({ ok: true });
    expect((fetchMock.mock.calls[0] as unknown as [string])[0]).toBe('/srv/service/order-v5/setPaymentTitleFromTab/-3?language=tr');
    expect(JSON.parse(window.sessionStorage.getItem('tsoftchat:payment-option')!)).toMatchObject({ payment: '-3', option: '2' });
    // Mağazaya alt seçenek için ayrı istek gitmez (tema da göndermiyor; siparişi onaylarken paymentSubId).
    expect(fetchMock).toHaveBeenCalledTimes(1);

    expect(await checkout.setPayment('-1')).toEqual({ ok: true });
    expect(window.sessionStorage.getItem('tsoftchat:payment-option')).toBeNull();
    window.sessionStorage.clear();
  });

  it('ödeme yöntemi seçimi: GET order-v5/setPaymentTitleFromTab/{id}', async () => {
    const fetchMock = vi.fn().mockResolvedValue(response(''));
    vi.stubGlobal('fetch', fetchMock);

    expect(await createTsoftCheckout().setPayment('-3')).toEqual({ ok: true });
    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/srv/service/order-v5/setPaymentTitleFromTab/-3?language=tr');
    expect(init.method).toBe('GET');
  });

  it('mağazanın sipariş özeti (get-summary): indirim, kargo, ödeme farkı, genel toplam; müşteri bilgisi okunmaz', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        response({
          AMOUNTS: { TOTAL: 2717.4, CARGO_TOTAL: 29.9, SERVICE_TOTAL: -12.5, CART: { TOTAL_DISCOUNT_PRICE: 100 } },
          COUPON: { code: 'YAZ10' },
          CUSTOMER: { EMAIL: 'ayse@ornek.com' },
        }),
      ),
    );

    const summary = await createTsoftCheckout().orderSummary();

    expect(summary?.rows).toEqual([
      { kind: 'discount', label: 'İndirim (YAZ10 dahil)', amount: -100 },
      { kind: 'shipping', label: 'Kargo', amount: 29.9 },
      { kind: 'payment', label: 'Ödeme yöntemi indirimi', amount: -12.5 },
      { kind: 'total', label: 'Genel toplam', amount: 2717.4 },
    ]);
    expect(JSON.stringify(summary)).not.toContain('ayse@ornek.com');
    expect(parseOrderSummary({ AMOUNTS: { TOTAL: 100, CARGO_TOTAL: 0 } })?.rows[0]).toEqual({ kind: 'shipping', label: 'Kargo', amount: 0, note: 'Ücretsiz' });
  });

  // 2026-11-24: siparişi oluşturma sadece placeOrder'da (sohbet içi son onay, bayrak arkasında — placeOrder testleri
  // tsoftPlaceOrder.test.ts'te); adaptörün başka hiçbir işlemi checkout ucuna gitmez.
  it('siparişi oluşturan uç (checkout) hiç çağrılmaz; son adım mağazanın ödeme sayfası', () => {
    const checkout = createTsoftCheckout();
    expect(checkout.capabilities()).toEqual({ setAddress: true, shipping: true, payment: true, addAddress: true, editAddress: true, placeOrder: true });
    expect(checkout.orderUrl()).toBe('/order');
    expect(checkout.newAddressUrl()).toBe('/adres');
    expect(Object.keys(checkout)).not.toContain('checkout');
  });
});

describe('T-Soft yeni adres (K1 formu, _order.js → saveAddress)', () => {
  it('il / ilçe / mahalle listeleri temanın bölge ucundan', async () => {
    const fetchMock = vi.fn().mockResolvedValue(response({ data: [{ title: 'İstanbul', code: '34', postalcode: null }] }));
    vi.stubGlobal('fetch', fetchMock);
    const checkout = createTsoftCheckout();

    expect(await checkout.regions('city', {})).toEqual([{ code: '34', name: 'İstanbul' }]);
    await checkout.regions('town', { city: '34' });
    await checkout.regions('district', { city: '34', town: '341' });
    expect(await checkout.regions('town', {})).toBeNull();

    const urls = fetchMock.mock.calls.map((c) => (c as unknown as [string])[0]);
    expect(urls).toEqual([
      '/srv/service/region/get-list/S/TR/0?U=TR&E=&language=tr',
      '/srv/service/region/get-list/I/34/0?U=TR&E=&S=34&language=tr',
      '/srv/service/region/get-list/M/341/0?U=TR&E=&S=34&I=341&language=tr',
    ]);
  });

  it('vergi daireleri düz metin listeden', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('POZANTI MAL MÜDÜRLÜĞÜ\nKADIKÖY VERGİ DAİRESİ\n\n')));
    expect(await createTsoftCheckout().listOptions('tax_office')).toEqual(['KADIKÖY VERGİ DAİRESİ', 'POZANTI MAL MÜDÜRLÜĞÜ']);
  });

  it('kayıt gövdesi ödeme sayfasının formuyla aynı: onay kutuları 1/0, telefon temanın maskesinde, ülke TR', () => {
    const form = addressForm({
      title: 'Ev',
      fullname: 'Ayşegül Yıldırımoğlu',
      mobile_phone: '0532 765 43 21',
      identity_number: '10000000146',
      nationality: '0',
      city: 'İstanbul',
      city_code: '34',
      town: 'Kadıköy',
      town_code: '341',
      district: 'Moda',
      district_code: '3411',
      post_code: '34710',
      address: 'Gizli Sokak No 7',
      is_company_active: '0',
      company: 'Unutulmuş Firma',
      tax_office: 'X',
      tax_number: '1234567890',
    });

    expect(Object.fromEntries(form.entries())).toEqual({
      country_code: 'TR',
      title: 'Ev',
      is_company_active: '0',
      fullname: 'Ayşegül Yıldırımoğlu',
      identity_number: '10000000146',
      nationality: '0',
      mobile_phone: '(532) 765 43 21',
      province: '',
      city_code: '34',
      city: 'İstanbul',
      town_code: '341',
      town: 'Kadıköy',
      district: 'Moda',
      post_code: '34710',
      address: 'Gizli Sokak No 7',
      // Kurumsal seçilmediyse firma alanları boş gider.
      company: '',
      tax_office: '',
      tax_number: '',
    });
  });

  it('"T.C. uyruklu değilim" işaretliyse T.C. no gönderilmez', () => {
    const form = addressForm({ nationality: '1', identity_number: '10000000146' });
    expect(form.get('nationality')).toBe('1');
    expect(form.get('identity_number')).toBe('');
  });

  it('düzenleme: formun değerleri GET address/get/{ID}; sadece formun alanları, telefon formdaki biçimde', async () => {
    const fetchMock = vi.fn().mockResolvedValue(
      response({
        title: 'Ev', fullname: 'Ayşegül Yıldırımoğlu', mobile_phone: '(532) 765 43 21', identity_number: '10000000146', nationality: 0,
        country_code: 'TR', city: 'İstanbul', city_code: 34, town: 'Kadıköy', town_code: '341', district: 'Moda', district_code: '3411',
        post_code: '34710', address: 'Gizli Sokak No 7', is_company_active: '1', company: 'Gizli Ltd', tax_office: 'Kadıköy', tax_number: '1234567890',
        rules: { mobile_phone: { max_char_len: 15 } }, configs: { HAS_DELIVERY_ADDRESS: 1 }, coordinate_x: '40.98',
      }),
    );
    vi.stubGlobal('fetch', fetchMock);

    const values = await createTsoftCheckout().address('11');
    expect((fetchMock.mock.calls[0] as unknown as [string, RequestInit])[0]).toBe('/srv/service/address/get/11?language=tr');
    expect((fetchMock.mock.calls[0] as unknown as [string, RequestInit])[1].method).toBe('GET');
    expect(values).toMatchObject({ title: 'Ev', fullname: 'Ayşegül Yıldırımoğlu', mobile_phone: '05327654321', city_code: '34', town_code: '341', district_code: '3411', nationality: '0', is_company_active: '1', tax_number: '1234567890' });
    expect(Object.keys(values!)).not.toContain('rules');
    expect(Object.keys(values!)).not.toContain('coordinate_x');

    expect(parseAddressValues({ status: 0, statusText: 'Adres bulunamadı' })).toBeNull();
    expect(parseAddressValues({ errorCode: 'E00101' })).toBeNull();
    expect(parseAddressValues('<html>')).toBeNull();
  });

  it('düzenleme kaydı: POST address/save/{ID}, yeni adresle aynı gövde', async () => {
    const fetchMock = vi.fn().mockResolvedValue(response({ status: 1, id: 11 }));
    vi.stubGlobal('fetch', fetchMock);

    expect(await createTsoftCheckout().saveAddress({ title: 'Ev', mobile_phone: '05327654321', is_company_active: '0' }, '11')).toEqual({ status: 'ok', id: '11' });
    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/srv/service/address/save/11?language=tr');
    expect(init.method).toBe('POST');
    expect((init.body as FormData).get('mobile_phone')).toBe('(532) 765 43 21');
    expect((init.body as FormData).get('company')).toBe('');
  });

  it('açık adres butonda kelime sınırında kısaltılır', () => {
    expect(shortAddress('Lale Sokak No 7')).toBe('Lale Sokak No 7');
    expect(shortAddress('  Atatürk   Bulvarı No 100 Kat 4 Daire 12 Çankaya ')).toBe('Atatürk Bulvarı No 100 Kat 4…');
    expect(shortAddress('Çokuzunbirkelimeboşluksuzadresyazılmışşekilde')).toBe('Çokuzunbirkelimeboşluksuzadresya…');
    expect(shortAddress('')).toBeNull();
    expect(shortAddress(null)).toBeNull();
  });

  it('ödeme sayfası: temanın sipariş bloğu ya da PAGE_LINK.ORDER yolu', () => {
    const checkout = createTsoftCheckout();
    expect(checkout.isOrderPage()).toBe(false);

    const block = document.createElement('div');
    block.dataset.toggle = 'order-page';
    document.body.appendChild(block);
    expect(checkout.isOrderPage()).toBe(true);
    block.remove();

    window.history.replaceState(null, '', '/order');
    expect(checkout.isOrderPage()).toBe(true);
    window.history.replaceState(null, '', '/order-takip');
    expect(checkout.isOrderPage()).toBe(false);
    window.history.replaceState(null, '', '/');
  });

  it('kayıt: POST address/save/; başarıda yeni adresin kimliği; alan hataları; oturum düşmüş', async () => {
    const fetchMock = vi.fn().mockResolvedValue(response({ status: 1, id: 77 }));
    vi.stubGlobal('fetch', fetchMock);

    expect(await createTsoftCheckout().saveAddress({ title: 'Ev' })).toEqual({ status: 'ok', id: '77' });
    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/srv/service/address/save/?language=tr');
    expect(init.method).toBe('POST');
    expect(init.body).toBeInstanceOf(FormData);

    expect(saveResult({ httpStatus: 200, body: { status: 0, errors: [{ key: 'city_code', statusText: 'İl seçiniz' }] } })).toEqual({
      status: 'error',
      message: null,
      errors: { city_code: 'İl seçiniz' },
    });
    expect(saveResult({ httpStatus: 200, body: { status: 0, errorCode: 'E00101', statusText: 'Giriş yapın' } })).toMatchObject({ status: 'site' });
  });
});
