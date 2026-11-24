import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { startPlatformPage } from '../../src/widget/platforms';
import {
  applyPaymentOption,
  pendingPaymentOption,
  rememberPaymentOption,
  resetPaymentOptionCarryOver,
  startPaymentOptionCarryOver,
} from '../../src/widget/platforms/tsoft/paymentOption';

// Widget'ta seçilen ödeme alt seçeneğinin (kapıda nakit / kart) T-Soft ödeme sayfasına taşınması (2026-11-23). Tema
// (block/_order.js) alt seçeneği sunucuya kaydetmiyor; ödeme sayfasında temanın sipariş uygulamasının (BLOCK_JS._ORDER)
// ödeme listesinde işaretlenir. Mağazaya istek atılmaz. 2026-11-24 (Gizem, madde 17): bir kez değil, ödeme sayfasının
// HER yüklenişinde ve tema listeyi her yeniden kurduğunda; müşteri sayfada değiştirirse saklanan güncellenir.

const g = globalThis as unknown as Record<string, unknown>;
const KEY = 'tsoftchat:payment-option';

// Temanın ödeme listesi (get-payment-types → PAYMENT_LIST; tema varsayılanı DEFAULT_VALUE'dan seçmiş).
function orderApp() {
  return {
    paymentId: '-3',
    paymentList: [
      { ID: '-1', NAME: 'Havale / EFT', OPTIONS: [] },
      { ID: '-3', NAME: 'Kapıda Ödeme', OPTIONS: [{ ID: 1, DEFAULT_VALUE: '1' }, { ID: 2, DEFAULT_VALUE: '0' }], SELECT_OPTION: 1 },
    ],
  };
}

function onOrderPage() {
  const block = document.createElement('div');
  block.dataset.toggle = 'order-page';
  document.body.appendChild(block);
}

beforeEach(() => {
  window.sessionStorage.clear();
  g.PAGE_TYPE = 'order';
  g.PAGE_LINK = { ORDER: 'order' };
});

