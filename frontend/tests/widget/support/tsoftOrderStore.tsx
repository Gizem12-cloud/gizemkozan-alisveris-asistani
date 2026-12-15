import { act } from 'react';
import { vi } from 'vitest';
import { navigation } from '../../../src/widget/flows/navigation';
import WidgetChat from '../../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './dom';

// Sohbetten sipariş testleri (H4-H7, 2026-12-15) için sahte T-Soft mağazası ve sipariş kartı yardımcıları. Mağazaya
// ASLA istek atılmaz: fetch sahte, beklenmeyen her istek hata verir. Bütün veriler uydurma.
//
// Sahte mağaza demo mağazadaki kanıtı taklit eder: /order açılışı mağazanın ödeme seçimini sıfırlar
// (server.payment = '0'); havale siparişi, mağazanın seçili ödemesi havale değilse ya da banka hesabı yoksa status 0.

export const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
export const EMPTY_SESSION = { conversationId: null, messages: [], open: true, platform: null, inChatOrder: true };
export const CONFIRM = 'Siparişi onayla (ödeme yükümlülüğü doğar)';
export const ADDRESS = { ID: '11', TITLE: 'Ev', TOWN: 'Kadıköy', CITY: 'İstanbul', FULLNAME: 'Deneme Kişi', ADDRESS: 'Lale Sokak No 7', MOBILE_PHONE: '5321234547', STATUSDELIVERY: '1' };
export const BANK_A = { ID: '1', NAME: 'Örnek Bankası', BRANCH: 'Merkez Şube', ACCOUNT_OWNER: 'Örnek Mağaza Ltd.', ACCOUNT_NUMBER: '1234567', IBAN: 'TR00 0000 0000 0000 0000 0012 34', CURRENCY: 'TL', SELECTED: '0' };
export const BANK_B = { ID: '2', NAME: 'Deneme Katılım', BRANCH: 'Kadıköy Şube', ACCOUNT_OWNER: 'Örnek Mağaza Ltd.', ACCOUNT_NUMBER: '7654321', IBAN: 'TR00 0000 0000 0000 0000 0056 78', CURRENCY: 'TL', SELECTED: '0' };
const AGREEMENT = '<p>Madde 1 — Taraflar: satıcı ve alıcı. Madde 2 — Konu: siparişteki ürünler ve teslimat koşulları.</p>';

export type StoreCall = { method: string; url: string; form: Record<string, string> };
export type FakeServer = { payment: string; calls: StoreCall[] };
// answers: URL başı → cevap (varsayılanların önüne geçer).
export type StoreOptions = { banks?: unknown[]; payments?: Record<string, unknown>[]; answers?: Record<string, (form: Record<string, string>) => Response | Promise<Response>> };

export function storeJson(body: unknown): Response {
  return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
}

export function paymentTypes(banks: unknown[], payments?: Record<string, unknown>[]) {
  return {
    PAYMENT_LIST: payments ?? [
      { ID: '-1', NAME: 'Havale / EFT', OPTIONS: [], STATUS: true, SERVICEAMOUNTRAW: -27 },
      { ID: '-3', NAME: 'Kapıda Ödeme', OPTIONS: [{ ID: '-1', NAME: 'Nakit', DEFAULT_VALUE: '1' }, { ID: '-2', NAME: 'Kredi Kartı', DEFAULT_VALUE: '0' }], STATUS: true, SERVICEAMOUNTRAW: 19.9 },
      { ID: '-13', NAME: 'iyzico ile Öde', OPTIONS: [], STATUS: false, MESSAGE: 'Geçersiz imza' },
    ],
    BANK_LIST: banks,
  };
}

export function stubStore(options: StoreOptions = {}): FakeServer {
  const banks = options.banks ?? [BANK_A];
  const server: FakeServer = { payment: '0', calls: [] };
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
      server.calls.push({ method: init?.method ?? 'GET', url: u, form });

      const own = Object.keys(options.answers ?? {}).find((prefix) => u.startsWith(prefix));
      if (own) return options.answers![own](form);

      if (u === '/order') {
        server.payment = '0';
        return new Response('<html><input type="hidden" id="checkoutCSRFToken" value="tok-uydurma"></html>', { status: 200 });
      }
      if (u.startsWith('/srv/service/cart/load')) return storeJson({ PRODUCTS: [{ ID: '779', CART_ID: 0, TITLE: 'Örnek Mont', COUNT: 1, PRICE_TOTAL: 2700 }], PRICE_CART: 2700, PRICE_GENERAL: 2700 });
      if (u.startsWith('/srv/service/personalization/get')) return storeJson({});
      if (u.startsWith('/srv/service/address/get-list/member')) return storeJson({ ADDRESSES: [ADDRESS] });
      if (u.startsWith('/srv/service/order-v5/get-address-list/')) return storeJson({ status: 1 });
      if (u.startsWith('/srv/service/order-v5/set-address/both/')) return storeJson({ status: 1 });
      if (u.startsWith('/srv/service/order-v5/get-cargo-companies/')) return storeJson({ CARGO_COMPANY_LIST: [{ ID: '4', TITLE: 'Aras Kargo', RAWISDEFAULT: true, RAWTOTAL: 0 }] });
      if (u.startsWith('/srv/service/order-v5/get-payment-types/')) return storeJson(paymentTypes(banks, options.payments));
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

export const choiceButton = (container: HTMLElement, start: string) =>
  [...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith(start));

export async function sendMessage(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
  await flush(10);
}

// Sipariş kartı: Özet → adres → telefon → (tek kargo kendiliğinden) → ödeme yöntemleri. MEMBER_INFO: üye girişli.
export async function openCardToPayment(session: Record<string, unknown> = EMPTY_SESSION): Promise<Rendered> {
  (globalThis as Record<string, unknown>).MEMBER_INFO = { ID: '55', FIRST_NAME: 'Deneme' };
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
  const rendered = await render(<WidgetChat config={CONFIG} initialSession={session as never} />);
  const { container } = rendered;
  await flush(8);
  await sendMessage(container, 'siparişi tamamla');
  await click(button(container, 'Devam et'));
  await flush();
  await click(choiceButton(container, 'Ev')!);
  await flush(10);
  await click(button(container, 'Evet'));
  await flush(10);
  return rendered;
}

export async function confirmOrder(container: HTMLElement) {
  await flush(10);
  await click(container.querySelector<HTMLInputElement>('.tc-agreement-check input')!);
  await act(async () => button(container, CONFIRM).click());
  await flush(12);
}
