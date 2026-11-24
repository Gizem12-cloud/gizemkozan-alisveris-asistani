import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createTsoftCheckout } from '../../src/widget/platforms/tsoft/checkout';
import { agreementText, htmlToText, orderNumberOf, paymentSubId, tsoftAgreements, tsoftPlaceOrder } from '../../src/widget/platforms/tsoft/placeOrder';

// T-Soft sohbet içi son onay (2026-11-24; bayrak arkasında, varsayılan kapalı). Sıra temanın ödeme sayfasının kendi
// sırası (block/_order.js): next-order/payment → next-order/approve → POST order-v5/checkout → step/approve. Mağazaya
// ASLA istek atılmaz: fetch sahte, beklenmeyen her istek hata verir.

const g = globalThis as unknown as Record<string, unknown>;
const PAGE_GLOBALS = ['PAGE_LINK', 'LANGUAGE', 'getEndpoint'];
const AGREEMENT_HTML = '<div><h3>Mesafeli Satış Sözleşmesi</h3><p>Madde 1 — Taraflar: satıcı ve alıcı.<br>Madde 2 — Konu: siparişteki ürünler.</p><script>alert(1)</script></div>';

// Kapıda ödeme (alt seçenekli) ve havale (banka hesabı listesiyle) — get-payment-types cevabı.
const PAYMENT_TYPES = {
  PAYMENT_LIST: [
    { ID: '-1', NAME: 'Havale / EFT', OPTIONS: [] },
    { ID: '-3', NAME: 'Kapıda Ödeme', OPTIONS: [{ ID: 1, NAME: 'Nakit', DEFAULT_VALUE: '1' }, { ID: 2, NAME: 'Kredi Kartı', DEFAULT_VALUE: '0' }] },
    { ID: '-2', NAME: 'Kredi Kartı', OPTIONS: [] },
  ],
  BANK_LIST: [{ ID: '31', SELECTED: '0' }, { ID: '32', SELECTED: '1' }],
};

type Call = { url: string; method: string; form: Record<string, string> };
let calls: Call[] = [];

function json(body: unknown): Response {
  return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
}

function html(body: string): Response {
  return new Response(body, { status: 200, headers: { 'Content-Type': 'text/html; charset=UTF-8' } });
}

// Mağazanın sahte uçları; answers: URL başı → cevap.
function store(answers: Record<string, () => Response>) {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      const form: Record<string, string> = {};
      if (init?.body instanceof FormData) init.body.forEach((value, key) => (form[key] = String(value)));
      calls.push({ url: String(url), method: init?.method ?? 'GET', form });
      const key = Object.keys(answers).find((prefix) => String(url).startsWith(prefix));
      if (!key) throw new Error(`Beklenmeyen istek: ${url}`);
      return answers[key]();
    }),
  );
}

const HAPPY = {
  '/order': () => html('<html><body><input type="hidden" id="checkoutCSRFToken" value="tok-123"></body></html>'),
  '/srv/service/order-v5/next-order/payment': () => json({ status: 1 }),
  '/srv/service/order-v5/next-order/approve': () => json({ status: 1 }),
  '/srv/service/order-v5/checkout': () => json({ status: 1 }),
  '/srv/service/order-v5/step/approve': () => json({ status: 1, orderData: JSON.stringify({ transaction: '100045', products: [] }) }),
};

beforeEach(() => {
  calls = [];
  g.PAGE_LINK = { ORDER: 'order', CART: 'sepet', CUSTOMER_ORDER_LIST: 'uye-siparisleri' };
});

afterEach(() => {
  for (const name of PAGE_GLOBALS) delete g[name];
  document.body.innerHTML = '';
  vi.unstubAllGlobals();
});

