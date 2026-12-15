import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { resetOrderDiagnosticsForTest } from '../../src/widget/checkout/orderDiagnostics';
import { navigation } from '../../src/widget/flows/navigation';
import { orderSuccessText } from '../../src/widget/flows/useFlows';
import { tsoftSuccessText } from '../../src/widget/platforms/tsoft/orderSuccess';
import { resetOrderFailureLogForTest } from '../../src/widget/platforms/tsoft/placeOrder';
import WidgetChat from '../../src/widget/WidgetChat';
import { click, flush, json, render, type Rendered } from './support/dom';
import { BANK_A, CONFIG, choiceButton, confirmOrder, openCardToPayment, stubStore } from './support/tsoftOrderStore';

// H5 (2026-12-15, Gizem): sohbetteki başarı mesajı mağazanın metniyle — seçilen yöntemin SUCCESSDECLERATION'ı (HTML;
// %AD% %SOYAD% %SIPARIS_NO% %TOPLAM_FIYAT% %EXCHANGE_BIRIM%): sipariş no / toplam / para birimi doldurulur, ad soyad ve
// "Sayın" hitabı çıkarılır, düz metin; Siparişlerim bağlantısı kalır; metin yoksa bugünkü mesaj. Havalede altında hesap
// (IBAN) ve "açıklamaya sipariş numarası" hatırlatması. Ödeme sayfasından verilen siparişte başarı sayfasında
// (/order/approve) da aynı mesaj (K4: önceden hiç yoktu). Aynı sipariş için bir kez; mesaj yalnız widget'ta. Veriler uydurma.

const g = globalThis as unknown as Record<string, unknown>;
const HAVALE_SUCCESS =
  '<p>Sayın <b>%AD% %SOYAD%</b>,</p><p>%SIPARIS_NO% numaralı siparişiniz alındı.</p><p>Toplam <strong>%TOPLAM_FIYAT% %EXCHANGE_BIRIM%</strong> tutarı 3 iş günü içinde hesabımıza gönderiniz.</p>';
const KAPIDA_SUCCESS = '<div>Sayın %AD% %SOYAD%, siparişiniz (%SIPARIS_NO%) hazırlanıyor. Ödemeyi teslimatta yapacaksınız.</div>';
const PAYMENTS = [
  { ID: '-1', NAME: 'Havale / EFT', OPTIONS: [], STATUS: true, SUCCESSDECLERATION: HAVALE_SUCCESS },
  { ID: '-3', NAME: 'Kapıda Ödeme', OPTIONS: [{ ID: '-1', NAME: 'Nakit', DEFAULT_VALUE: '1' }], STATUS: true, SUCCESSDECLERATION: KAPIDA_SUCCESS },
];
const HAVALE_TEXT = 'TS900001 numaralı siparişiniz alındı.\nToplam 2.700,00 TL tutarı 3 iş günü içinde hesabımıza gönderiniz.';
const BANK_LINES = 'Havale hesabı: Örnek Bankası · Merkez Şube\nAlıcı: Örnek Mağaza Ltd.\nIBAN: TR00 0000 0000 0000 0000 0012 34\nÖdemenin açıklamasına sipariş numaranı (TS900001) yazmayı unutma.';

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
  for (const name of ['LANGUAGE', 'PAGE_LINK', 'MEMBER_INFO', 'CART_COUNT', 'CART_TOTAL', 'BLOCK_JS', 'callbacks', 'PAGE_TYPE']) delete g[name];
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const assistantTexts = (container: HTMLElement) => [...container.querySelectorAll('.tc-message-assistant')].map((element) => element.textContent ?? '');

describe('H5 — başarı metni (mağazanın SUCCESSDECLERATION şablonu)', () => {
  it('yer tutucular doldurulur; ad, soyad ve "Sayın" hitabı çıkarılır; düz metin', () => {
    expect(tsoftSuccessText(HAVALE_SUCCESS, { orderNumber: 'TS900001', total: 2700, currency: null })).toBe(HAVALE_TEXT);
    expect(tsoftSuccessText(KAPIDA_SUCCESS, { orderNumber: 'TS900002', total: null, currency: null })).toBe('Siparişiniz (TS900002) hazırlanıyor. Ödemeyi teslimatta yapacaksınız.');
  });

  it('toplam bilinmiyorsa o satır atılır; sipariş numarası yoksa ya da şablon yoksa null (bugünkü mesaj)', () => {
    expect(tsoftSuccessText(HAVALE_SUCCESS, { orderNumber: 'TS900001', total: null, currency: null })).toBe('TS900001 numaralı siparişiniz alındı.');
    expect(tsoftSuccessText(HAVALE_SUCCESS, { orderNumber: null, total: 2700, currency: null })).toBeNull();
    expect(tsoftSuccessText(undefined, { orderNumber: 'TS900001', total: 2700, currency: null })).toBeNull();
    expect(orderSuccessText({ orderNumber: 'TS900001', message: null, bank: null })).toBe(
      'Siparişin alındı, teşekkürler! Sipariş numaran: TS900001. Durumunu "Siparişlerim" sayfasından takip edebilirsin.',
    );
  });
});

