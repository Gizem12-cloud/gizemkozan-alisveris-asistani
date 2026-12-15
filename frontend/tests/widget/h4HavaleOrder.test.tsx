import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { resetOrderDiagnosticsForTest } from '../../src/widget/checkout/orderDiagnostics';
import { navigation } from '../../src/widget/flows/navigation';
import { createTsoftCheckout, parsePaymentList } from '../../src/widget/platforms/tsoft/checkout';
import { markOrderSessionStale } from '../../src/widget/platforms/tsoft/orderSession';
import { resetOrderFailureLogForTest } from '../../src/widget/platforms/tsoft/placeOrder';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';

// H4 (2026-12-15, demo mağaza, Gizem): havale / EFT ile sohbetten sipariş iki denemede "Sipariş burada tamamlanamadı"
// ile bitti; kapıda ödeme aynı akışta başarılı. Özette PAYMENT {ID: 0}: ödeme seçimi sıfırlanmış. Kök: widget sipariş
// anahtarını (#checkoutCSRFToken) ödeme seçildikten SONRA /order'ı yeniden açarak alıyordu; mağaza süreci o açılışta
// yeniden kurup ödeme seçimini sıfırlıyor. Tema anahtarı sayfa açılışında alır, seçimler onun üstüne yapılır.
// Düzeltme: anahtar sayfadan ya da seçimden önceki açılıştan (tazeleme); ikisi de yoksa açılıştan sonra temanın sırası
// yeniden uygulanır (get-payment-types/{kargo} → setPaymentTitleFromTab/{yöntem} → get-summary). Havalede banka hesabı
// temanın kuralıyla (SELECTED ya da tek hesap kendiliğinden; birden çok hesapta müşteri seçer) paymentSubId olarak gider.
// D1 (2026-12-15, Gizem): "STATUS false yöntemler sunulmaz" kararı geri alındı — kart ödeme sayfasındaki türlerin
// aynısını gösterir (iyzico dahil; korunanDavranislar.test.tsx).
//
// Sahte mağaza, kanıttaki davranışı taklit eder: /order açılışı ödeme seçimini sıfırlar; havale siparişi mağazanın
// seçili ödemesi havale değilse ya da banka hesabı yoksa status 0 döner. Bütün veriler uydurma.

const g = globalThis as unknown as Record<string, unknown>;
const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null, inChatOrder: true };
const ADDRESS = { ID: '11', TITLE: 'Ev', TOWN: 'Kadıköy', CITY: 'İstanbul', FULLNAME: 'Deneme Kişi', ADDRESS: 'Lale Sokak No 7', MOBILE_PHONE: '5321234547', STATUSDELIVERY: '1' };
const BANK_A = { ID: '1', NAME: 'Örnek Bankası', BRANCH: 'Merkez Şube', ACCOUNT_OWNER: 'Örnek Mağaza Ltd.', ACCOUNT_NUMBER: '1234567', IBAN: 'TR00 0000 0000 0000 0000 0012 34', CURRENCY: 'TL', SELECTED: '0' };
const BANK_B = { ID: '2', NAME: 'Deneme Katılım', BRANCH: 'Kadıköy Şube', ACCOUNT_OWNER: 'Örnek Mağaza Ltd.', ACCOUNT_NUMBER: '7654321', IBAN: 'TR00 0000 0000 0000 0000 0056 78', CURRENCY: 'TL', SELECTED: '0' };
const CONFIRM = 'Siparişi onayla (ödeme yükümlülüğü doğar)';
const AGREEMENT = '<p>Madde 1 — Taraflar: satıcı ve alıcı. Madde 2 — Konu: siparişteki ürünler ve teslimat koşulları.</p>';

type Call = { method: string; url: string; form: Record<string, string> };
let calls: Call[] = [];
let rendered: Rendered | null = null;

function storeJson(body: unknown): Response {
  return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
}

function paymentTypes(banks: unknown[]) {
  return {
    PAYMENT_LIST: [
      { ID: '-1', NAME: 'Havale / EFT', OPTIONS: [], STATUS: true, SERVICEAMOUNTRAW: -27 },
      { ID: '-3', NAME: 'Kapıda Ödeme', OPTIONS: [{ ID: '-1', NAME: 'Nakit', DEFAULT_VALUE: '1' }, { ID: '-2', NAME: 'Kredi Kartı', DEFAULT_VALUE: '0' }], STATUS: true, SERVICEAMOUNTRAW: 19.9 },
      { ID: '-13', NAME: 'iyzico ile Öde', OPTIONS: [], STATUS: false, MESSAGE: 'Geçersiz imza' },
    ],
    BANK_LIST: banks,
  };
}

