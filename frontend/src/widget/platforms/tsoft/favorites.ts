import type { FavoriteItem, FavoriteResult, FavoritesAdapter } from '../../favorites/types';
import { isRecord, pageLink, readGlobal, sameOriginPath, storeRequest } from './common';
import { readTsoftMemberId } from './member';

// T-Soft favorileri (2026-11-23 gece). Kaynak: temanın kendi kodu, sadece GET ile okundu (resources/assets/js/common.js →
// components.favourite; endpoint.js → SET_FAVOURITE / GET_FAVOURITE / REMOVE_FAVOURITE):
//   - Liste: GET /srv/service/profile/get-shopping-list → CATEGORIES[0].PRODUCTS[] (ID; diğer alanlar temanın JS'inde
//     okunmuyor — ad / fiyat / bağlantı alanları tahmin, K kontrolü raporda).
//   - Ekle: POST /srv/service/profile/add-to-fav-list (FormData: ids[] = "{ürün}-0", fetch = true, cat_id = 1) → status.
//   - Çıkar: POST /srv/service/profile/delete-shopping-products-by-product-id (FormData: products[] = ürün) → status.
//   - Tema listeyi localStorage'da da tutar (favorite_products, favorites_server…) ve sayfadaki kalp / sayaçları oradan
//     günceller. Bu yüzden widget önce temanın kendi bileşenini kullanır (components.favourite.add / remove — tema
//     kendi depolamasını, sunucuyu ve sayfadaki kalpleri günceller); bileşen yoksa uçlara doğrudan istek atar.
// Sadece giriş yapmış üye (tema da misafirde giriş penceresi açıyor). İstekler mağazanın kendi adresine, müşterinin
// çerezleriyle; bizim backend'e hiçbir şey gitmez.

declare const components: unknown;

const LIST_URL = '/srv/service/profile/get-shopping-list';
const ADD_URL = '/srv/service/profile/add-to-fav-list';
const REMOVE_URL = '/srv/service/profile/delete-shopping-products-by-product-id';
const FAILED = 'Favoriler şu an güncellenemedi, birazdan tekrar dener misin?';

type ThemeFavourite = {
  add: (ids: string[], message?: boolean) => Promise<unknown>;
  remove: (ids: string[], message?: boolean) => Promise<unknown>;
  getFavorites: () => unknown;
  fetchFavorites?: () => Promise<unknown>;
};

export function createTsoftFavorites(): FavoritesAdapter {
  return {
    available: () => readTsoftMemberId() !== undefined,

    async ids() {
      const theme = themeFavourite();
      if (theme) {
        try {
          await theme.fetchFavorites?.();
          const ids = theme.getFavorites();
          if (Array.isArray(ids)) return ids.map(String);
        } catch {
          // Temanın bileşeni hata verdi: listeden okunur.
        }
      }
      const list = await readList();
      return list === null ? null : list.map((item) => item.productId);
    },

    async list() {
      const list = await readList();
      if (list === null) return null;
      // Temada henüz sunucuya gitmemiş değişiklikler olabilir: kimlikler temanın kopyasından (varsa).
      const theme = themeFavourite();
      const ids = theme ? safeIds(theme) : null;
      if (ids === null) return list;

      return ids.map((id) => list.find((item) => item.productId === id) ?? { productId: id, name: null, price: null, url: null, imageUrl: null });
    },

    async add(productId) {
      const theme = themeFavourite();
      if (theme) {
        try {
          await theme.add([productId], false);
          if (safeIds(theme)?.includes(productId)) return { ok: true };
        } catch {
          // Doğrudan isteğe düşülür.
        }
      }
      const form = new FormData();
      form.append('ids[]', `${productId}-0`);
      form.append('fetch', 'true');
      form.append('cat_id', '1');
      return statusResult(await storeRequest('POST', ADD_URL, form));
    },

    async remove(productId) {
      const theme = themeFavourite();
      if (theme) {
        try {
          await theme.remove([productId], false);
          if (!safeIds(theme)?.includes(productId)) return { ok: true };
        } catch {
          // Doğrudan isteğe düşülür.
        }
      }
      const form = new FormData();
      form.append('products[]', productId);
      return statusResult(await storeRequest('POST', REMOVE_URL, form));
    },

    pageUrl: () => pageLink('MEMBER_SHOPPING_LIST'),
  };
}

