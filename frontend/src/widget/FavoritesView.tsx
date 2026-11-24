import { useEffect, useState } from 'react';
import type { FavoriteItem, FavoritesAdapter } from './favorites/types';
import { formatPrice } from './format';

// "favorilerimi göster" (2026-11-23 gece): mağazadaki favori listesi (her açılışta mağazadan okunur, oturuma yazılmaz).
// Ad mağazanın cevabında yoksa sohbette gösterilmiş kartlardan (knownNames), o da yoksa ürün kimliği. × favoriden çıkarır.
export function FavoritesView({
  adapter,
  version,
  knownNames,
  onChanged,
}: {
  adapter: FavoritesAdapter;
  version: number;
  knownNames: Record<string, string>;
  onChanged: () => void;
}) {
  const [items, setItems] = useState<FavoriteItem[] | null | undefined>(undefined);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const pageUrl = adapter.pageUrl();

  useEffect(() => {
    let alive = true;
    adapter
      .list()
      .then((list) => alive && setItems(list))
      .catch(() => alive && setItems(null));
    return () => {
      alive = false;
    };
  }, [adapter, version]);

  async function remove(item: FavoriteItem) {
    if (busy) return;
    setBusy(true);
    setError(null);
    const result = await adapter.remove(item.productId).catch(() => ({ ok: false as const, message: 'Favoriler güncellenemedi.' }));
    setBusy(false);
    if (!result.ok) setError(result.message);
    onChanged();
  }

  if (items === undefined) return <div className="tc-cart-list tc-cart-list-loading">Favoriler yükleniyor…</div>;
  if (items === null) return <div className="tc-cart-list"><div className="tc-cart-list-empty">Favorilerin şu an okunamadı.</div></div>;

  return (
    <div className="tc-cart-list tc-favorites" aria-busy={busy}>
      <div className="tc-cart-list-summary" role="status">
        {items.length === 0 ? 'Favori listen boş.' : `Favorilerinde ${items.length} ürün var.`}
      </div>
      {error && <div className="tc-cart-result tc-cart-error" role="alert">{error}</div>}
      {items.length > 0 && (
        <ul className="tc-cart-lines">
          {items.map((item) => {
            const name = item.name ?? knownNames[item.productId] ?? `Ürün ${item.productId}`;
            return (
              <li key={item.productId} className="tc-cart-line">
                <div className="tc-cart-line-body">
                  {item.url ? (
                    <a className="tc-cart-line-title" href={item.url}>
                      {name}
                    </a>
                  ) : (
                    <span className="tc-cart-line-title">{name}</span>
                  )}
                  {item.price !== null && <span className="tc-cart-line-price">{formatPrice(item.price)}</span>}
                </div>
                <button type="button" className="tc-cart-remove" onClick={() => void remove(item)} disabled={busy} aria-label={`${name} favorilerden çıkar`}>
                  ×
                </button>
              </li>
            );
          })}
        </ul>
      )}
      {pageUrl && (
        <div className="tc-cart-list-footer">
          <a className="tc-cart-link" href={pageUrl}>
            Favorilerim
          </a>
        </div>
      )}
    </div>
  );
}