// Mağazanın sahte uçları. server.payment: mağazanın seçili ödeme yöntemi (setPaymentTitleFromTab yazar, /order açılışı sıfırlar).
function stubStore(banks: unknown[]) {
  const server = { payment: '0' };
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      const u = String(url);
      if (u.startsWith(CONFIG.apiBase)) {
        if (u.endsWith('/api/widget/recommendations')) return json({ platform: 'tsoft', products: [], features: { in_chat_order: true } });
        if (u.endsWith('/api/widget/events')) return json({});
        const message = (JSON.parse(String(init?.body)) as { message: string }).message;
        const start = message === 'siparişi tamamla';
        return json({ conversation_id: 1, products: [], platform: 'tsoft', reply: start ? 'Siparişini birlikte hazırlayalım.' : 'Tamam.', actions: start ? [{ type: 'start_checkout' }] : [], features: { in_chat_order: true } });
      }
      const form: Record<string, string> = {};
      if (init?.body instanceof FormData) init.body.forEach((value, key) => (form[key] = String(value)));
      calls.push({ method: init?.method ?? 'GET', url: u, form });

      if (u === '/order') {
        server.payment = '0';
        return new Response('<html><input type="hidden" id="checkoutCSRFToken" value="tok-uydurma"></html>', { status: 200 });
      }
      if (u.startsWith('/srv/service/cart/load')) return storeJson({ PRODUCTS: [{ ID: '779', CART_ID: 0, TITLE: 'Örnek Mont', COUNT: 1, PRICE_TOTAL: 2700 }], PRICE_CART: 2700, PRICE_GENERAL: 2700 });
      if (u.startsWith('/srv/service/cart/add-to-cart/')) return storeJson({ status: 1, totalQuantity: 1, totalPrice: '2.700,00' });
      if (u.startsWith('/srv/service/personalization/get')) return storeJson({});
      if (u.startsWith('/srv/service/address/get-list/member')) return storeJson({ ADDRESSES: [ADDRESS] });
      if (u.startsWith('/srv/service/order-v5/get-address-list/')) return storeJson({ status: 1 });
      if (u.startsWith('/srv/service/order-v5/set-address/both/')) return storeJson({ status: 1 });
      if (u.startsWith('/srv/service/order-v5/get-cargo-companies/')) return storeJson({ CARGO_COMPANY_LIST: [{ ID: '4', TITLE: 'Aras Kargo', RAWISDEFAULT: true, RAWTOTAL: 0 }] });
      if (u.startsWith('/srv/service/order-v5/get-payment-types/')) return storeJson(paymentTypes(banks));
      if (u.startsWith('/srv/service/order-v5/setPaymentTitleFromTab/')) {
        server.payment = decodeURIComponent(u.split('/setPaymentTitleFromTab/')[1].split('?')[0]);
        return storeJson({ status: 1 });
      }
      if (u.startsWith('/srv/service/order-v5/get-summary/')) {
        return storeJson({ AMOUNTS: { TOTAL: 2700, CARGO_TOTAL: 0 }, PAYMENT: { ID: Number(server.payment), SUBID: 0, NAME: null }, PERMISSIONS: {} });
      }
      if (u.startsWith('/srv/service/order-v5/get-preliminary-information-form') || u.startsWith('/srv/service/order-v5/get-distance-agreement')) {
        return new Response(AGREEMENT, { status: 200 });
      }
      if (u.startsWith('/srv/service/order-v5/next-order/')) return storeJson({ status: 1 });
      if (u.startsWith('/srv/service/order-v5/checkout')) {
        const bankOk = form.paymentId !== '-1' || banks.some((bank) => (bank as { ID: string }).ID === form.paymentSubId);
        const ok = form.csrf === 'tok-uydurma' && bankOk && (form.paymentId !== '-1' || server.payment === '-1');
        return storeJson(ok ? { status: 1 } : { status: 0 });
      }
      if (u.startsWith('/srv/service/order-v5/step/approve')) return storeJson({ status: 1, orderData: JSON.stringify({ transaction: 'TS900001' }) });
      throw new Error(`Beklenmeyen istek: ${u}`);
    }),
  );
  return server;
}

