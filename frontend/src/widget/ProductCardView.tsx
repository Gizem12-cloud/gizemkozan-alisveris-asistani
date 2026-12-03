import { useState } from 'react';
import {
  canAddToCart,
  cardPrice,
  changingOptions,
  displayPrice,
  initialSelection,
  selectedVariant,
  selectValue,
  valueState,
  type Selection,
  type ValueState,
} from './cart/selection';
import type { AddToCartResult, CartAdapter } from './cart/types';
import { CartAddLine } from './CartViews';
import { cardInitial, productImage, productLink } from './cardMedia';
import { formatPrice } from './format';
import type { CartAddState, ProductCard } from './types';

type Props = {
  product: ProductCard;
  // null: bu platformda sepet adaptörü yok ya da sayfada gerekenler eksik → kart butonsuz (bugünkü gibi).
  cart: CartAdapter | null;
  // Sohbetten gelen sepete ekleme isteği (karar 6): kart onay kartıdır, eklenecek adet bu.
  requestedQuantity?: number;
  // Başarılı eklemeden sonra (açık sepet listesi yenilensin).
  onCartChanged?: () => void;
  // 2026-11-23 gece: müşteri bu kartta seçim yaptı / ekledi — "bunu", "M ekle" gibi komutların odağı (bizim ürün kimliği).
  onFocus?: (productId: number, selection: Selection) => void;
  // Favori (sadece platform destekliyorsa): kalp butonu.
  favorite?: { active: boolean; onToggle: () => void };
  // Gece işi S: sepet kilitli (ödeme seçildi) — butonlar görünür, basınca not (sepet isteği yok).
  onLocked?: (() => void) | null;
  // Gece işi A8: karttan başarılı eklemede yazıyla eklemedeki satırın aynısı (Geri al · Sepetimi göster · Sepete git).
  // onUndo: null = geri alındı; metin = hata (boş metin: işlendi ama geri alınmadı, ör. sepet kilitli).
  onUndo?: (state: CartAddState) => Promise<string | null>;
  onShowCart?: () => void;
};

type AddState = { status: 'idle' } | { status: 'adding' } | { status: 'done'; result: AddToCartResult; line?: CartAddState };

let cardAddCounter = 0;

const ADD_FAILED = 'Ürün sepete eklenemedi, birazdan tekrar dener misin?';

