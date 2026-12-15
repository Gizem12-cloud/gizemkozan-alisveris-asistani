import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { resetOrderDiagnosticsForTest } from '../../src/widget/checkout/orderDiagnostics';
import { paymentDescription } from '../../src/widget/platforms/tsoft/checkout';
import { resetOrderFailureLogForTest } from '../../src/widget/platforms/tsoft/placeOrder';
import { button, click, flush, type Rendered } from './support/dom';
import { BANK_A, CONFIG, choiceButton, openCardToPayment, stubStore } from './support/tsoftOrderStore';

// H6 (2026-12-15, Gizem): ödeme listesinde (get-payment-types → PAYMENT_LIST) her yöntemin sayfada gösterilen açıklaması
// DECLERATION (HTML) geliyor; kartta görünmüyordu. Seçilen yöntemin açıklaması düz metin olarak kartta; havalede seçilen
// hesap (banka, şube, alıcı, IBAN + kopyala). Açıklama müşterinin adını taşıyabilir: yalnız kartta — oturuma
// (sessionStorage), backend'e, konsola yazılmaz. Bütün veriler uydurma.

const g = globalThis as unknown as Record<string, unknown>;
const CUSTOMER = 'Zeynep Uydurmaoğlu';
const HAVALE_DECLERATION = `<div class="p-2"><p>Sayın <b>${CUSTOMER}</b>,</p><p>Havale ile ödeme tutarı: <strong>2.673,00 TL</strong></p><ol><li>Tutarı aşağıdaki hesaba gönderin.</li><li>Açıklamaya sipariş numaranızı yazın.</li></ol><p><i>Not: Ödemeniz 3 iş günü içinde ulaşmazsa sipariş iptal edilir.</i></p><script>console.log('tema')</script></div>`;
const KAPIDA_DECLERATION = '<p>Kapıda ödeme hizmet bedeli: <b>19,90 TL</b></p><p>Toplam: 2.719,90 TL</p>';
const PAYMENTS = [
  { ID: '-1', NAME: 'Havale / EFT', OPTIONS: [], STATUS: true, SERVICEAMOUNTRAW: -27, DECLERATION: HAVALE_DECLERATION },
  { ID: '-3', NAME: 'Kapıda Ödeme', OPTIONS: [{ ID: '-1', NAME: 'Nakit', DEFAULT_VALUE: '1' }, { ID: '-2', NAME: 'Kredi Kartı', DEFAULT_VALUE: '0' }], STATUS: true, DECLERATION: KAPIDA_DECLERATION },
  { ID: '-2', NAME: 'Kredi Kartı', OPTIONS: [], STATUS: true, DECLERATION: '<script>initCard()</script><div id="card-form"></div>' },
];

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
  for (const name of ['LANGUAGE', 'PAGE_LINK', 'MEMBER_INFO', 'CART_COUNT', 'CART_TOTAL']) delete g[name];
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('H6 — ödeme açıklaması ve havale hesabı kartta', () => {
  it('havale: mağazanın açıklaması düz metin (tutar, adımlar, not) ve seçilen hesap; IBAN kopyalanır', async () => {
    const writeText = vi.fn(async () => {});
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } });
    stubStore({ banks: [BANK_A], payments: PAYMENTS });
    rendered = await openCardToPayment();
    const { container } = rendered;
    await click(choiceButton(container, 'Havale / EFT')!);
    await flush(10);

    const description = container.querySelector('.tc-payment-description')!;
    expect(description.textContent).toBe(
      `Sayın ${CUSTOMER},\nHavale ile ödeme tutarı: 2.673,00 TL\nTutarı aşağıdaki hesaba gönderin.\nAçıklamaya sipariş numaranızı yazın.\n\nNot: Ödemeniz 3 iş günü içinde ulaşmazsa sipariş iptal edilir.`,
    );
    expect(description.innerHTML).not.toContain('<');
    const bank = container.querySelector('[aria-label="Havale hesabı"]')!.textContent;
    for (const part of ['Örnek Bankası', 'Merkez Şube', 'Örnek Mağaza Ltd.', 'TR00 0000 0000 0000 0000 0012 34']) expect(bank).toContain(part);

    await click(button(container, "IBAN'ı kopyala"));
    expect(writeText).toHaveBeenCalledWith('TR000000000000000000001234');
    expect(container.textContent).toContain('Kopyalandı');
  });

  it('kapıda ödeme: hizmet bedeli ve toplam mağazanın metniyle; banka hesabı yok', async () => {
    stubStore({ banks: [BANK_A], payments: PAYMENTS });
    rendered = await openCardToPayment();
    const { container } = rendered;
    await click(choiceButton(container, 'Kapıda Ödeme')!);
    await click(choiceButton(container, 'Nakit')!);
    await flush(10);

    expect(container.querySelector('.tc-payment-description')!.textContent).toBe('Kapıda ödeme hizmet bedeli: 19,90 TL\nToplam: 2.719,90 TL');
    expect(container.querySelector('[aria-label="Havale hesabı"]')).toBeNull();
  });

  it('müşterinin adı yalnız kartta: oturum kaydına, backend isteklerine, konsola gitmez', async () => {
    const logged: string[] = [];
    for (const level of ['log', 'info', 'warn', 'error'] as const) vi.spyOn(console, level).mockImplementation((...args: unknown[]) => void logged.push(args.map(String).join(' ')));
    const server = stubStore({ banks: [BANK_A], payments: PAYMENTS });
    const fetchMock = globalThis.fetch as unknown as ReturnType<typeof vi.fn>;
    rendered = await openCardToPayment();
    const { container } = rendered;
    await click(choiceButton(container, 'Havale / EFT')!);
    await flush(10);
    expect(container.textContent).toContain(CUSTOMER);

    const backend = fetchMock.mock.calls.filter(([url]) => String(url).startsWith(CONFIG.apiBase)).map(([, init]) => String((init as RequestInit | undefined)?.body ?? ''));
    const stored = JSON.stringify({ ...window.sessionStorage }) + JSON.stringify({ ...window.localStorage });
    for (const text of [...backend, stored, ...logged]) {
      expect(text).not.toContain('Zeynep');
      expect(text).not.toContain('Uydurmaoğlu');
    }
    expect(server.calls.length).toBeGreaterThan(0);
  });

  it('kart / ödeme kuruluşu açıklaması (betik) gösterilmez; boş ya da yalnız betik açıklama yok sayılır', () => {
    expect(paymentDescription('<script>initCard()</script><div></div>')).toBeNull();
    expect(paymentDescription(null)).toBeNull();
    expect(paymentDescription(`<p>${'a'.repeat(1500)}</p>`)!.length).toBe(1200);
  });
});
