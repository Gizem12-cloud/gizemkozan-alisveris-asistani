import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import { createTsoftCart } from '../../src/widget/platforms/tsoft/cart';

// Gün işi G7 (2026-12-01): widget'ın her başarılı sepet değişikliğinden sonra sitenin sepet göstergeleri temanın kendi
// sırasıyla güncellenir (common.js Cart.update / Cart.delete): mini sepet ve çekmece (SNIPPET_JS.*.getCart), sayaç
// (CART_COUNT, CART_TOTAL, components.cartCountPrice), sepet sayfasında temanın yenilemesi (BLOCK_JS.CART.load; yoksa
// sayfa bir kez yeniden yüklenir). Cevapta toplam yoksa sayaç taze cart/load'dan.
const g = globalThis as unknown as Record<string, unknown>;
const PAGE_GLOBALS = ['CART_CSRF_TOKEN', 'PAGE_LINK', 'LANGUAGE', 'CART_COUNT', 'CART_TOTAL', 'components', 'getEndpoint', 'PAGE_TYPE', 'BLOCK_JS', 'SNIPPET_JS'];

const ROW = { CART_ID: 0, ID: '776', VARIANT_ID: 796, TITLE: 'Örnek Ürün 6', VARIANT_NAME: 'Siyah L', COUNT: 2, PRICE_TOTAL: 1598, PERSONALIZATION_ID: 0 };

function json(body: unknown): Response {
  return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'text/html; charset=UTF-8' } });
}

function mockStore(routes: Array<[string, () => Response]>) {
  const fetchMock = vi.fn((url: string) => {
    const route = routes.find(([prefix]) => String(url).startsWith(prefix));
    return route ? Promise.resolve(route[1]()) : Promise.reject(new Error(`beklenmeyen istek: ${url}`));
  });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

let cartCountPrice: ReturnType<typeof vi.fn>;
let preview: ReturnType<typeof vi.fn>;
let drawer: ReturnType<typeof vi.fn>;
let reload: ReturnType<typeof vi.spyOn>;

beforeEach(() => {
  g.CART_CSRF_TOKEN = 'a'.repeat(64);
  g.PAGE_LINK = { CART: 'sepet', ORDER: 'order' };
  g.LANGUAGE = 'tr';
  g.CART_COUNT = 5;
  g.CART_TOTAL = '9.999,00';
  cartCountPrice = vi.fn();
  preview = vi.fn();
  drawer = vi.fn();
  g.components = { cartCountPrice };
  g.SNIPPET_JS = { CART_PREVIEW: { getCart: preview }, CART_DRAWER: { getCart: drawer } };
  reload = vi.spyOn(navigation, 'reload').mockImplementation(() => {});
});

afterEach(() => {
  for (const name of PAGE_GLOBALS) delete g[name];
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('G7 — tema sepet göstergeleri', () => {
  it('çıkarma: mini sepet + çekmece yenilenir, sayaç cevaptaki toplamlarla', async () => {
    mockStore([
      ['/srv/service/cart/load', () => json({ PRODUCTS: [ROW], PRICE_GENERAL: 1598 })],
      ['/srv/service/cart/delete/', () => json({ status: 1, totalQuantity: 0, totalPrice: '0,00' })],
    ]);

    expect(await createTsoftCart().removeLine('776', '796')).toEqual({ ok: true });
    expect(preview).toHaveBeenCalledTimes(1);
    expect(drawer).toHaveBeenCalledTimes(1);
    expect(g.CART_COUNT).toBe(0);
    expect(g.CART_TOTAL).toBe('0,00');
    expect(cartCountPrice).toHaveBeenCalledTimes(1);
    expect(reload).not.toHaveBeenCalled();
  });

  it('cevapta toplam yoksa sayaç taze cart/load\'dan hesaplanır', async () => {
    let loads = 0;
    const fetchMock = mockStore([
      ['/srv/service/cart/load', () => json(loads++ === 0 ? { PRODUCTS: [ROW], PRICE_GENERAL: 1598 } : { PRODUCTS: [{ ...ROW, COUNT: 1, PRICE_TOTAL: 799 }], PRICE_GENERAL: 799 })],
      ['/srv/service/cart/update-item/', () => json({ status: 1 })],
    ]);

    expect(await createTsoftCart().setQuantity('776', '796', 1)).toEqual({ ok: true });
    expect(fetchMock.mock.calls.map((call) => String(call[0]))).toEqual([
      '/srv/service/cart/load?language=tr', '/srv/service/cart/update-item/0/1?language=tr', '/srv/service/cart/load?language=tr',
    ]);
    expect(g.CART_COUNT).toBe(1);
    expect(g.CART_TOTAL).toBe(799);
    expect(cartCountPrice).toHaveBeenCalledTimes(1);
  });

  it('sepet sayfasında temanın sepet yenilemesi (BLOCK_JS.CART.load); sayfa yeniden yüklenmez', async () => {
    g.PAGE_TYPE = 'cart';
    const load = vi.fn();
    g.BLOCK_JS = { CART: { load } };
    mockStore([
      ['/srv/service/cart/load', () => json({ PRODUCTS: [ROW], PRICE_GENERAL: 1598 })],
      ['/srv/service/cart/delete/', () => json({ status: 1, totalQuantity: 0, totalPrice: '0,00' })],
    ]);

    await createTsoftCart().undoAdd({ productId: '776', variantId: '796', quantity: 2 });
    expect(load).toHaveBeenCalledTimes(1);
    expect(reload).not.toHaveBeenCalled();
  });

  it('sepet sayfasında yenileme işlevi yoksa sayfa bir kez yeniden yüklenir; başka sayfada yüklenmez', async () => {
    g.PAGE_TYPE = 'cart';
    mockStore([
      ['/srv/service/cart/load', () => json({ PRODUCTS: [ROW], PRICE_GENERAL: 1598 })],
      ['/srv/service/cart/update-item/', () => json({ status: 1, totalQuantity: 3, totalPrice: '2.397,00' })],
    ]);
    await createTsoftCart().setQuantity('776', '796', 3);
    expect(reload).toHaveBeenCalledTimes(1);

    g.PAGE_TYPE = 'product';
    await createTsoftCart().setQuantity('776', '796', 3);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('ekleme: sayaç (bugünkü gibi) + mini sepet yenilenir; başarısızlıkta hiçbir gösterge değişmez', async () => {
    mockStore([['/srv/service/cart/add-to-cart', () => json({ status: 1, totalQuantity: 6, totalPrice: '10.798,00' })]]);
    expect((await createTsoftCart().add({ productId: '776', variantId: '796', quantity: 1 })).ok).toBe(true);
    expect(g.CART_COUNT).toBe(6);
    expect(cartCountPrice).toHaveBeenCalledTimes(1);
    expect(preview).toHaveBeenCalledTimes(1);

    mockStore([['/srv/service/cart/add-to-cart', () => json({ status: 0, statusText: 'Stok yetersiz' })]]);
    expect((await createTsoftCart().add({ productId: '776', variantId: '796', quantity: 1 })).ok).toBe(false);
    expect(preview).toHaveBeenCalledTimes(1);
    expect(cartCountPrice).toHaveBeenCalledTimes(1);
  });
});
