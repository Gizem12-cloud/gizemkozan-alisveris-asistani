import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createTsoftCart } from '../../src/widget/platforms/tsoft/cart';

// 06 Tur 8 (karar N) ve karar 6'nın "Geri al"ı: sepet satırları cart/load'dan; adet update-item, çıkarma delete.
// CART_ID her işlemden önce taze load'dan alınır (satırlar silinince kayar; 0 geçerli). Biçim: Gizem'in demo
// mağaza örnekleri (Claude outputs/cart-load.json, cart-delete.json, 2026-10-19), alanlar kısaltıldı.
const g = globalThis as unknown as Record<string, unknown>;
const PAGE_GLOBALS = ['CART_CSRF_TOKEN', 'PAGE_LINK', 'LANGUAGE', 'CART_COUNT', 'CART_TOTAL', 'components', 'getEndpoint'];

type Row = Record<string, unknown>;

function row(cartId: number, id: string, variantId: number, title: string, variantName: string, count: number, priceTotal: number, extra: Row = {}): Row {
  return {
    CART_ID: cartId,
    ID: id,
    VARIANT_ID: variantId,
    TITLE: title,
    VARIANT_NAME: variantName,
    COUNT: count,
    PRICE_TOTAL: priceTotal,
    IMAGE: { SMALL: `https://public.tsoftstatic.com/Data/K/D77/${id}.webp` },
    URL: `ornek-urun-${id}`,
    MIN_ORDER_COUNT: '1',
    MAX_ORDER_COUNT: 99999,
    STOCK_INCREMENT: 1,
    PERSONALIZATION_ID: 0,
    ...extra,
  };
}

const SIYAH_L = row(0, '776', 796, 'Örnek Ürün 6 - İlişkili Ürün (Siyah)', 'Siyah L', 1, 798.9999999959999);
const MAVI_64 = row(1, '779', 761, 'Örnek Ürün 2 - Alt Ürün', 'Mavi 64 GB', 1, 8999.000000004);
const PAKET = row(2, '781', 0, 'Örnek Ürün 10 - Ürün Paketi', '', 1, 2499.999999996, { PERSONALIZATION_ID: 17 });
const PAKET_1 = row(3, '784', 0, 'Örnek Ürün 10 - Paket 1', '', 1, 500.00000000399996);

function load(rows: Row[], total = 12797.99999998) {
  return { THEME_GENERAL: 'https://gizemstajsendh230926.tsoft.biz/theme/v4', PRODUCTS: rows, PRICE_GENERAL: total };
}

function json(body: unknown, contentType = 'text/html; charset=UTF-8'): Response {
  return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': contentType } });
}

