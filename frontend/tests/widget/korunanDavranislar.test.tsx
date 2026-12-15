import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { resetOrderDiagnosticsForTest } from '../../src/widget/checkout/orderDiagnostics';
import { navigation } from '../../src/widget/flows/navigation';
import { resetOrderFailureLogForTest } from '../../src/widget/platforms/tsoft/placeOrder';
import { button, click, flush, type Rendered } from './support/dom';
import { BANK_A, choiceButton, confirmOrder, openCardToPayment, stubStore } from './support/tsoftOrderStore';

// Korunacak davranışlar (STATE.md → "Korunacak davranışlar"; Gizem'in demo mağazada elle onayladıkları, 2026-12-15).
// Kural (Gizem, kalıcı): elle onaylanan her davranış listeye yazılır ve testle kilitlenir; bir talimat bunlardan birini
// bozacaksa uygulanmaz, raporlanır. Bu dosya listede başka testle kilitlenmemiş olanları toplar:
//   - D1: kart ödeme sayfasındaki türlerin aynısını gösterir — iyzico (STATUS false) dahil; seçilince ödeme sayfasına.
//   - Kapıda ödeme (nakit) ile sohbetten sipariş: onay kutusu → sipariş → numaralı mesaj + Siparişlerim.
//   - Havale / EFT ile sohbetten sipariş: banka hesabı kendiliğinden seçilir, kartta ve mesajda hesap / IBAN satırları.
//   - Sepet kilidi yok: ödeme süreci başladıktan sonra sitenin sepeti değişse de sipariş mağazanın güncel sepetiyle verilir.
// Sahte T-Soft mağazası (support/tsoftOrderStore.tsx); mağazaya istek atılmaz, veriler uydurma.

const g = globalThis as unknown as Record<string, unknown>;
let rendered: Rendered | null = null;

beforeEach(() => {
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
  for (const name of ['LANGUAGE', 'PAGE_LINK', 'MEMBER_INFO']) delete g[name];
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const lastAssistant = (container: HTMLElement) => [...container.querySelectorAll('.tc-message-assistant')].at(-1)?.textContent ?? '';
const ordersLink = (container: HTMLElement) =>
  [...container.querySelectorAll<HTMLAnchorElement>('a.tc-cart-link')].filter((a) => a.textContent === 'Siparişlerim').at(-1);

describe('Korunacak davranışlar — sohbetten sipariş (T-Soft)', () => {
  it('D1: iyzico (STATUS false) kartta görünür → seçilince ödeme sayfasına yönlendirme; sohbette sipariş verilmez', async () => {
    const server = stubStore();
    rendered = await openCardToPayment();
    const { container } = rendered;

    expect(choiceButton(container, 'iyzico ile Öde')).toBeDefined();
    await click(choiceButton(container, 'iyzico ile Öde')!);
    await flush(10);

    expect(container.textContent).toContain('ödeme sayfasında');
    expect(container.querySelector('.tc-agreement-check')).toBeNull();
    await click(button(container, 'Siparişi tamamla'));
    await flush(5);

    expect(navigation.go).toHaveBeenCalledWith('/order');
    expect(server.calls.some((call) => call.url.startsWith('/srv/service/order-v5/checkout'))).toBe(false);
  });

  it('kapıda ödeme (nakit): onay kutusu → sipariş → numaralı mesaj ve Siparişlerim bağlantısı', async () => {
    const server = stubStore();
    rendered = await openCardToPayment();
    const { container } = rendered;
    await click(choiceButton(container, 'Kapıda Ödeme')!);
    await click(choiceButton(container, 'Nakit')!);
    await confirmOrder(container);

    expect(server.calls.find((call) => call.url.startsWith('/srv/service/order-v5/checkout'))!.form).toMatchObject({ paymentId: '-3', paymentSubId: '-1' });
    expect(lastAssistant(container)).toContain('Siparişin alındı, teşekkürler! Sipariş numaran: TS900001.');
    expect(ordersLink(container)?.getAttribute('href')).toBe('/uye-siparisleri');
  });

  it('havale / EFT: tek hesap kendiliğinden seçilir; kartta ve başarı mesajında hesap ve IBAN satırları', async () => {
    const server = stubStore({ banks: [BANK_A] });
    rendered = await openCardToPayment();
    const { container } = rendered;
    await click(choiceButton(container, 'Havale / EFT')!);
    await flush(10);

    const bank = container.querySelector('.tc-bank')!;
    expect(bank.textContent).toContain('Örnek Bankası');
    expect(bank.textContent).toContain('TR00 0000 0000 0000 0000 0012 34');
    await confirmOrder(container);

    expect(server.calls.find((call) => call.url.startsWith('/srv/service/order-v5/checkout'))!.form).toMatchObject({ paymentId: '-1', paymentSubId: '1' });
    expect(lastAssistant(container)).toContain('IBAN: TR00 0000 0000 0000 0000 0012 34');
    expect(lastAssistant(container)).toContain('Ödemenin açıklamasına sipariş numaranı (TS900001) yazmayı unutma.');
    expect(ordersLink(container)).toBeDefined();
  });

  it('sepet kilidi yok: ödeme adımındayken sitenin sepeti değişir → sipariş verilir, onay isteği ürün satırı taşımaz', async () => {
    let products = [{ ID: '779', CART_ID: 0, TITLE: 'Örnek Mont', COUNT: 1, PRICE_TOTAL: 2700 }];
    const server = stubStore({
      answers: {
        '/srv/service/cart/load': () =>
          new Response(JSON.stringify({ PRODUCTS: products, PRICE_CART: 2700 * products.length, PRICE_GENERAL: 2700 * products.length }), { status: 200 }),
      },
    });
    rendered = await openCardToPayment();
    const { container } = rendered;

    // Müşteri sitenin sepetinden ürün ekler (mağazanın sepeti değişir; widget bundan haberdar olmayabilir).
    products = [...products, { ID: '780', CART_ID: 1, TITLE: 'Örnek Bere', COUNT: 1, PRICE_TOTAL: 2700 }];
    await click(choiceButton(container, 'Kapıda Ödeme')!);
    await click(choiceButton(container, 'Nakit')!);
    await confirmOrder(container);

    const checkout = server.calls.find((call) => call.url.startsWith('/srv/service/order-v5/checkout'))!;
    expect(Object.keys(checkout.form).some((key) => /product|cart|line|urun/i.test(key))).toBe(false);
    expect(lastAssistant(container)).toContain('Siparişin alındı');
    expect(container.textContent).not.toContain('Sepet ödeme adımında');
  });
});