beforeEach(() => {
  calls = [];
  window.sessionStorage.clear();
  window.localStorage.clear();
  window.history.replaceState(null, '', '/');
  resetOrderFailureLogForTest();
  resetOrderDiagnosticsForTest();
  g.LANGUAGE = 'tr';
  g.PAGE_LINK = { ORDER: 'order', CART: 'sepet', CUSTOMER_ORDER_LIST: 'uye-siparisleri' };
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  for (const name of ['LANGUAGE', 'PAGE_LINK', 'MEMBER_INFO', 'CART_COUNT', 'CART_TOTAL']) delete g[name];
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const choice = (container: HTMLElement, start: string) => [...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith(start));
const requests = () => calls.map((c) => `${c.method} ${c.url.replace('?language=tr', '')}`);

// Sipariş kartı: Özet → adres → telefon → (tek kargo kendiliğinden) → ödeme yöntemi.
async function toPayment(): Promise<HTMLElement> {
  g.MEMBER_INFO = { ID: '55', FIRST_NAME: 'Deneme' };
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
  rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
  const { container } = rendered;
  await flush(8);
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, 'siparişi tamamla');
  await click(button(container, 'Gönder'));
  await flush(10);
  await click(button(container, 'Devam et'));
  await flush();
  await click(choice(container, 'Ev')!);
  await flush(10);
  await click(button(container, 'Evet'));
  await flush(10);
  return container;
}

async function confirmOrder(container: HTMLElement) {
  await flush(10);
  await click(container.querySelector<HTMLInputElement>('.tc-agreement-check input')!);
  await act(async () => button(container, CONFIRM).click());
  await flush(12);
}

describe('H4 — havale / EFT ile sohbetten sipariş', () => {
  it('havale, tek hesap: hesap kendiliğinden seçilir ve kartta görünür → onay → sipariş sohbetten (paymentSubId = hesap)', async () => {
    stubStore([{ ...BANK_A, SELECTED: '0' }]);
    const container = await toPayment();
    await click(choice(container, 'Havale / EFT')!);
    await flush(10);
    expect(container.textContent).toContain('Havale / EFT · Örnek Bankası');

    await confirmOrder(container);

    expect(container.textContent).toContain('Siparişin alındı');
    expect(container.textContent).toContain('TS900001');
    const checkout = calls.find((c) => c.url.startsWith('/srv/service/order-v5/checkout'))!;
    expect(checkout.form).toMatchObject({ paymentId: '-1', paymentSubId: '1', csrf: 'tok-uydurma' });
  });

  it('havale, iki hesap (seçili yok): müşteriye sorulur; seçilen hesap siparişe gider', async () => {
    stubStore([BANK_A, BANK_B]);
    const container = await toPayment();
    await click(choice(container, 'Havale / EFT')!);
    await flush(10);
    expect(container.textContent).toContain('Havale / EFT: hangi hesaba ödeyeceksin?');
    expect(choice(container, 'Örnek Bankası · Merkez Şube · …1234')).toBeDefined();
    await click(choice(container, 'Deneme Katılım')!);
    await flush(10);
    expect(container.textContent).toContain('Havale / EFT · Deneme Katılım · Kadıköy Şube · …5678');

    await confirmOrder(container);

    expect(container.textContent).toContain('Siparişin alındı');
    expect(calls.find((c) => c.url.startsWith('/srv/service/order-v5/checkout'))!.form).toMatchObject({ paymentId: '-1', paymentSubId: '2' });
  });

  it('kapıda ödeme: bugünkü gibi (alt seçenek sorulur, sipariş sohbetten)', async () => {
    stubStore([BANK_A]);
    const container = await toPayment();
    await click(choice(container, 'Kapıda Ödeme')!);
    await flush();
    await click(choice(container, 'Nakit')!);
    await flush(10);

    await confirmOrder(container);

    expect(container.textContent).toContain('Siparişin alındı');
    expect(calls.find((c) => c.url.startsWith('/srv/service/order-v5/checkout'))!.form).toMatchObject({ paymentId: '-3', paymentSubId: '-1' });
  });

  it('D1: STATUS false olan yöntem (iyzico "Geçersiz imza") de listelenir — ödeme sayfasındaki türlerin aynısı', async () => {
    const list = parsePaymentList(paymentTypes([BANK_A]));
    expect(list?.choices.map((item) => item.id)).toEqual(['-1', '-3', '-13']);

    stubStore([BANK_A]);
    const container = await toPayment();
    expect(choice(container, 'Havale / EFT')).toBeDefined();
    expect(choice(container, 'iyzico ile Öde')).toBeDefined();
  });

  it('banka hesapları: SELECTED olan kendiliğinden; tek hesap kendiliğinden; birden çok ve seçili yoksa seçenek', () => {
    const selected = parsePaymentList(paymentTypes([BANK_A, { ...BANK_B, SELECTED: '1' }]))!.choices[0];
    expect(selected.bank?.bank).toBe('Deneme Katılım');
    expect(selected.options).toBeUndefined();
    expect(parsePaymentList(paymentTypes([BANK_A]))!.choices[0].bank).toMatchObject({ bank: 'Örnek Bankası', branch: 'Merkez Şube', owner: 'Örnek Mağaza Ltd.', iban: 'TR00 0000 0000 0000 0000 0012 34' });
    expect(parsePaymentList(paymentTypes([BANK_A, BANK_B]))!.choices[0].options?.map((option) => option.id)).toEqual(['1', '2']);
  });
});

describe('H4 — tazeleme ödeme seçimini sıfırlamaz (adaptör)', () => {
  it('anahtar seçimden önceki açılıştan: ödeme seçildikten sonra /order yeniden açılmaz', async () => {
    const server = stubStore([BANK_A]);
    const checkout = createTsoftCheckout();
    markOrderSessionStale();
    expect(await checkout.setAddress('11')).toEqual({ ok: true });
    expect(await checkout.setShipping('4')).toEqual({ ok: true });
    expect(await checkout.setPayment('-1')).toEqual({ ok: true });
    const chosenAt = calls.length;

    const result = await checkout.placeOrder!({ paymentId: '-1', optionId: null });

    expect(result).toMatchObject({ status: 'ok', orderNumber: 'TS900001' });
    expect(requests().slice(chosenAt)).not.toContain('GET /order');
    expect(server.payment).toBe('-1');
    expect(calls.find((c) => c.url.startsWith('/srv/service/order-v5/checkout'))!.form).toMatchObject({ csrf: 'tok-uydurma', paymentSubId: '1' });
  });

  it('anahtar yoksa ödeme sayfası açılır ve temanın sırası yeniden uygulanır (kargo → ödeme → özet), sonra sipariş', async () => {
    stubStore([BANK_A]);
    const checkout = createTsoftCheckout();
    expect(await checkout.setAddress('11')).toEqual({ ok: true });
    expect(await checkout.setShipping('4')).toEqual({ ok: true });
    expect(await checkout.setPayment('-1')).toEqual({ ok: true });
    const chosenAt = calls.length;

    const result = await checkout.placeOrder!({ paymentId: '-1', optionId: null });

    expect(result).toMatchObject({ status: 'ok', orderNumber: 'TS900001' });
    expect(requests().slice(chosenAt)).toEqual([
      'GET /order',
      'GET /srv/service/order-v5/get-summary/',
      'GET /srv/service/order-v5/get-address-list/',
      'GET /srv/service/order-v5/get-payment-types/4',
      'GET /srv/service/order-v5/setPaymentTitleFromTab/-1',
      'GET /srv/service/order-v5/get-summary/',
      'GET /srv/service/order-v5/next-order/payment',
      'GET /srv/service/order-v5/next-order/approve',
      'POST /srv/service/order-v5/checkout',
      'GET /srv/service/order-v5/step/approve',
    ]);
  });

  it('yeniden uygulamadan sonra özet başka bir ödeme gösteriyorsa sipariş verilmez; teşhis satırı', async () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => {});
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    const server = stubStore([BANK_A]);
    const checkout = createTsoftCheckout();
    await checkout.setAddress('11');
    await checkout.setShipping('4');
    await checkout.setPayment('-1');
    // Mağaza ödeme seçimini kabul etmiyor (özette hâlâ 0).
    const fetchMock = globalThis.fetch as unknown as ReturnType<typeof vi.fn>;
    const original = fetchMock.getMockImplementation()!;
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      const response = await original(url, init);
      if (String(url).startsWith('/srv/service/order-v5/setPaymentTitleFromTab/')) server.payment = '0';
      return response;
    });

    const result = await checkout.placeOrder!({ paymentId: '-1', optionId: null });

    expect(result).toEqual({ status: 'site', message: 'Sipariş burada tamamlanamadı; ödeme sayfasında devam edebilirsin.', url: '/order' });
    expect(calls.some((c) => c.url.startsWith('/srv/service/order-v5/checkout'))).toBe(false);
    expect(error).toHaveBeenCalledTimes(1);
    expect(String(error.mock.calls[0][0])).toContain('| adım: ödeme seçimi | HTTP 200 |');
  });
});