describe('T-Soft sohbet içi son onay (placeOrder)', () => {
  it('kapıda nakit: temanın sırası, csrf ödeme sayfasının HTML’inden, alt seçenek paymentSubId; sipariş numarası ve Siparişlerim', async () => {
    store(HAPPY);

    const result = await tsoftPlaceOrder({ paymentId: '-3', optionId: '1' }, PAYMENT_TYPES);

    expect(result).toEqual({ status: 'ok', orderNumber: '100045', ordersUrl: '/uye-siparisleri' });
    expect(calls.map((c) => `${c.method} ${c.url}`)).toEqual([
      'GET /order',
      'GET /srv/service/order-v5/next-order/payment?language=tr',
      'GET /srv/service/order-v5/next-order/approve?language=tr',
      'POST /srv/service/order-v5/checkout?language=tr',
      'GET /srv/service/order-v5/step/approve?language=tr',
    ]);
    const checkout = calls.find((c) => c.url.includes('order-v5/checkout'))!;
    expect(Object.keys(checkout.form).sort()).toEqual(['csrf', 'paymentId', 'paymentSubId', 'serviceDate', 'serviceId', 'ts']);
    expect(checkout.form).toMatchObject({ paymentId: '-3', paymentSubId: '1', csrf: 'tok-123', serviceDate: '', serviceId: '' });
  });

  it('ödeme sayfasındaysa csrf sayfadaki gizli alandan (sayfa yeniden okunmaz)', async () => {
    document.body.innerHTML = '<input type="hidden" id="checkoutCSRFToken" value="sayfadaki">';
    store(HAPPY);

    await tsoftPlaceOrder({ paymentId: '-3', optionId: '2' }, PAYMENT_TYPES);

    expect(calls.some((c) => c.url === '/order')).toBe(false);
    expect(calls.find((c) => c.url.includes('order-v5/checkout'))!.form).toMatchObject({ csrf: 'sayfadaki', paymentSubId: '2' });
  });

  it('havale: banka hesabı mağazanın seçili hesabından (BANK_LIST SELECTED); seçilemiyorsa istek atılmadan ödeme sayfası', async () => {
    store(HAPPY);
    await tsoftPlaceOrder({ paymentId: '-1', optionId: null }, PAYMENT_TYPES);
    expect(calls.find((c) => c.url.includes('order-v5/checkout'))!.form).toMatchObject({ paymentId: '-1', paymentSubId: '32' });

    calls = [];
    const noChoice = { ...PAYMENT_TYPES, BANK_LIST: [{ ID: '31' }, { ID: '33' }] };
    const result = await tsoftPlaceOrder({ paymentId: '-1', optionId: null }, noChoice);
    expect(result).toEqual({ status: 'site', message: 'Havale için banka hesabını ödeme sayfasında seçmelisin.', url: '/order' });
    expect(calls).toEqual([]);
  });

  it('kartla ödeme (-2) ve bilinmeyen yöntemler sohbette ASLA onaylanmaz: hiç istek yok, ödeme sayfası', async () => {
    store(HAPPY);
    for (const paymentId of ['-2', '-13', '-17', '-21', '-30']) {
      const result = await tsoftPlaceOrder({ paymentId, optionId: null }, PAYMENT_TYPES);
      expect(result.status).toBe('site');
    }
    expect(calls).toEqual([]);
  });

  it('checkout SMS onayı / hata isterse (status 3, 0) sipariş numarası okunmaz; mağazanın mesajıyla ödeme sayfası', async () => {
    store({ ...HAPPY, '/srv/service/order-v5/checkout': () => json({ status: 3, durationSecond: 120 }) });
    const sms = await tsoftPlaceOrder({ paymentId: '-3', optionId: '1' }, PAYMENT_TYPES);
    expect(sms).toEqual({ status: 'site', message: 'Sipariş burada tamamlanamadı; ödeme sayfasında devam edebilirsin.', url: '/order' });
    expect(calls.some((c) => c.url.includes('step/approve'))).toBe(false);

    calls = [];
    store({ ...HAPPY, '/srv/service/order-v5/checkout': () => json({ status: 0, transactionMessage: 'Stok yetersiz.' }) });
    const failed = await tsoftPlaceOrder({ paymentId: '-3', optionId: '1' }, PAYMENT_TYPES);
    expect(failed).toEqual({ status: 'site', message: 'Stok yetersiz. Siparişi ödeme sayfasında tamamlayabilirsin.', url: '/order' });
  });

  it('ödeme adımına geçilemezse (next-order: adres / stok hatası) checkout hiç çağrılmaz', async () => {
    store({ ...HAPPY, '/srv/service/order-v5/next-order/payment': () => json({ status: -1, statusText: 'Teslimat adresi seçilmedi.' }) });
    const result = await tsoftPlaceOrder({ paymentId: '-3', optionId: '1' }, PAYMENT_TYPES);
    expect(result).toEqual({ status: 'site', message: 'Teslimat adresi seçilmedi. Siparişi ödeme sayfasında tamamlayabilirsin.', url: '/order' });
    expect(calls.some((c) => c.url.includes('order-v5/checkout'))).toBe(false);
  });

  it('csrf bulunamazsa checkout çağrılmaz', async () => {
    store({ ...HAPPY, '/order': () => html('<html><body>giriş gerekli</body></html>') });
    const result = await tsoftPlaceOrder({ paymentId: '-3', optionId: '1' }, PAYMENT_TYPES);
    expect(result.status).toBe('site');
    expect(calls.map((c) => c.url)).toEqual(['/order']);
  });

  it('adaptör: alt seçenek / banka için seçilen kargonun ödeme yöntemlerini kullanır; placeOrder çağrılmadan checkout’a istek yok', async () => {
    store({ ...HAPPY, '/srv/service/order-v5/get-payment-types/': () => json(PAYMENT_TYPES) });
    const checkout = createTsoftCheckout();
    await checkout.setShipping('4');
    expect(calls.some((c) => c.url.includes('order-v5/checkout'))).toBe(false);

    const result = await checkout.placeOrder!({ paymentId: '-3', optionId: null });
    expect(result.status).toBe('ok');
    // Alt seçenek seçilmediyse mağazanın varsayılanı (DEFAULT_VALUE 1).
    expect(calls.find((c) => c.url.includes('order-v5/checkout'))!.form.paymentSubId).toBe('1');
  });

  it('paymentSubId: alt seçeneksiz yöntemde gönderilmez; bilinmeyen alt seçenek / yöntem → null', () => {
    const types = { PAYMENT_LIST: [{ ID: '-3', OPTIONS: [] }, { ID: '-1', OPTIONS: [{ ID: 7 }] }] };
    expect(paymentSubId(types, '-3', null)).toBe('');
    expect(paymentSubId(types, '-1', null)).toBe('7');
    expect(paymentSubId(types, '-1', '9')).toBeNull();
    expect(paymentSubId(types, '-99', null)).toBeNull();
    expect(paymentSubId(null, '-3', null)).toBeNull();
  });

  it('sipariş numarası onay verisinden (orderData metin ya da nesne)', () => {
    expect(orderNumberOf({ status: 1, orderData: '{"transaction":"A-77"}' })).toBe('A-77');
    expect(orderNumberOf({ status: 1, orderData: { transaction: 1234 } })).toBe('1234');
    expect(orderNumberOf({ status: 1, orderData: '{bozuk' })).toBeNull();
    expect(orderNumberOf(null)).toBeNull();
  });
});