describe('H5 — sohbetten verilen sipariş', () => {
  it('havale: mağazanın metni + hesap + açıklama hatırlatması; Siparişlerim; ad yok, backend\'e gitmez', async () => {
    stubStore({ banks: [BANK_A], payments: PAYMENTS });
    const fetchMock = globalThis.fetch as unknown as ReturnType<typeof vi.fn>;
    rendered = await openCardToPayment();
    const { container } = rendered;
    await click(choiceButton(container, 'Havale / EFT')!);
    await confirmOrder(container);

    const last = [...container.querySelectorAll('.tc-message-assistant')].at(-1)!;
    expect(last.textContent).toContain(`${HAVALE_TEXT}\n\n${BANK_LINES}`);
    const orders = [...container.querySelectorAll<HTMLAnchorElement>('a.tc-cart-link')].filter((a) => a.textContent === 'Siparişlerim');
    expect(orders.at(-1)?.getAttribute('href')).toBe('/uye-siparisleri');
    expect(last.textContent).not.toContain('Sayın');
    expect(last.textContent).not.toContain('%');
    const backend = fetchMock.mock.calls.filter(([url]) => String(url).startsWith(CONFIG.apiBase)).map(([, init]) => String((init as RequestInit | undefined)?.body ?? ''));
    expect(backend.some((body) => body.includes('numaralı siparişiniz'))).toBe(false);
  });

  it('mağazanın metni yoksa bugünkü mesaj', async () => {
    stubStore({ banks: [BANK_A] });
    rendered = await openCardToPayment();
    const { container } = rendered;
    await click(choiceButton(container, 'Kapıda Ödeme')!);
    await click(choiceButton(container, 'Nakit')!);
    await confirmOrder(container);
    expect(assistantTexts(container).at(-1)).toContain('Siparişin alındı, teşekkürler! Sipariş numaran: TS900001.');
  });
});

describe('H5 — başarı sayfası (sipariş ödeme sayfasından verildi)', () => {
  function stubBackend() {
    vi.spyOn(navigation, 'reload').mockImplementation(() => {});
    vi.spyOn(navigation, 'go').mockImplementation(() => {});
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string) => {
        if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'tsoft', products: [] });
        if (String(url).endsWith('/api/widget/events')) return json({});
        throw new Error(`Beklenmeyen istek: ${url}`);
      }),
    );
  }

  function themeApp(withOrder: boolean) {
    return {
      paymentId: '-1',
      PAYMENT: { ID: '-1', NAME: 'Havale / EFT', SUCCESSDECLERATION: HAVALE_SUCCESS, SELECT_OPTION: '1' },
      paymentList: [],
      bankList: [BANK_A],
      approve: withOrder ? { status: 1, orderData: { transaction: 'TS900001', total: '2700.00', products: [] } } : {},
    };
  }

  it('sayfa yüklendiğinde onay okunmuşsa: mesaj bir kez; yenilemede tekrar yok', async () => {
    stubBackend();
    window.history.replaceState(null, '', '/order/approve');
    g.BLOCK_JS = { _ORDER: themeApp(true) };
    g.callbacks = { order: { approve: [] } };

    rendered = await render(<WidgetChat config={CONFIG} initialSession={{ conversationId: null, messages: [], open: true, platform: 'tsoft' }} />);
    await flush(10);
    const texts = assistantTexts(rendered.container).filter((text) => text.includes('TS900001'));
    expect(texts).toEqual([`${HAVALE_TEXT}\n\n${BANK_LINES}`]);
    expect([...rendered.container.querySelectorAll('a.tc-cart-link')].some((a) => a.textContent === 'Siparişlerim')).toBe(true);
    rendered.unmount();

    rendered = await render(<WidgetChat config={CONFIG} initialSession={{ conversationId: null, messages: [], open: true, platform: 'tsoft' }} />);
    await flush(10);
    expect(assistantTexts(rendered.container).filter((text) => text.includes('TS900001'))).toEqual([]);
  });

  it('ödeme sayfasında sipariş tamamlanınca temanın onay kancasından (sayfa yenilenmeden)', async () => {
    stubBackend();
    window.history.replaceState(null, '', '/order');
    const app = themeApp(false);
    const approveHooks: ((data: unknown) => void)[] = [];
    g.BLOCK_JS = { _ORDER: app };
    g.callbacks = { order: { approve: approveHooks } };

    rendered = await render(<WidgetChat config={CONFIG} initialSession={{ conversationId: null, messages: [], open: true, platform: 'tsoft' }} />);
    await flush(10);
    expect(assistantTexts(rendered.container).some((text) => text.includes('TS900001'))).toBe(false);

    // Temanın getApproveRequest'i: PAGE_TYPE, onay verisi, kancalar.
    g.PAGE_TYPE = 'approve';
    app.approve = { status: 1, orderData: { transaction: 'TS900001', total: '2700.00', products: [] } };
    for (const hook of approveHooks) hook(app.approve.orderData);
    await flush(10);

    expect(assistantTexts(rendered.container).filter((text) => text.includes('TS900001'))).toHaveLength(1);
    expect(JSON.stringify({ ...window.sessionStorage })).not.toContain('TS900001numaralı');
  });

  it('sohbetten verilen sipariş başarı sayfasında ikinci kez gösterilmez', async () => {
    stubStore({ banks: [BANK_A], payments: PAYMENTS });
    rendered = await openCardToPayment();
    await click(choiceButton(rendered.container, 'Havale / EFT')!);
    await confirmOrder(rendered.container);
    rendered.unmount();

    stubBackend();
    window.history.replaceState(null, '', '/order/approve');
    g.BLOCK_JS = { _ORDER: themeApp(true) };
    g.callbacks = { order: { approve: [] } };
    rendered = await render(<WidgetChat config={CONFIG} initialSession={{ conversationId: null, messages: [], open: true, platform: 'tsoft' }} />);
    await flush(10);
    expect(assistantTexts(rendered.container).filter((text) => text.includes('TS900001'))).toEqual([]);
  });
});
