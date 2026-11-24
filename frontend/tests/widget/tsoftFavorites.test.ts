import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createTsoftFavorites, parseFavoriteList } from '../../src/widget/platforms/tsoft/favorites';

// T-Soft favorileri (2026-11-23 gece; temanın common.js → components.favourite'i ve endpoint.js'i GET ile okundu).
// Mağazaya istek yok: fetch ve temanın bileşeni sahte.

const g = globalThis as unknown as Record<string, unknown>;

function response(body: unknown): Response {
  return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'text/html; charset=UTF-8' } });
}

beforeEach(() => {
  g.MEMBER_INFO = { ID: '55' };
  g.PAGE_LINK = { MEMBER_SHOPPING_LIST: 'uye-alisveris-listesi' };
});

afterEach(() => {
  for (const name of ['MEMBER_INFO', 'PAGE_LINK', 'components']) delete g[name];
  vi.unstubAllGlobals();
});

describe('T-Soft favorileri', () => {
  it('sadece giriş yapmış üye', () => {
    expect(createTsoftFavorites().available()).toBe(true);
    g.MEMBER_INFO = { ID: 0 };
    expect(createTsoftFavorites().available()).toBe(false);
  });

  it('temanın bileşeni varsa ekle / çıkar onunla (tema kendi depolamasını, sunucuyu ve kalpleri günceller); istek atılmaz', async () => {
    const stored: string[] = [];
    const theme = {
      add: vi.fn(async (ids: string[]) => {
        stored.push(...ids);
      }),
      remove: vi.fn(async (ids: string[]) => {
        for (const id of ids) stored.splice(stored.indexOf(id), 1);
      }),
      getFavorites: () => [...stored],
      fetchFavorites: vi.fn(async () => {}),
    };
    g.components = { favourite: theme };
    const fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
    const favorites = createTsoftFavorites();

    expect(await favorites.add('780')).toEqual({ ok: true });
    expect(theme.add).toHaveBeenCalledWith(['780'], false);
    expect(await favorites.ids()).toEqual(['780']);
    expect(await favorites.remove('780')).toEqual({ ok: true });
    expect(theme.remove).toHaveBeenCalledWith(['780'], false);
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('bileşen yoksa temanın uçları: ekle ids[] = "{id}-0" + cat_id 1, çıkar products[]', async () => {
    const fetchMock = vi.fn(async () => response({ status: 1 }));
    vi.stubGlobal('fetch', fetchMock);
    const favorites = createTsoftFavorites();

    expect(await favorites.add('780')).toEqual({ ok: true });
    const [addUrl, addInit] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(addUrl).toBe('/srv/service/profile/add-to-fav-list');
    expect(addInit.method).toBe('POST');
    expect((addInit.body as FormData).getAll('ids[]')).toEqual(['780-0']);
    expect((addInit.body as FormData).get('cat_id')).toBe('1');

    expect(await favorites.remove('780')).toEqual({ ok: true });
    const [removeUrl, removeInit] = fetchMock.mock.calls[1] as unknown as [string, RequestInit];
    expect(removeUrl).toBe('/srv/service/profile/delete-shopping-products-by-product-id');
    expect((removeInit.body as FormData).getAll('products[]')).toEqual(['780']);

    fetchMock.mockImplementation(async () => response({ status: 0 }));
    expect(await favorites.add('781')).toMatchObject({ ok: false });
  });

  it('liste GET get-shopping-list → CATEGORIES[0].PRODUCTS; bilinmeyen alanlar boş kalır', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => response({ CATEGORIES: [{ PRODUCTS: [{ ID: 780, TITLE: 'Kaban Mont', PRICE_SELL: '1299.90', URL: 'kaban-mont' }, { ID: '781' }] }] })));

    expect(await createTsoftFavorites().list()).toEqual([
      { productId: '780', name: 'Kaban Mont', price: 1299.9, url: '/kaban-mont', imageUrl: null },
      { productId: '781', name: null, price: null, url: null, imageUrl: null },
    ]);
    expect(parseFavoriteList({ status: 0 })).toBeNull();
    expect(createTsoftFavorites().pageUrl()).toBe('/uye-alisveris-listesi');
  });
});