// Adrese göre sahte mağaza: her çağrı kaydedilir; route bulunamazsa ağ hatası.
function mockStore(routes: Array<[string, () => Response | Error]>) {
  const fetchMock = vi.fn((url: string) => {
    const route = routes.find(([prefix]) => url.startsWith(prefix));
    const result = route ? route[1]() : new Error(`beklenmeyen istek: ${url}`);
    return result instanceof Error ? Promise.reject(result) : Promise.resolve(result);
  });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

function urls(fetchMock: ReturnType<typeof mockStore>): string[] {
  return fetchMock.mock.calls.map((call) => String(call[0]));
}

beforeEach(() => {
  g.CART_CSRF_TOKEN = 'a'.repeat(64);
  g.PAGE_LINK = { CART: 'sepet' };
});

afterEach(() => {
  for (const name of PAGE_GLOBALS) delete g[name];
  vi.unstubAllGlobals();
});

describe('T-Soft sepet satırları (Tur 8)', () => {
  it('satırları load cevabından okur; CART_ID 0 geçerli, varyantsız satırda varyant null', async () => {
    const fetchMock = mockStore([['/srv/service/cart/load', () => json(load([SIYAH_L, MAVI_64]))]]);

    const contents = await createTsoftCart().getContents();

    expect(contents).not.toBeNull();
    expect(contents!.lines[0]).toEqual({
      productId: '776',
      variantId: '796',
      title: 'Örnek Ürün 6 - İlişkili Ürün (Siyah)',
      variantName: 'Siyah L',
      quantity: 1,
      lineTotal: 799,
      imageUrl: 'https://public.tsoftstatic.com/Data/K/D77/776.webp',
      url: '/ornek-urun-776',
      min: 1,
      max: 99999,
      step: 1,
      role: 'item',
    });
    expect(contents!.lines[1].lineTotal).toBe(8999);
    expect(contents!.count).toBe(2);
    expect(contents!.total).toBe(12798);
    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/srv/service/cart/load?language=tr');
    expect(init.credentials).toBe('same-origin');
    expect(init.method ?? 'GET').toBe('GET');
  });

  it('paket satırı ve paketin parçaları işaretlenir (butonsuz gösterilecek)', async () => {
    const fetchMock = mockStore([
      ['/srv/service/cart/load', () => json(load([SIYAH_L, PAKET, PAKET_1]))],
      ['/srv/service/personalization/get/', () => json({ data: [{ tip: 'package', secenekler: [{ product_id: 784 }, { product_id: 785 }] }] })],
    ]);

    const contents = await createTsoftCart().getContents();

    expect(contents!.lines.map((line) => line.role)).toEqual(['item', 'package', 'package-part']);
    expect(urls(fetchMock)).toContain('/srv/service/personalization/get/17/2/781');
  });

  it('paket formu okunamazsa paket satırı yine butonsuz, diğer satırlar normal', async () => {
    mockStore([
      ['/srv/service/cart/load', () => json(load([PAKET, PAKET_1]))],
      ['/srv/service/personalization/get/', () => new Error('ağ hatası')],
    ]);

    const contents = await createTsoftCart().getContents();

    expect(contents!.lines.map((line) => line.role)).toEqual(['package', 'item']);
  });

  it('load JSON değilse sonuç null', async () => {
    mockStore([['/srv/service/cart/load', () => new Response('<html>bakım</html>', { status: 200 })]]);

    expect(await createTsoftCart().getContents()).toBeNull();
  });
});

describe('T-Soft sepet işlemleri (Tur 8)', () => {
  it('adet değişikliği taze load\'daki CART_ID ile update-item\'a gider; satır kaydıysa yeni CART_ID kullanılır', async () => {
    // 776 silinmiş: 779 artık CART_ID 0.
    const fetchMock = mockStore([
      ['/srv/service/cart/load', () => json(load([{ ...MAVI_64, CART_ID: 0 }]))],
      ['/srv/service/cart/update-item/', () => json({ status: 1, statusText: 'Başarıyla Güncellendi', totalQuantity: 2, totalPrice: '17.998,00', type: 'increment' })],
    ]);

    const result = await createTsoftCart().setQuantity('779', '761', 2);

    expect(result).toEqual({ ok: true });
    expect(urls(fetchMock)).toEqual(['/srv/service/cart/load?language=tr', '/srv/service/cart/update-item/0/2?language=tr']);
    expect(g.CART_COUNT).toBe(2);
  });

  it('satır çıkarma delete ucuna gider ve temanın sayacı cevaptaki toplamlarla güncellenir', async () => {
    const cartCountPrice = vi.fn();
    g.components = { cartCountPrice };
    const fetchMock = mockStore([
      ['/srv/service/cart/load', () => json(load([SIYAH_L, MAVI_64, PAKET, PAKET_1]))],
      ['/srv/service/cart/delete/', () => json({ status: 1, statusText: 'Başarıyla Silindi', productId: 784, totalQuantity: 3, totalPrice: '12.298,00' })],
    ]);

    const result = await createTsoftCart().removeLine('784', null);

    expect(result).toEqual({ ok: true });
    expect(urls(fetchMock)).toEqual(['/srv/service/cart/load?language=tr', '/srv/service/cart/delete/3?language=tr']);
    expect(g.CART_COUNT).toBe(3);
    expect(g.CART_TOTAL).toBe('12.298,00');
    expect(cartCountPrice).toHaveBeenCalledTimes(1);
  });

  it('sepet istekleri csrfToken taşımaz', async () => {
    const fetchMock = mockStore([
      ['/srv/service/cart/load', () => json(load([SIYAH_L]))],
      ['/srv/service/cart/update-item/', () => json({ status: 1, totalQuantity: 2, totalPrice: '1.598,00' })],
    ]);

    await createTsoftCart().setQuantity('776', '796', 2);

    for (const [url, init] of fetchMock.mock.calls as unknown as [string, RequestInit | undefined][]) {
      expect(url).not.toContain('csrf');
      expect(init?.body).toBeUndefined();
    }
  });

  it('satır artık sepette yoksa işlem isteği atılmaz', async () => {
    const fetchMock = mockStore([['/srv/service/cart/load', () => json(load([SIYAH_L]))]]);

    const result = await createTsoftCart().setQuantity('999', null, 2);

    expect(result.ok).toBe(false);
    expect(urls(fetchMock)).toEqual(['/srv/service/cart/load?language=tr']);
  });

  it('mağaza reddederse statusText döner', async () => {
    mockStore([
      ['/srv/service/cart/load', () => json(load([SIYAH_L]))],
      ['/srv/service/cart/update-item/', () => json({ status: 0, statusText: 'Stok yetersiz' })],
    ]);

    expect(await createTsoftCart().setQuantity('776', '796', 50)).toEqual({ ok: false, message: 'Stok yetersiz' });
  });
});

describe('Geri al (karar 6)', () => {
  it('ürün sepette zaten varsa sadece eklenen adet düşer, satır silinmez', async () => {
    const fetchMock = mockStore([
      ['/srv/service/cart/load', () => json(load([{ ...SIYAH_L, COUNT: 3 }]))],
      ['/srv/service/cart/update-item/', () => json({ status: 1, totalQuantity: 1, totalPrice: '799,00' })],
    ]);

    const result = await createTsoftCart().undoAdd({ productId: '776', variantId: '796', quantity: 2 });

    expect(result).toEqual({ ok: true });
    expect(urls(fetchMock)).toEqual(['/srv/service/cart/load?language=tr', '/srv/service/cart/update-item/0/1?language=tr']);
  });

  it('satırda sadece eklenen adet varsa satır silinir', async () => {
    const fetchMock = mockStore([
      ['/srv/service/cart/load', () => json(load([{ ...SIYAH_L, COUNT: 2 }]))],
      ['/srv/service/cart/delete/', () => json({ status: 1, totalQuantity: 0, totalPrice: '0,00' })],
    ]);

    await createTsoftCart().undoAdd({ productId: '776', variantId: '796', quantity: 2 });

    expect(urls(fetchMock)).toEqual(['/srv/service/cart/load?language=tr', '/srv/service/cart/delete/0?language=tr']);
  });

  it('satır sepette yoksa istek atılmaz ve sonuç başarısız', async () => {
    const fetchMock = mockStore([['/srv/service/cart/load', () => json(load([MAVI_64]))]]);

    const result = await createTsoftCart().undoAdd({ productId: '776', variantId: '796', quantity: 1 });

    expect(result.ok).toBe(false);
    expect(urls(fetchMock)).toEqual(['/srv/service/cart/load?language=tr']);
  });
});
// 2026-11-24 (madde 14): /order açıldıktan sonra cart/load EOC0001 (ödeme adımında kilitli sepet) döner ve sepet listesi
// boş kalıyordu. Satırlar ödeme sayfasının kendi özetinden (order-v5/get-summary → PRODUCTS) okunur, sadece bilgi.
describe('T-Soft kilitli sepet (ödeme adımı)', () => {
  const SUMMARY = {
    PRODUCTS: [
      { TYPE: 'product', ID: '776', VARIANT_ID: 796, TITLE: 'Örnek Ürün 6', VARIANT_NAME: 'Siyah L', COUNT: 2, PRICE_TOTAL: 1597.98 },
      { TYPE: 'cargo', TITLE: 'Kargo', PRICE_TOTAL: 29.9 },
      { TYPE: 'product', ID: '779', NAME: 'Örnek Ürün 2', QUANTITY: '1', TOTAL_PRICE: 850.72 },
    ],
    AMOUNTS: { TOTAL: 2448.7 },
  };

  it('satırlar get-summary’den, kilitli işaretli; tutar AMOUNTS.TOTAL', async () => {
    const fetchMock = mockStore([
      ['/srv/service/cart/load', () => json({ statusCode: 'EOC0001', statusText: 'Ödeme adımında' })],
      ['/srv/service/order-v5/get-summary/', () => json(SUMMARY)],
    ]);

    const contents = await createTsoftCart().getContents();

    expect(contents?.locked).toBe(true);
    expect(contents?.total).toBe(2448.7);
    expect(contents?.lines.map((l) => [l.productId, l.variantId, l.title, l.variantName, l.quantity, l.lineTotal])).toEqual([
      ['776', '796', 'Örnek Ürün 6', 'Siyah L', 2, 1597.98],
      ['779', null, 'Örnek Ürün 2', '', 1, 850.72],
    ]);
    expect(urls(fetchMock).every((url) => url.startsWith('/srv/service/cart/load') || url.startsWith('/srv/service/order-v5/get-summary/'))).toBe(true);
  });

  it('kilitli sepette satır değiştirilmez: mağazaya değiştirme isteği gitmez, sepet sayfası önerilir', async () => {
    const fetchMock = mockStore([['/srv/service/cart/load', () => json({ statusCode: 'EOC0001' })]]);

    const result = await createTsoftCart().setQuantity('776', '796', 3);

    expect(result).toEqual({ ok: false, message: 'Sepet ödeme adımında; değişikliği sitenin sepet sayfasından yapabilirsin.' });
    expect(urls(fetchMock).every((url) => url.startsWith('/srv/service/cart/load'))).toBe(true);
  });
});
