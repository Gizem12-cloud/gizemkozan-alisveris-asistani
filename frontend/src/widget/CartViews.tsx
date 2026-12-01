import { useEffect, useRef, useState } from 'react';
import { cardInitial, productImage } from './cardMedia';
import { cartSummaryText } from './cart/summaryText';
import type { CartAdapter, CartChangeResult, CartContents, CartLine } from './cart/types';
import { formatPrice } from './format';
import { BACK_TO_SUMMARY, CART_LOCKED_TEXT } from './flows/texts';
import type { CartAddState } from './types';

export const NOT_CHANGED = 'Sepet güncellenemedi, birazdan tekrar dener misin?';

// Eklemeden sonra mağazanın o anki sepeti (cart/load — taze; rakam backend'den gelmez).
function AddedSummary({ cart }: { cart: CartAdapter }) {
  const [text, setText] = useState<string | null>(null);

  useEffect(() => {
    let alive = true;
    cart
      .getContents()
      .then((contents) => alive && contents && setText(cartSummaryText(contents)))
      .catch(() => {});
    return () => {
      alive = false;
    };
  }, [cart]);

  return text ? <span className="tc-cart-added-summary">{text}</span> : null;
}

// Karar 6: doğrudan eklemenin sonucu. "Sepete eklendi ✓" ancak mağaza başarılı dedikten sonra; yanında "Geri al"
// (sadece eklenen adet) ve "Sepete git". Hata olursa mesaj (kart mesajın kartlarında gösterilir).
export function CartAddLine({
  state,
  cart,
  onUndo,
  onShowCart,
}: {
  state: CartAddState;
  cart: CartAdapter | null;
  onUndo: (state: CartAddState) => Promise<string | null>;
  // 2026-11-24: "Sepetimi göster" — sepet listesi sohbette (taze cart/load).
  onShowCart?: () => void;
}) {
  const [undoing, setUndoing] = useState(false);
  const [undoError, setUndoError] = useState<string | null>(null);
  const cartUrl = cart?.cartUrl() ?? null;
  const cartLink = cartUrl && <a href={cartUrl}>Sepete git</a>;

  async function handleUndo() {
    if (undoing) return;
    setUndoing(true);
    setUndoError(null);
    const error = await onUndo(state);
    setUndoing(false);
    setUndoError(error);
  }

  switch (state.status) {
    case 'pending':
      return <div className="tc-cart-result" role="status">Sepete ekleniyor…</div>;
    case 'added':
      return (
        <div className="tc-cart-result tc-cart-ok" role="status">
          {state.label ? `Sepete eklendi: ${state.label} ×${state.quantity}` : 'Sepete eklendi ✓'}
          {cart && <AddedSummary cart={cart} />}
          {cart && (
            <button type="button" className="tc-link-button" onClick={handleUndo} disabled={undoing}>
              {undoing ? 'Geri alınıyor…' : 'Geri al'}
            </button>
          )}
          {cart && onShowCart && (
            <button type="button" className="tc-link-button" onClick={onShowCart}>
              Sepetimi göster
            </button>
          )}
          {cartLink}
          {undoError && <span className="tc-cart-error">{undoError}</span>}
        </div>
      );
    case 'failed':
      return (
        <div className="tc-cart-result tc-cart-error" role="alert">
          {state.message || 'Ürün sepete eklenemedi.'}
          {state.url && <a href={state.url}>Ürün sayfasına git</a>}
        </div>
      );
    case 'undone':
      return (
        <div className="tc-cart-result" role="status">
          Geri alındı.{cartLink}
        </div>
      );
    case 'unknown':
      return (
        <div className="tc-cart-result" role="status">
          Ekleme yarıda kaldı; sepetini kontrol edebilirsin.{cartLink}
        </div>
      );
  }
}

type ListState = { status: 'loading' } | { status: 'error' } | { status: 'ready'; contents: CartContents };