afterEach(() => {
  resetPaymentOptionCarryOver();
  for (const name of ['PAGE_TYPE', 'PAGE_LINK', 'BLOCK_JS', 'callbacks']) delete g[name];
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('ödeme alt seçeneğinin ödeme sayfasına taşınması', () => {
  it('ödeme listesi yüklüyse hemen işaretlenir (temanın kendi değer tipiyle); kayıt sonraki yüklemeler için kalır; istek yok', () => {
    const fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
    const app = orderApp();
    g.BLOCK_JS = { _ORDER: app };
    onOrderPage();
    rememberPaymentOption({ payment: '-3', option: '2' });

    startPlatformPage();

    expect(app.paymentList[1].SELECT_OPTION).toBe(2);
    expect(pendingPaymentOption()).toEqual({ payment: '-3', option: '2' });
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('ödeme sayfası yeniden yüklenince (yeni sayfa) yine işaretlenir', () => {
    rememberPaymentOption({ payment: '-3', option: '2' });
    onOrderPage();

    for (let load = 0; load < 2; load++) {
      // Her yüklemede tema listeyi varsayılanla (DEFAULT_VALUE) yeniden kurar.
      const app = orderApp();
      g.BLOCK_JS = { _ORDER: app };
      resetPaymentOptionCarryOver();
      startPlatformPage();
      expect(app.paymentList[1].SELECT_OPTION).toBe(2);
    }
  });

  it('liste henüz yüklenmediyse temanın ödeme kancasıyla (callbacks.order.payment) yüklenince işaretlenir; her yeniden kurulumda yine', () => {
    const app = { paymentList: [] as ReturnType<typeof orderApp>['paymentList'] };
    const payment: Array<() => void> = [];
    g.BLOCK_JS = { _ORDER: app };
    g.callbacks = { order: { payment } };
    onOrderPage();
    rememberPaymentOption({ payment: '-3', option: '2' });

    startPaymentOptionCarryOver();
    expect(payment).toHaveLength(1);
    expect(window.sessionStorage.getItem(KEY)).not.toBeNull();

    // Tema ödeme listesini yükledi ve kancaları çağırdı.
    app.paymentList = orderApp().paymentList;
    payment.forEach((hook) => hook());
    expect(app.paymentList[1].SELECT_OPTION).toBe(2);

    // Tema listeyi yeniden kurdu (ör. kargo değişti) ve varsayılana döndü: yine işaretlenir.
    app.paymentList = orderApp().paymentList;
    payment.forEach((hook) => hook());
    expect(app.paymentList[1].SELECT_OPTION).toBe(2);
  });

  it('müşteri sayfada alt seçeneği değiştirirse saklanan güncellenir; alt seçeneksiz yönteme geçerse silinir', async () => {
    const app = orderApp();
    g.BLOCK_JS = { _ORDER: app };
    onOrderPage();
    rememberPaymentOption({ payment: '-3', option: '2' });
    startPaymentOptionCarryOver();
    expect(app.paymentList[1].SELECT_OPTION).toBe(2);

    // Müşteri sayfada "Nakit"i seçti (temanın seçim kutusu SELECT_OPTION'ı değiştirir).
    app.paymentList[1].SELECT_OPTION = 1;
    document.body.dispatchEvent(new Event('change', { bubbles: true }));
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(pendingPaymentOption()).toEqual({ payment: '-3', option: '1' });

    // Havale'ye geçti (alt seçeneği yok): saklanan silinir.
    app.paymentId = '-1';
    document.body.dispatchEvent(new Event('click', { bubbles: true }));
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(window.sessionStorage.getItem(KEY)).toBeNull();
  });

  it('ödeme sayfası değilse bir şey yapılmaz, seçim bekler', () => {
    const app = orderApp();
    g.BLOCK_JS = { _ORDER: app };
    rememberPaymentOption({ payment: '-3', option: '2' });

    startPlatformPage();

    expect(app.paymentList[1].SELECT_OPTION).toBe(1);
    expect(pendingPaymentOption()).toEqual({ payment: '-3', option: '2' });
  });

  it('listede o yöntem ya da alt seçenek yoksa dokunulmaz; kayıt kalır (kargo değişince liste değişebilir)', () => {
    const app = orderApp();
    g.BLOCK_JS = { _ORDER: app };
    onOrderPage();
    rememberPaymentOption({ payment: '-3', option: '9' });

    startPaymentOptionCarryOver();

    expect(app.paymentList[1].SELECT_OPTION).toBe(1);
    expect(pendingPaymentOption()).toEqual({ payment: '-3', option: '9' });
    expect(applyPaymentOption({ payment: '-99', option: '1' })).toBe('missing');
  });

  it('eski (2 saatten eski) ya da bozuk kayıt yok sayılır', () => {
    window.sessionStorage.setItem(KEY, JSON.stringify({ payment: '-3', option: '2', at: Date.now() - 121 * 60 * 1000 }));
    expect(pendingPaymentOption()).toBeNull();
    window.sessionStorage.setItem(KEY, JSON.stringify({ payment: '<script>', option: '2', at: Date.now() }));
    expect(pendingPaymentOption()).toBeNull();
    window.sessionStorage.setItem(KEY, '{bozuk');
    expect(pendingPaymentOption()).toBeNull();
  });

  it('kayıtta sadece kimlikler (kişisel veri yok)', () => {
    rememberPaymentOption({ payment: '-3', option: '2' });
    expect(Object.keys(JSON.parse(window.sessionStorage.getItem(KEY)!)).sort()).toEqual(['at', 'option', 'payment']);
  });

  it('T-Soft sayfası değilse (başka platform) hiçbir şey yapılmaz', () => {
    delete g.PAGE_TYPE;
    delete g.PAGE_LINK;
    const app = orderApp();
    g.BLOCK_JS = { _ORDER: app };
    onOrderPage();
    rememberPaymentOption({ payment: '-3', option: '2' });

    startPlatformPage();

    expect(app.paymentList[1].SELECT_OPTION).toBe(1);
  });
});