// Ürün kartı ve sepete ekleme (06 kararları 1-6, H, I, çarpı). Seçim mantığı cart/selection.ts'de; sepet isteği
// platformun adaptöründe. Kart durumu (seçim, "eklendi") oturuma yazılmaz: sayfa değişince kart baştan başlar.
function ProductCardView({ product, cart, requestedQuantity, onCartChanged, onFocus, favorite, onLocked = null, onUndo, onShowCart }: Props) {
  const [selection, setSelection] = useState<Selection>(() => initialSelection(product));
  const [addState, setAddState] = useState<AddState>({ status: 'idle' });

  const meta = [product.brand, product.color].filter(Boolean).join(' · ');
  // Sepet verisi sadece mağaza ürünlerinde var (site kartı ve eski oturum kayıtları butonsuz kalır).
  const externalId = product.external_id;
  // Gece işi 7c-2: fiyatı bayi girişine bağlı ürün sohbetten eklenmez — butonlar ve seçenekler yok, bağlantılar kalır.
  const priceRequiresLogin = product.price_requires_login === true;
  // Gün işi G3: satışa kapalı ürün — fiyat, "Sepete ekle" ve seçenekler yok; bağlantılar kalır.
  const notForSale = product.not_for_sale === true;
  const activeCart = cart !== null && externalId !== undefined && product.variants !== undefined && !priceRequiresLogin && !notForSale ? cart : null;
  const price = activeCart ? displayPrice(product, selection) : cardPrice(product);
  const quantity = requestedQuantity ?? 1;

  function handleSelect(name: string, value: string) {
    if (onLocked) {
      onLocked();
      return;
    }
    const next = selectValue(product, selection, name, value);
    setSelection(next);
    onFocus?.(product.id, next);
    // Önceki eklemenin sonucu başka bir seçime ait; yeni seçimde gösterilmez.
    setAddState((state) => (state.status === 'adding' ? state : { status: 'idle' }));
  }

  async function handleAdd() {
    if (onLocked) {
      onLocked();
      return;
    }
    if (!activeCart || externalId === undefined || addState.status === 'adding' || !canAddToCart(product, selection)) {
      return;
    }

    setAddState({ status: 'adding' });
    onFocus?.(product.id, selection);
    let result: AddToCartResult;
    try {
      result = await activeCart.add({
        productId: externalId,
        variantId: selectedVariant(product, selection)?.id ?? null,
        quantity,
      });
    } catch {
      result = { ok: false, message: ADD_FAILED };
    }
    const variantId = selectedVariant(product, selection)?.id ?? null;
    cardAddCounter += 1;
    const line: CartAddState | undefined =
      result.ok && onUndo ? { id: `card-${Date.now()}-${cardAddCounter}`, productId: product.id, externalId, variantId, quantity, status: 'added' } : undefined;
    setAddState({ status: 'done', result, ...(line ? { line } : {}) });
    if (result.ok) onCartChanged?.();
  }

  // A8: "Geri al" yalnız eklenen adedi düşer; başarılıysa satır "Geri alındı." olur.
  async function undoLine(state: CartAddState): Promise<string | null> {
    if (!onUndo) return null;
    const error = await onUndo(state);
    if (error === null) setAddState((current) => (current.status === 'done' && current.line ? { ...current, line: { ...current.line, status: 'undone' } } : current));
    return error;
  }

  const axes = activeCart ? changingOptions(product) : [];
  const missing = axes.filter((axis) => selection[axis.name] === undefined).map((axis) => axis.name);
  // Tur 5b: ürün sayfası aynı sekmede açılır (sohbet sessionStorage'da, panel yeni sayfada geri gelir).
  const link = productLink(product.url, window.location.origin);
  // Karar K: seçimi ürün sayfasında yapılan ürün (kişiselleştirme formu, paket) karttan eklenmez.
  const pageOnly = product.requires_product_page === true;

  return (
    <div className={`tc-card${requestedQuantity !== undefined ? ' tc-card-confirm' : ''}`}>
      <div className="tc-card-row">
        <CardMedia product={product} link={link} />
        <div className="tc-card-body">
          {favorite && (
            <button
              type="button"
              className={`tc-fav${favorite.active ? ' tc-fav-active' : ''}`}
              onClick={favorite.onToggle}
              aria-pressed={favorite.active}
              aria-label={favorite.active ? 'Favorilerden çıkar' : 'Favorilere ekle'}
              title={favorite.active ? 'Favorilerden çıkar' : 'Favorilere ekle'}
            >
              {favorite.active ? '♥' : '♡'}
            </button>
          )}
          {/* Öneri sebebi (karşılama: "Sepetine eklemiştin") — öneri servisinden. */}
          {product.reason && <div className="tc-card-reason">{product.reason}</div>}
          {link ? (
            <a className="tc-card-name tc-card-name-link" href={link}>
              {product.name}
            </a>
          ) : (
            <div className="tc-card-name">{product.name}</div>
          )}
          {meta && <div className="tc-card-meta">{meta}</div>}
          {priceRequiresLogin ? (
            <div className="tc-card-price-note">Fiyatı görmek için bayi girişi gerekiyor</div>
          ) : notForSale ? (
            <div className="tc-card-price-note">Bu ürün şu an satışta değil</div>
          ) : (
            // 7c-2: fiyatı 0 / boş kartta fiyat satırı yazılmaz ("0,00 TL" yok). G3: indirimde liste fiyatı üstü çizili.
            price.price !== null &&
            Number(price.price) > 0 && (
              <div className="tc-card-price">
                {price.list !== undefined && price.list !== null && <s className="tc-card-price-list">{formatPrice(price.list)}</s>}
                {formatPrice(price.price)}
                {price.from && <span className="tc-card-price-from">'den başlayan</span>}
              </div>
            )
          )}
          <div className="tc-card-stock">{stockLabel(product)}</div>
        </div>
      </div>

      {pageOnly && !notForSale && link && product.stock > 0 && (
        <div className="tc-cart">
          <a className="tc-page-link" href={link}>
            Ürün sayfasında seç
          </a>
        </div>
      )}

      {!pageOnly && activeCart && product.stock > 0 && (
        <div className="tc-cart">
          {axes.map((axis) => (
            <div key={axis.name} className="tc-option" role="group" aria-label={axis.name}>
              <div className="tc-option-name">{axis.name}</div>
              <div className="tc-option-values">
                {axis.values.map((value) => (
                  <OptionButton
                    key={value}
                    value={value}
                    state={valueState(product, selection, axis.name, value)}
                    selected={selection[axis.name] === value}
                    onSelect={() => handleSelect(axis.name, value)}
                  />
                ))}
              </div>
            </div>
          ))}

          {requestedQuantity !== undefined && <div className="tc-cart-quantity">Adet: {quantity}</div>}

          <button
            type="button"
            className="tc-add"
            onClick={handleAdd}
            disabled={addState.status === 'adding' || !canAddToCart(product, selection)}
          >
            {addState.status === 'adding' ? 'Ekleniyor…' : 'Sepete ekle'}
          </button>
          {missing.length > 0 && <div className="tc-cart-hint">{missing.join(' ve ')} seç</div>}

          {addState.status === 'done' &&
            (addState.line ? (
              <CartAddLine state={addState.line} cart={activeCart} onUndo={undoLine} onShowCart={onShowCart} />
            ) : (
              <AddResult result={addState.result} cartUrl={activeCart.cartUrl()} />
            ))}
        </div>
      )}
    </div>
  );
}

// Küçük kare fotoğraf; yoksa ya da yüklenemezse ürünün baş harfiyle gri kutu (json mağazanın kurgusal ürünleri).
// Bağlantı ekran okuyucuya ve klavyeye gizli: aynı bağlantı ürün adında zaten var.
function CardMedia({ product, link }: { product: ProductCard; link: string | null }) {
  const [failed, setFailed] = useState(false);
  const image = failed ? null : productImage(product.image_url);
  const content = image ? (
    <img src={image} alt="" loading="lazy" decoding="async" onError={() => setFailed(true)} />
  ) : (
    <span className="tc-card-initial">{cardInitial(product.name)}</span>
  );

  return link ? (
    <a className="tc-card-media" href={link} tabIndex={-1} aria-hidden="true">
      {content}
    </a>
  ) : (
    <div className="tc-card-media" aria-hidden="true">
      {content}
    </div>
  );
}

// Üç durum (karar 3, H, çarpı): seçilebilir; uyuşmuyor — soluk, basılabilir; stokta yok — çarpılı, basılamaz ve
// ekran okuyucu "Stokta yok" der. Fark sadece renkle verilmez (çarpı + etiket).
function OptionButton({ value, state, selected, onSelect }: { value: string; state: ValueState; selected: boolean; onSelect: () => void }) {
  const soldOut = state === 'soldout';

  return (
    <button
      type="button"
      className={`tc-opt tc-opt-${state}${selected ? ' tc-opt-selected' : ''}`}
      onClick={onSelect}
      disabled={soldOut}
      aria-pressed={selected}
      aria-label={soldOut ? `${value}, Stokta yok` : undefined}
      title={soldOut ? 'Stokta yok' : state === 'conflict' ? 'Bu seçimle stokta yok; seçersen diğer seçim değişir' : undefined}
    >
      {value}
    </button>
  );
}

function AddResult({ result, cartUrl }: { result: AddToCartResult; cartUrl: string | null }) {
  if (result.ok) {
    return (
      <div className="tc-cart-result tc-cart-ok" role="status">
        Sepete eklendi ✓{cartUrl && <a href={cartUrl}>Sepete git</a>}
      </div>
    );
  }

  return (
    <div className="tc-cart-result tc-cart-error" role="alert">
      {result.message || ADD_FAILED}
      {result.url && <a href={result.url}>Ürün sayfasına git</a>}
    </div>
  );
}

// Adet sadece backend "biliniyor" derse gösterilir (frontend tahmin etmez); alan yoksa da gösterilmez.
function stockLabel(product: ProductCard): string {
  if (product.stock <= 0) {
    return 'Stokta yok';
  }

  return product.stock_quantity_known === true ? `Stok: ${product.stock}` : 'Stokta var';
}

export default ProductCardView;