describe('T-Soft sözleşme metinleri', () => {
  it('ön bilgilendirme ve mesafeli satış her zaman; aydınlatma metni mağazada açıksa; HTML düz yazıya çevrilir (script atılır)', async () => {
    store({
      '/srv/service/order-v5/get-summary/': () => json({ AMOUNTS: { TOTAL: 10 }, PERMISSIONS: { ISACTIVECLARIFICATIONTEXT: '1' } }),
      '/srv/service/order-v5/get-preliminary-information-form': () => html(`<p>Ön bilgilendirme: satıcı bilgileri, ürünler ve cayma hakkı burada yazar.</p>`),
      '/srv/service/order-v5/get-distance-agreement': () => html(AGREEMENT_HTML),
      '/srv/service/order-v5/get-clarification-text': () => json({ status: 1, html: '<p>Kişisel verileriniz siparişin teslimi için işlenir; ayrıntılar bu metinde.</p>' }),
    });

    const list = await tsoftAgreements();

    expect(list?.map((item) => item.title)).toEqual(['Ön Bilgilendirme Formu', 'Mesafeli Satış Sözleşmesi', 'Aydınlatma Metni']);
    expect(list?.[1].text).toBe('Mesafeli Satış Sözleşmesi\nMadde 1 — Taraflar: satıcı ve alıcı.\nMadde 2 — Konu: siparişteki ürünler.');
    expect(JSON.stringify(list)).not.toContain('alert');
    // Sadece okuma (GET).
    expect(calls.every((c) => c.method === 'GET')).toBe(true);
  });

  it('bir metin okunamazsa ya da boşsa null (son onay ödeme sayfasında)', async () => {
    store({
      '/srv/service/order-v5/get-summary/': () => json({ AMOUNTS: { TOTAL: 10 } }),
      '/srv/service/order-v5/get-preliminary-information-form': () => html(''),
      '/srv/service/order-v5/get-distance-agreement': () => html(AGREEMENT_HTML),
    });
    expect(await tsoftAgreements()).toBeNull();
    expect(calls.some((c) => c.url.includes('clarification'))).toBe(false);
  });

  it('agreementText / htmlToText: çok kısa metin sözleşme sayılmaz; status 0 cevabı null', () => {
    expect(agreementText('<p>kısa</p>')).toBeNull();
    expect(agreementText({ status: 0, statusText: 'Hata oluştu, sözleşme metni şu an gösterilemiyor, lütfen tekrar deneyin.' })).toBeNull();
    expect(htmlToText('<ul><li>Bir</li><li>İki</li></ul><p>Üç&nbsp;dört</p>')).toBe('Bir\nİki\n\nÜç dört');
  });
});