function themeFavourite(): ThemeFavourite | null {
  const all = readGlobal(() => (typeof components === 'undefined' ? undefined : components));
  const favourite = isRecord(all) ? all.favourite : undefined;

  return isRecord(favourite) && typeof favourite.add === 'function' && typeof favourite.remove === 'function' && typeof favourite.getFavorites === 'function'
    ? (favourite as unknown as ThemeFavourite)
    : null;
}

function safeIds(theme: ThemeFavourite): string[] | null {
  try {
    const ids = theme.getFavorites();
    return Array.isArray(ids) ? ids.map(String) : null;
  } catch {
    return null;
  }
}

async function readList(): Promise<FavoriteItem[] | null> {
  const response = await storeRequest('GET', LIST_URL);
  return response === null || response.httpStatus >= 400 ? null : parseFavoriteList(response.body);
}

// CATEGORIES[0].PRODUCTS[] (temanın fetchFavorites'i gibi ilk liste). Ad / fiyat / bağlantı / resim alanları bilinen
// adlar sırayla denenir; bulunamazsa boş (widget kimlikle gösterir).
export function parseFavoriteList(body: unknown): FavoriteItem[] | null {
  if (!isRecord(body) || !Array.isArray(body.CATEGORIES)) return null;
  const first = body.CATEGORIES[0];
  const products = isRecord(first) && Array.isArray(first.PRODUCTS) ? first.PRODUCTS : [];

  return products.flatMap((raw): FavoriteItem[] => {
    if (!isRecord(raw) || (typeof raw.ID !== 'string' && typeof raw.ID !== 'number')) return [];
    const name = firstText(raw, ['TITLE', 'NAME', 'PRODUCT_NAME', 'PRODUCT_TITLE']);
    const price = firstNumber(raw, ['PRICE_SELL', 'TOTAL_SALE_PRICE', 'SALE_PRICE', 'PRICE', 'PRICE_TOTAL']);
    const link = firstText(raw, ['URL', 'LINK', 'SEO_LINK', 'PRODUCT_URL']);
    const image = firstText(raw, ['IMAGE', 'IMAGE_URL', 'PICTURE', 'IMAGE_SMALL']);

    return [{
      productId: String(raw.ID),
      name,
      price,
      url: link ? sameOriginPath(link.startsWith('http') || link.startsWith('/') ? link : `/${link}`) : null,
      imageUrl: image && /^https:\/\//.test(image) ? image : null,
    }];
  });
}

function statusResult(response: Awaited<ReturnType<typeof storeRequest>>): FavoriteResult {
  const body = response?.body;
  return response !== null && response.httpStatus < 400 && isRecord(body) && (body.status === true || Number(body.status) === 1)
    ? { ok: true }
    : { ok: false, message: FAILED };
}

function firstText(raw: Record<string, unknown>, keys: string[]): string | null {
  for (const key of keys) {
    const value = raw[key];
    if (typeof value === 'string' && value.trim() !== '') return value.trim().slice(0, 200);
  }
  return null;
}

function firstNumber(raw: Record<string, unknown>, keys: string[]): number | null {
  for (const key of keys) {
    const value = typeof raw[key] === 'number' ? raw[key] : typeof raw[key] === 'string' ? Number(String(raw[key]).replace(',', '.')) : NaN;
    if (typeof value === 'number' && Number.isFinite(value) && value > 0) return Math.round(value * 100) / 100;
  }
  return null;
}
