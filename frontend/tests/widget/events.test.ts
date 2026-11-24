import { afterEach, describe, expect, it, vi } from 'vitest';
import { withEventTracking } from '../../src/widget/events/cartTracking';
import { EventCollector, sanitize, type Consent } from '../../src/widget/events/collector';
import { resetEventsForTest, startEvents } from '../../src/widget/events';
import { orderDigest, tsoftPageEvent, watchTsoftCart } from '../../src/widget/platforms/tsoft/events';
import type { CartAdapter } from '../../src/widget/cart/types';

// Sprint Bölüm 3: olay toplayıcı. Biçim: demo mağazanın herkese açık sayfaları ve T-Soft'un kendi analitik betiği
// (2026-11-22). İzin yoksa hiçbir şey toplanmaz; kişisel veri ve sayfa adresi gönderilmez.
const g = globalThis as unknown as Record<string, unknown>;
const GLOBALS = ['PAGE_TYPE', 'PRODUCT_DATA', 'CATEGORY_DATA', 'MEMBER_INFO', 'TSOFT_CONSENT', 'callbacks'];

afterEach(() => {
  for (const name of GLOBALS) delete g[name];
  document.body.innerHTML = '';
  try {
    window.sessionStorage.clear();
  } catch {
    // yok
  }
  resetEventsForTest();
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

function consent(granted: boolean): Consent & { grant: () => void } {
  let allowed = granted;
  const listeners: (() => void)[] = [];
  return {
    granted: () => allowed,
    onGrant: (cb) => listeners.push(cb),
    grant: () => {
      allowed = true;
      listeners.splice(0).forEach((cb) => cb());
    },
  };
}

function collector(options: Partial<ConstructorParameters<typeof EventCollector>[0]> = {}) {
  const fetchImpl = vi.fn(() => Promise.resolve(new Response(null, { status: 204 })));
  const beaconImpl = vi.fn(() => true);
  const c = new EventCollector({
    endpoint: 'https://bot.example/api/widget/events',
    storeKey: 'st_test',
    visitorId: () => '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90',
    memberId: () => undefined,
    consent: consent(true),
    now: () => 1_000,
    fetchImpl: fetchImpl as unknown as typeof fetch,
    beaconImpl,
    ...options,
  });
  return { c, fetchImpl, beaconImpl };
}

describe('toplayıcı çekirdeği', () => {
  it('izin yoksa olay kuyruğa bile girmez', () => {
    const { c, fetchImpl } = collector({ consent: consent(false) });
    c.track({ type: 'page_view', page_type: 'home' });
    expect(c.pending()).toBe(0);
    expect(fetchImpl).not.toHaveBeenCalled();
  });

  it('olaylar toplu gider: paket boyutuna ulaşınca hemen, gövde text/plain JSON, çerezsiz', async () => {
    const { c, fetchImpl } = collector({ batchSize: 2 });
    c.track({ type: 'page_view', page_type: 'home' });
    expect(fetchImpl).not.toHaveBeenCalled();
    c.track({ type: 'product_view', product_id: '780', price: 99.999 });
    await Promise.resolve();

    expect(fetchImpl).toHaveBeenCalledTimes(1);
    const [url, init] = fetchImpl.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('https://bot.example/api/widget/events');
    expect(init.credentials).toBe('omit');
    expect((init.headers as Record<string, string>)['Content-Type']).toContain('text/plain');
    const body = JSON.parse(String(init.body));
    expect(body).toMatchObject({ store_key: 'st_test', sent_at: 1000 });
    expect(body.events).toEqual([
      { type: 'page_view', at: 1000, page_type: 'home' },
      { type: 'product_view', at: 1000, product_id: '780', price: 100 },
    ]);
  });

  it('beklemede kalan olaylar süre dolunca gider', async () => {
    vi.useFakeTimers();
    const { c, fetchImpl } = collector({ flushMs: 5000 });
    c.track({ type: 'page_view', page_type: 'home' });
    vi.advanceTimersByTime(4999);
    expect(fetchImpl).not.toHaveBeenCalled();
    vi.advanceTimersByTime(1);
    expect(fetchImpl).toHaveBeenCalledTimes(1);
  });

  it('sayfa kapanırken keepalive fetch + ngrok başlığıyla gider, beacon kullanılmaz', () => {
    const { c, beaconImpl, fetchImpl } = collector();
    c.track({ type: 'page_view', page_type: 'cart' });
    c.flushOnExit();

    expect(fetchImpl).toHaveBeenCalledTimes(1);
    const init = (fetchImpl.mock.calls[0] as unknown as [string, RequestInit])[1];
    expect(init.keepalive).toBe(true);
    expect(init.credentials).toBe('omit');
    expect((init.headers as Record<string, string>)['ngrok-skip-browser-warning']).toBe('1');
    expect(beaconImpl).not.toHaveBeenCalled();
    expect(c.pending()).toBe(0);
  });

  it('keepalive fetch reddedilirse sendBeacon yedek olarak gider', async () => {
    const fetchImpl = vi.fn(() => Promise.reject(new TypeError('keepalive desteklenmiyor')));
    const { c, beaconImpl } = collector({ fetchImpl: fetchImpl as unknown as typeof fetch });
    c.track({ type: 'page_view', page_type: 'cart' });
    c.flushOnExit();
    await Promise.resolve();
    await Promise.resolve();

    expect(beaconImpl).toHaveBeenCalledTimes(1);
    const blob = (beaconImpl.mock.calls[0] as unknown as [string, Blob])[1];
    expect(blob.type).toContain('text/plain');
  });

  it('fetch yoksa doğrudan sendBeacon', () => {
    const beaconImpl = vi.fn(() => true);
    vi.stubGlobal('fetch', undefined);
    const c = new EventCollector({
      endpoint: 'https://bot.example/api/widget/events',
      storeKey: 'st_test',
      visitorId: () => '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90',
      memberId: () => undefined,
      consent: consent(true),
      beaconImpl,
    });
    c.track({ type: 'page_view', page_type: 'cart' });
    c.flushOnExit();

    expect(beaconImpl).toHaveBeenCalledTimes(1);
  });

  it('ağ hatasında olaylar kuyruğa geri döner', async () => {
    const fetchImpl = vi.fn(() => Promise.reject(new Error('ağ yok')));
    const { c } = collector({ fetchImpl: fetchImpl as unknown as typeof fetch });
    c.track({ type: 'page_view', page_type: 'home' });
    await c.flush();
    expect(c.pending()).toBe(1);
  });

  it('kişisel veri gibi görünen arama atılır, geçersiz kimlik alanı düşer', () => {
    expect(sanitize({ type: 'search', at: 1, query: 'ali@ornek.com' })).toBeNull();
    expect(sanitize({ type: 'search', at: 1, query: '0532 123 45 67' })).toBeNull();
    expect(sanitize({ type: 'search', at: 1, query: '  kırmızı   elbise ' })).toEqual({ type: 'search', at: 1, query: 'kırmızı elbise' });
    expect(sanitize({ type: 'product_view', at: 1, product_id: 'a b<script>' })).toEqual({ type: 'product_view', at: 1 });
  });
});

describe('T-Soft sayfa olayları', () => {
  it('ürün sayfası: ürün kimliği, kodu, kategorisi ve fiyatı', () => {
    g.PAGE_TYPE = 'product';
    g.PRODUCT_DATA = [{ id: '780', code: 'T780', category_id: '346', total_sale_price: 100, name: 'Ürün', brand: 'X' }];

    expect(tsoftPageEvent()).toEqual({
      type: 'product_view', page_type: 'product', product_id: '780', product_code: 'T780', category_id: '346', price: 100,
    });
  });

  it('kategori, arama ve diğer sayfalar', () => {
    g.PAGE_TYPE = 'category';
    g.CATEGORY_DATA = { id: '346', name: 'Gömlek', path: 'Kadın > Üst Giyim > Gömlek', code: 'T346' };
    expect(tsoftPageEvent()).toEqual({ type: 'category_view', page_type: 'category', category_id: '346' });

    g.PAGE_TYPE = 'search';
    document.body.innerHTML = '<input id="search-word" value="gomlek">';
    expect(tsoftPageEvent()).toEqual({ type: 'search', page_type: 'search', query: 'gomlek' });

    g.PAGE_TYPE = 'home';
    expect(tsoftPageEvent()).toEqual({ type: 'page_view', page_type: 'home' });
  });

  it('temanın sepete ekleme ve silme kancaları olay olur (ürün kodu sayfadaki listeden kimliğe çevrilir)', () => {
    g.PRODUCT_DATA = [{ id: '781', code: 'T781' }];
    g.callbacks = { cart: { add: [], delete: [] }, order: { approve: [] } };
    const tracked: unknown[] = [];
    watchTsoftCart((event) => tracked.push(event));
    const callbacks = g.callbacks as { cart: { add: ((r: unknown) => void)[]; delete: ((r: unknown) => void)[] } };

    callbacks.cart.add[0]({ status: 1, totalQuantity: 3, addedProduct: { code: 'T781', change: 2, price: '1.299,90', name: 'Ad' } });
    callbacks.cart.add[0]({ status: 0, statusText: 'Hata' });
    callbacks.cart.delete[0]({ status: 1, totalQuantity: 1 });

    expect(tracked).toEqual([
      { type: 'add_to_cart', product_id: '781', product_code: 'T781', quantity: 2, price: 1299.9 },
      { type: 'remove_from_cart' },
    ]);
  });

  it('sipariş onayı: sadece ürün kimliği ve adet, aynı sipariş bir kez', () => {
    g.callbacks = { cart: {}, order: { approve: [] } };
    const tracked: unknown[] = [];
    watchTsoftCart((event) => tracked.push(event));
    const approve = (g.callbacks as { order: { approve: ((o: unknown) => void)[] } }).order.approve[0];
    const order = {
      transaction: 'SP-1001',
      amount: '1.000,00',
      email: 'ali@ornek.com',
      products: [{ code: 'T780', identifier: 780, quantity: '2', name: 'Ürün' }],
    };

    approve(order);
    approve(order);

    expect(tracked).toEqual([{ type: 'order_complete', product_id: '780', product_code: 'T780', quantity: 2 }]);
    expect(JSON.stringify(tracked)).not.toContain('SP-1001');
    expect(JSON.stringify(tracked)).not.toContain('ali@ornek.com');
    // sessionStorage'da sipariş numarası düz değil, özeti var.
    const stored = Object.keys(window.sessionStorage).concat(Object.values(window.sessionStorage)).join(' ');
    expect(stored).not.toContain('SP-1001');
    expect(window.sessionStorage.getItem(`tsoftchat:order:${orderDigest('SP-1001')}`)).toBe('1');
  });

  it('sipariş özeti sabit uzunlukta, aynı numaraya aynı, farklıya farklı', () => {
    expect(orderDigest('SP-1001')).toMatch(/^[0-9a-f]{16}$/);
    expect(orderDigest('SP-1001')).toBe(orderDigest('SP-1001'));
    expect(orderDigest('SP-1001')).not.toBe(orderDigest('SP-1002'));
  });
});

describe('başlatma ve izin', () => {
  it('T-Soft izin nesnesi yoksa hiçbir şey toplanmaz', () => {
    const fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
    g.PAGE_TYPE = 'home';
    g.callbacks = { cart: { add: [] } };

    startEvents({ apiBase: 'https://bot.example', storeKey: 'st_test' });

    expect((g.callbacks as { cart: { add: unknown[] } }).cart.add).toHaveLength(0);
  });

  it('izin sonradan verilince sayfa olayı sayılır', async () => {
    vi.useFakeTimers();
    const fetchMock = vi.fn(() => Promise.resolve(new Response(null, { status: 204 })));
    vi.stubGlobal('fetch', fetchMock);
    const listeners: (() => void)[] = [];
    let allowed = false;
    g.PAGE_TYPE = 'home';
    g.TSOFT_CONSENT = {
      allows: (category: string) => category === 'analytics' && allowed,
      whenAllowed: (_category: string, cb: () => void) => listeners.push(cb),
    };

    startEvents({ apiBase: 'https://bot.example', storeKey: 'st_test' });
    vi.advanceTimersByTime(6000);
    expect(fetchMock).not.toHaveBeenCalled();

    allowed = true;
    listeners.forEach((cb) => cb());
    vi.advanceTimersByTime(6000);

    expect(fetchMock).toHaveBeenCalledTimes(1);
    const body = JSON.parse(String((fetchMock.mock.calls[0] as unknown as [string, RequestInit])[1].body));
    expect(body.events[0]).toMatchObject({ type: 'page_view', page_type: 'home' });
  });
});

describe('widget\'ın kendi sepet işlemleri', () => {
  it('başarılı ekleme ve satır silme olay olur, başarısızlık olmaz', async () => {
    vi.useFakeTimers();
    const fetchMock = vi.fn(() => Promise.resolve(new Response(null, { status: 204 })));
    vi.stubGlobal('fetch', fetchMock);
    g.PAGE_TYPE = 'cart';
    g.TSOFT_CONSENT = { allows: () => true, whenAllowed: () => undefined };
    startEvents({ apiBase: 'https://bot.example', storeKey: 'st_test' });

    const base: CartAdapter = {
      available: () => true,
      add: vi.fn(async (input) => (input.productId === '1' ? { ok: true as const, message: '' } : { ok: false as const, message: 'x' })),
      getBasket: async () => null,
      cartUrl: () => null,
      getContents: async () => null,
      setQuantity: async () => ({ ok: true as const }),
      removeLine: async () => ({ ok: true as const }),
      undoAdd: async () => ({ ok: true as const }),
    };
    const tracked = withEventTracking(base);

    await tracked.add({ productId: '1', variantId: '11', quantity: 2 });
    await tracked.add({ productId: '2', variantId: null, quantity: 1 });
    await tracked.removeLine('1', '11');
    vi.advanceTimersByTime(6000);

    const body = JSON.parse(String((fetchMock.mock.calls[0] as unknown as [string, RequestInit])[1].body));
    expect(body.events.map((e: { type: string }) => e.type)).toEqual(['page_view', 'add_to_cart', 'remove_from_cart']);
    expect(body.events[1]).toMatchObject({ product_id: '1', variant_id: '11', quantity: 2 });
  });
});
