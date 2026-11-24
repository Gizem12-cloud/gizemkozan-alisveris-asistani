// Platformdan bağımsız favori arayüzü (2026-11-23 gece; sepet adaptörü gibi). Her platformun uygulaması
// src/widget/platforms/<platform>/favorites.ts'te; widget'ın geri kalanı sadece bu arayüzü bilir. Favoriler sadece üye
// içindir (misafire giriş kartı). Favori listesi mağazada, müşterinin oturumuyla; bizim backend'e gitmez.

export type FavoriteItem = {
  // Platformdaki ürün kimliği (kartın external_id'si).
  productId: string;
  name: string | null;
  price: number | null;
  url: string | null;
  imageUrl: string | null;
};

export type FavoriteResult = { ok: true } | { ok: false; message: string };

export interface FavoritesAdapter {
  // Giriş yapmış üye mi (favoriler sadece üyede).
  available(): boolean;
  // Favori ürünler; okunamazsa null.
  list(): Promise<FavoriteItem[] | null>;
  // Sadece kimlikler (kalp butonları için; hızlı).
  ids(): Promise<string[] | null>;
  add(productId: string): Promise<FavoriteResult>;
  remove(productId: string): Promise<FavoriteResult>;
  // Mağazanın favori sayfası; bilinmiyorsa null.
  pageUrl(): string | null;
}
