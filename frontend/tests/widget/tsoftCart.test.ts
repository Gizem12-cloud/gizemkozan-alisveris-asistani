import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createTsoftCart } from '../../src/widget/platforms/tsoft/cart';

// T-Soft sayfasının global değişkenleri (demo mağazada gözlendi, 2026-10-18).
const g = globalThis as unknown as Record<string, unknown>;
const TOKEN = 'a'.repeat(64);
const PAGE_GLOBALS = ['CART_CSRF_TOKEN', 'PAGE_LINK', 'LANGUAGE', 'CART_COUNT', 'CART_TOTAL', 'components', 'getEndpoint'];
const ITEM = { productId: '773', variantId: '804', quantity: 1 };

// Tur 0 (a): demo mağazada gözlenen gerçek cevap (773, Mavi XS); addedProduct kısaltıldı.
function addedBody(overrides: Record<string, unknown> = {}) {
  return {
    status: 1,
    statusText: 'Ürün Sepetinize Eklendi',
    quantity: 3,
    id: 0,
    cartProducts: [{ id: 773, code: 'T773', quantity: 3, price: '799.0000' }],
    addedProduct: { id: '773', subproduct_id: '804', variant: 'Mavi XS', quantity: 1 },
    totalProduct: 1,
    totalQuantity: 3,
    totalPrice: '2.397,00',
    totalPriceNumeric: 2396.99999998,
    ...overrides,
  };
}

function response(body: unknown, contentType = 'application/json'): Response {
  const text = typeof body === 'string' ? body : JSON.stringify(body);
  return new Response(text, { status: 200, headers: { 'Content-Type': contentType } });
}

function mockFetch(result: Response | Error) {
  const fetchMock = vi.fn(() => (result instanceof Error ? Promise.reject(result) : Promise.resolve(result)));
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

beforeEach(() => {
  g.CART_CSRF_TOKEN = TOKEN;
  g.PAGE_LINK = { CART: 'sepet', ORDER: 'siparis' };
});

afterEach(() => {
  for (const name of PAGE_GLOBALS) delete g[name];
  vi.unstubAllGlobals();
});

describe('T-Soft sepet adaptörü', () => {
  it('ürünü mağazanın kendi ucuna, müşterinin oturumuyla ekler', async () => {
    const fetchMock = mockFetch(response(addedBody()));

    const result = await createTsoftCart().add(ITEM);

    expect(result).toEqual({ ok: true, message: 'Ürün Sepetinize Eklendi' });
    expect(fetchMock).toHaveBeenCalledTimes(1);
    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/srv/service/cart/add-to-cart/?language=tr');
    expect(init.method).toBe('POST');
    expect(init.credentials).toBe('same-origin');
    const body = init.body as FormData;
    expect(body.get('productId')).toBe('773');
    expect(body.get('variantId')).toBe('804');
    expect(body.get('quantity')).toBe('1');
    expect(body.get('relatedProductId')).toBe('');
    expect(body.get('csrfToken')).toBe(TOKEN);
  });

  it('varyantsız üründe variantId 0 gönderir (temanın kendi davranışı)', async () => {
    const fetchMock = mockFetch(response(addedBody()));

    await createTsoftCart().add({ productId: '771', variantId: null, quantity: 1 });

    const [, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect((init.body as FormData).get('variantId')).toBe('0');
  });

  it('sayacı temanın yaptığı gibi günceller: adet sayı, tutar temanın metni', async () => {
    mockFetch(response(addedBody()));
    const cartCountPrice = vi.fn();
    g.components = { cartCountPrice };

    await createTsoftCart().add(ITEM);

    expect(g.CART_COUNT).toBe(3);
    // Tema CART_TOTAL'a totalPrice metnini yazar (totalPriceNumeric'i değil), gösterirken kendisi çevirir.
    expect(g.CART_TOTAL).toBe('2.397,00');
    expect(cartCountPrice).toHaveBeenCalledTimes(1);
  });

  it('Content-Type "text/html" olsa da JSON gövdeyi çözer', async () => {
    mockFetch(response(addedBody(), 'text/html; charset=UTF-8'));

    expect(await createTsoftCart().add(ITEM)).toEqual({ ok: true, message: 'Ürün Sepetinize Eklendi' });
    expect(g.CART_COUNT).toBe(3);
  });

  it("eklenmediyse T-Soft'un mesajını, sadece mağazanın kendi bağlantısıyla verir", async () => {
    const cartCountPrice = vi.fn();
    g.components = { cartCountPrice };
    const cart = createTsoftCart();

    mockFetch(response({ status: 0, statusText: 'Stok yetersiz' }));
    expect(await cart.add(ITEM)).toEqual({ ok: false, message: 'Stok yetersiz' });

    // Kişiselleştirmeli ürün (780 gibi): ürün sayfasına bağlantı. (Metin örnek.)
    mockFetch(response({ status: 0, statusText: 'Kişiselleştirme alanlarını doldurun', personalization_error: true, url: 'ornek-urun-9' }));
    expect(await cart.add({ productId: '780', variantId: null, quantity: 1 })).toEqual({
      ok: false,
      message: 'Kişiselleştirme alanlarını doldurun',
      url: '/ornek-urun-9',
    });

    mockFetch(response({ status: -1, statusText: 'Lütfen varyant seçiniz', url: 'ornek-urun-3-mavi' }));
    expect(await cart.add({ ...ITEM, variantId: null })).toEqual({
      ok: false,
      message: 'Lütfen varyant seçiniz',
      url: '/ornek-urun-3-mavi',
    });

    // Ödeme adımında kilitli sepet: temanın yönlendirdiği sipariş sayfası. (Metin örnek.)
    mockFetch(response({ status: 0, statusCode: 'EOC0001', statusText: 'Ödemesi bekleyen bir siparişin var' }));
    expect(await cart.add(ITEM)).toEqual({ ok: false, message: 'Ödemesi bekleyen bir siparişin var', url: '/siparis' });

    // Başka bir siteye bağlantı verilmez.
    mockFetch(response({ status: 2, statusText: 'Yönlendiriliyor', url: 'https://baska-site.example/x' }));
    expect(await cart.add(ITEM)).toEqual({ ok: false, message: 'Yönlendiriliyor' });

    expect(cartCountPrice).not.toHaveBeenCalled();
  });

  it('CART_CSRF_TOKEN yoksa istek atmaz', async () => {
    delete g.CART_CSRF_TOKEN;
    const fetchMock = mockFetch(response(addedBody()));
    const cart = createTsoftCart();

    expect(cart.available()).toBe(false);
    expect((await cart.add(ITEM)).ok).toBe(false);
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('ağ hatasında ve JSON olmayan cevapta eklenmedi der', async () => {
    const cart = createTsoftCart();

    mockFetch(new TypeError('Failed to fetch'));
    const network = await cart.add(ITEM);
    mockFetch(response('<html>Bakımdayız</html>', 'text/html'));
    const html = await cart.add(ITEM);

    expect(network.ok).toBe(false);
    expect(html.ok).toBe(false);
    expect(html).not.toHaveProperty('url');
  });

  it('sepet bağlantısı temanın PAGE_LINK ayarından', () => {
    expect(createTsoftCart().cartUrl()).toBe('/sepet');
    delete g.PAGE_LINK;
    expect(createTsoftCart().cartUrl()).toBeNull();
  });
});