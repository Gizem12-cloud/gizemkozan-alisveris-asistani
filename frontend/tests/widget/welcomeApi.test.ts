import { afterEach, describe, expect, it, vi } from 'vitest';
import { fetchWelcome } from '../../src/widget/flows/welcomeApi';

// Karşılama isteği (birleştirme, 2026-11-22): tek yol, öneri servisi (POST /api/widget/recommendations). Backend'e
// sadece mağaza anahtarı, ziyaretçi kimliği, (varsa) üye numarası ve adet gider; ad, e-posta, mağaza çerezleri gitmez.
// Her ürünün öneri sebebi karta eklenir.

const CONFIG = { apiBase: 'https://bot.example', storeKey: 'st_deneme' };
const CARD = { id: 7, name: 'Kanvas Çanta', brand: null, color: null, price: 899.9, stock: 1 };
const g = globalThis as unknown as Record<string, unknown>;

afterEach(() => {
  delete g.MEMBER_INFO;
  vi.unstubAllGlobals();
});

function reply(body: unknown, status = 200) {
  return vi.fn().mockResolvedValue(new Response(JSON.stringify(body), { status }));
}

describe('karşılama isteği', () => {
  it('öneri ucuna sadece kimlik alanları ve adet gider, çerezsiz', async () => {
    const fetchMock = reply({ source: 'popular', platform: 'tsoft', products: [CARD], reasons: { 7: 'Mağazada çok bakılanlardan' } });
    vi.stubGlobal('fetch', fetchMock);

    const welcome = await fetchWelcome(CONFIG);

    expect(welcome).toEqual({ platform: 'tsoft', products: [{ ...CARD, reason: 'Mağazada çok bakılanlardan' }], inChatOrder: null });
    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('https://bot.example/api/widget/recommendations');
    expect(init.method).toBe('POST');
    expect(init.credentials).toBe('omit');
    expect(Object.keys(JSON.parse(String(init.body))).sort()).toEqual(['limit', 'store_key', 'visitor_id']);
  });

  it('girişli T-Soft üyesinde sadece üye numarası eklenir (ad, e-posta okunmaz)', async () => {
    g.PAGE_TYPE = 'home';
    g.MEMBER_INFO = { ID: '1234', FIRST_NAME: 'Ayşe', MAIL: 'ayse@ornek.com' };
    const fetchMock = reply({ platform: 'tsoft', products: [], reasons: {} });
    vi.stubGlobal('fetch', fetchMock);

    await fetchWelcome(CONFIG);

    const body = String((fetchMock.mock.calls[0] as unknown as [string, RequestInit])[1].body);
    expect(JSON.parse(body).member_id).toBe('1234');
    expect(body).not.toContain('Ayşe');
    expect(body).not.toContain('ayse@ornek.com');
    delete g.PAGE_TYPE;
  });

  it('sebebi olmayan ürün etiketsiz; en fazla 3 ürün; biçimi bozuk kart ve platform atlanır', async () => {
    vi.stubGlobal('fetch', reply({ platform: '<script>', products: [CARD, { id: 'x' }, { ...CARD, id: 8 }, { ...CARD, id: 9 }, { ...CARD, id: 10 }], reasons: { 8: 'Sepetine eklemiştin' } }));

    const welcome = await fetchWelcome(CONFIG);

    expect(welcome?.platform).toBeNull();
    expect(welcome?.products.map((p) => [p.id, p.reason])).toEqual([[7, undefined], [8, 'Sepetine eklemiştin'], [9, undefined]]);
  });

  it('ulaşılamazsa ya da hata dönerse null (karşılama yine ürünsüz çıkar)', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('ağ yok')));
    expect(await fetchWelcome(CONFIG)).toBeNull();

    vi.stubGlobal('fetch', reply({}, 403));
    expect(await fetchWelcome(CONFIG)).toBeNull();
  });
});
