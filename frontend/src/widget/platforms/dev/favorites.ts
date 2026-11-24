import type { FavoriteItem, FavoritesAdapter } from '../../favorites/types';

// Geliştirme favorileri (platform json): hiçbir mağazaya istek atmaz. Sadece ürün kimlikleri ve adları sessionStorage
// 'tsoftchat:devfavorites'te (kişisel veri değil). Üyelik geliştirme hesabından ('tsoftchat:devaccount').

const KEY = 'tsoftchat:devfavorites';
const ACCOUNT_KEY = 'tsoftchat:devaccount';

type Stored = { productId: string; name: string | null };

export function createDevFavorites(): FavoritesAdapter {
  return {
    available: () => loggedIn(),
    async list() {
      return read().map((item): FavoriteItem => ({ productId: item.productId, name: item.name, price: null, url: null, imageUrl: null }));
    },
    async ids() {
      return read().map((item) => item.productId);
    },
    async add(productId) {
      if (!loggedIn()) return { ok: false, message: 'Favoriler için giriş yapmalısın.' };
      const items = read();
      if (!items.some((item) => item.productId === productId)) items.push({ productId, name: devName(productId) });
      write(items);
      return { ok: true };
    },
    async remove(productId) {
      write(read().filter((item) => item.productId !== productId));
      return { ok: true };
    },
    pageUrl: () => null,
  };
}

// Sohbette gösterilen kartların adı geliştirme sayfasında bilinmiyor: kimlikten okunur bir ad.
function devName(productId: string): string {
  return `Ürün ${productId}`;
}

function loggedIn(): boolean {
  try {
    const raw = window.sessionStorage.getItem(ACCOUNT_KEY);
    return raw !== null && (JSON.parse(raw) as { loggedIn?: unknown }).loggedIn === true;
  } catch {
    return false;
  }
}

function read(): Stored[] {
  try {
    const data: unknown = JSON.parse(window.sessionStorage.getItem(KEY) ?? '[]');
    return Array.isArray(data)
      ? data.flatMap((item): Stored[] =>
          typeof item === 'object' && item !== null && typeof (item as Stored).productId === 'string'
            ? [{ productId: (item as Stored).productId, name: typeof (item as Stored).name === 'string' ? (item as Stored).name : null }]
            : [],
        )
      : [];
  } catch {
    return [];
  }
}

function write(items: Stored[]): void {
  try {
    window.sessionStorage.setItem(KEY, JSON.stringify(items));
  } catch {
    // Depolama kapalı.
  }
}
