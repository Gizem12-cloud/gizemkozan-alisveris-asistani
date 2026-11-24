import { createDevFavorites } from '../platforms/dev/favorites';
import { createTsoftFavorites } from '../platforms/tsoft/favorites';
import type { FavoritesAdapter } from './types';

// Favori adaptörü backend'in gönderdiği platformdan seçilir (sepet ve sipariş adaptörleri gibi). Yeni bir altyapı için
// bu tabloya bir satır ve platforms/<platform>/favorites.ts eklenir.
const FACTORIES: Record<string, () => FavoritesAdapter> = {
  tsoft: createTsoftFavorites,
  json: createDevFavorites,
};

const instances = new Map<string, FavoritesAdapter>();

export function favoritesAdapterFor(platform: string | null): FavoritesAdapter | null {
  if (platform === null || !Object.hasOwn(FACTORIES, platform)) return null;

  let adapter = instances.get(platform);
  if (!adapter) {
    adapter = FACTORIES[platform]();
    instances.set(platform, adapter);
  }

  return adapter;
}