// Tur 8 (karar N): sepet listesi. Her satırda fotoğraf, ad, varyant, adet, tutar; − / + / × (müşterinin kendi
// bastığı × ile çıkarma, karar E). Paket ve paket parçaları sadece bilgi. Her açılışta ve her değişiklikte mağazadan
// yeniden okunur (oturuma yazılmaz). version: başka yerden yapılan ekleme/geri almadan sonra yenilensin.
// onCheckout (Tur B): sepet doluysa "Siparişi tamamla" butonu — sipariş hazırlığı kartını açar.
export function CartListView({
  cart,
  version,
  onChanged,
  onCheckout,
  onLoaded,
  paymentLock = null,
  orderPage = false,
}: {
  cart: CartAdapter;
  version: number;
  onChanged: () => void;
  onCheckout?: () => void;
  // Gece işi S: sipariş akışında ödeme seçildi — liste salt okunur, not + [Özet'e dön] (mağazaya sepet isteği gitmez).
  paymentLock?: { onBackToSummary: () => void } | null;
  // Gece işi B4: mağazanın ödeme sayfasında liste her zaman salt okunur (kilitli sepetin notu + sitenin sepet sayfası).
  orderPage?: boolean;
  // Liste okununca (mesaja kısa özet yazılır: liste kapanınca "Sepetin: 4 ürün · 2.448,70 TL").
  onLoaded?: (contents: CartContents) => void;
}) {
  const [state, setState] = useState<ListState>({ status: 'loading' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // Sekme yeniden görünür olunca ya da pencere odak alınca artar: sepet sayfasında (başka sekmede) yapılan
  // değişiklikler (adet, silme, paket içeriği) açık listeye yansır (Gizem, 2026-10-20).
  const [refresh, setRefresh] = useState(0);
  const cartUrl = cart.cartUrl();

  useEffect(() => {
    const reload = () => {
      if (document.visibilityState === 'visible') setRefresh((n) => n + 1);
    };
    document.addEventListener('visibilitychange', reload);
    window.addEventListener('focus', reload);

    return () => {
      document.removeEventListener('visibilitychange', reload);
      window.removeEventListener('focus', reload);
    };
  }, []);

  // onLoaded her çizimde yeni bir fonksiyon: ref'ten okunur (liste sadece sepet / sürüm değişince yeniden okunur).
  const loadedRef = useRef(onLoaded);
  useEffect(() => {
    loadedRef.current = onLoaded;
  });
  useEffect(() => {
    let alive = true;
    cart
      .getContents()
      .then((contents) => {
        if (!alive) return;
        setState(contents ? { status: 'ready', contents } : { status: 'error' });
        if (contents) loadedRef.current?.(contents);
      })
      .catch(() => alive && setState({ status: 'error' }));

    return () => {
      alive = false;
    };
  }, [cart, version, refresh]);

  async function run(operation: () => Promise<CartChangeResult>) {
    if (busy) return;
    setBusy(true);
    setError(null);
    try {
      const result = await operation();
      if (!result.ok) setError(result.message);
    } catch {
      setError(NOT_CHANGED);
    }
    setBusy(false);
    onChanged();
  }

  if (state.status === 'loading') {
    return <div className="tc-cart-list tc-cart-list-loading">Sepet yükleniyor…</div>;
  }

  if (state.status === 'error') {
    return (
      <div className="tc-cart-list">
        <div className="tc-cart-list-empty">Sepet şu an okunamadı.</div>
        {cartUrl && <a className="tc-cart-link" href={cartUrl}>Sepete git</a>}
      </div>
    );
  }

  const { lines } = state.contents;
  const siteLocked = state.contents.locked === true || orderPage;
  const locked = siteLocked || paymentLock !== null;

  return (
    <div className="tc-cart-list" aria-busy={busy}>
      {/* Yazılı cevap: listeyle aynı cevaptan (o anki sepet), Türkçe tutar. */}
      <div className="tc-cart-list-summary" role="status">
        {cartSummaryText(state.contents)}
      </div>
      {error && <div className="tc-cart-result tc-cart-error" role="alert">{error}</div>}
      {siteLocked && <div className="tc-cart-list-note">Ödeme adımındasın; sepeti değiştirmek için sitenin sepet sayfasına dönebilirsin.</div>}
      {lines.length > 0 && (
        <ul className="tc-cart-lines">
          {lines.map((line) => (
            <CartLineRow
              key={`${line.productId}:${line.variantId ?? ''}:${line.role}`}
              line={line}
              busy={busy}
              readonly={locked === true}
              onQuantity={(quantity) => run(() => cart.setQuantity(line.productId, line.variantId, quantity))}
              onRemove={() => run(() => cart.removeLine(line.productId, line.variantId))}
            />
          ))}
        </ul>
      )}
      <div className="tc-cart-list-footer">
        {cartUrl && <a className="tc-cart-link" href={cartUrl}>Sepete git</a>}
      </div>
      {paymentLock && !siteLocked && (
        <>
          <div className="tc-cart-list-note">{CART_LOCKED_TEXT}</div>
          <div className="tc-flow-actions">
            <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={paymentLock.onBackToSummary}>
              {BACK_TO_SUMMARY}
            </button>
          </div>
        </>
      )}
      {onCheckout && lines.length > 0 && !locked && (
        <div className="tc-flow-actions">
          <button type="button" className="tc-flow-button" onClick={onCheckout} disabled={busy}>
            Siparişi tamamla
          </button>
        </div>
      )}
    </div>
  );
}

// Sepet listesi ve sipariş kartının Özet adımı (2026-12-01) aynı satırı kullanır.
export function CartLineRow({
  line,
  busy,
  readonly,
  onQuantity,
  onRemove,
}: {
  line: CartLine;
  busy: boolean;
  readonly: boolean;
  onQuantity: (quantity: number) => void;
  onRemove: () => void;
}) {
  const image = productImage(line.imageUrl);
  const editable = line.role === 'item' && !readonly;
  const canDecrease = line.quantity - line.step >= line.min;
  const canIncrease = line.max === null || line.quantity + line.step <= line.max;

  return (
    <li className={`tc-cart-line${line.role === 'package-part' ? ' tc-cart-line-part' : ''}`}>
      <div className="tc-cart-line-media" aria-hidden="true">
        {image ? <img src={image} alt="" loading="lazy" decoding="async" /> : <span className="tc-card-initial">{cardInitial(line.title)}</span>}
      </div>
      <div className="tc-cart-line-body">
        {line.url ? (
          <a className="tc-cart-line-title" href={line.url}>
            {line.title}
          </a>
        ) : (
          <div className="tc-cart-line-title">{line.title}</div>
        )}
        {line.variantName && <div className="tc-cart-line-meta">{line.variantName}</div>}
        {line.role === 'package' && <div className="tc-cart-line-meta">Paketi sepet sayfasında düzenleyebilirsin.</div>}
        {line.role === 'package-part' && <div className="tc-cart-line-meta">Paket içeriği</div>}
        <div className="tc-cart-line-bottom">
          {editable ? (
            <div className="tc-qty" role="group" aria-label={`${line.title} adedi`}>
              <button
                type="button"
                className="tc-qty-button"
                onClick={() => onQuantity(line.quantity - line.step)}
                disabled={busy || !canDecrease}
                aria-label="Bir azalt"
              >
                −
              </button>
              <span className="tc-qty-value">{line.quantity}</span>
              <button
                type="button"
                className="tc-qty-button"
                onClick={() => onQuantity(line.quantity + line.step)}
                disabled={busy || !canIncrease}
                aria-label="Bir artır"
              >
                +
              </button>
            </div>
          ) : (
            <span className="tc-cart-line-meta">{line.quantity} adet</span>
          )}
          {line.lineTotal !== null && <span className="tc-cart-line-price">{formatPrice(line.lineTotal)}</span>}
        </div>
      </div>
      {editable && (
        <button type="button" className="tc-cart-remove" onClick={onRemove} disabled={busy} aria-label={`${line.title} sepetten çıkar`}>
          ×
        </button>
      )}
    </li>
  );
}
