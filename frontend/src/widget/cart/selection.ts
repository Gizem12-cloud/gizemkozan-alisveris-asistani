import type { CardVariant, ProductCard } from '../types';

// Kartta varyant seçimi (06 kararları 1-4, H, I, çarpı; KARARLAR.md → Adım 7 → 06). Saf fonksiyonlar: React'e
// ve platforma bağlı değil; seçenek adlarına (Renk, Beden, Hafıza…) göre geneldir.

// Seçilen değerler: { Renk: 'Siyah', Beden: 'M' }.
export type Selection = Record<string, string>;

// Kartta buton olarak gösterilen seçenek: sadece birden fazla değeri olanlar.
export type OptionAxis = { name: string; values: string[] };

// available: seçilebilir. conflict: mevcut seçimle stokta kombinasyonu yok — soluk ama basılabilir (basınca
// uyuşmayan diğer seçimler temizlenir). soldout: hiçbir kombinasyonda stokta yok — çarpılı, basılamaz.
export type ValueState = 'available' | 'conflict' | 'soldout';

// from: seçim tamamlanmadı ve kalan stoktaki varyantların fiyatı farklı → "…TL'den başlayan". price geçerli fiyattır
// (indirimli varsa o — G3); list: gösterilen fiyat indirimliyse liste fiyatı (kartta üstü çizili), değilse yok.
export type DisplayPrice = { price: number | string | null; from: boolean; list?: number | string | null };

// G3: geçerli fiyat — indirimli fiyat liste fiyatından düşükse o.
function effective(price: number | string | null, discount: number | string | null | undefined): number | string | null {
  return price !== null && discount !== undefined && discount !== null && Number(discount) > 0 && Number(discount) < Number(price) ? discount : price;
}

function withList(price: number | string | null, discount: number | string | null | undefined, from: boolean): DisplayPrice {
  const current = effective(price, discount);
  return current !== price ? { price: current, from, list: price } : { price, from };
}

// Sepet adaptörü olmayan kartta (site, eski oturum) ürünün kendi fiyatı; indirim varsa o.
export function cardPrice(card: ProductCard): DisplayPrice {
  return withList(card.price, card.discount_price, false);
}

// Harf bedenlerin bilinen sırası (giyim). Başka değerlerde sayı sırası ya da katalogdaki sıra kullanılır.
const SIZE_ORDER = ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '2XL', 'XXXL', '3XL'];

// Bütün değişen seçenekler; değerler stokta olmasa da listede kalır (çarpılı gösterilir).
export function changingOptions(card: ProductCard): OptionAxis[] {
  const values = new Map<string, string[]>();

  for (const variant of variantsOf(card)) {
    for (const option of variant.options) {
      const list = values.get(option.name) ?? [];
      if (!list.includes(option.value)) list.push(option.value);
      values.set(option.name, list);
    }
  }

  return [...values]
    .filter(([, list]) => list.length > 1)
    .map(([name, list]) => ({ name, values: sortOptionValues(list) }));
}

export function valueState(card: ProductCard, selection: Selection, name: string, value: string): ValueState {
  const inStock = variantsOf(card).filter((variant) => variant.in_stock && optionValue(variant, name) === value);
  if (inStock.length === 0) return 'soldout';

  const others = withoutKey(selection, name);
  return inStock.some((variant) => matches(variant, others)) ? 'available' : 'conflict';
}

// Değere basılınca yeni seçim. Stokta hiç olmayan değer seçimi değiştirmez; diğer seçimler, yeni değerle
// stokta bir kombinasyon oluşturdukları sürece (kartın seçenek sırasıyla) korunur, uyuşmayanlar temizlenir.
export function selectValue(card: ProductCard, selection: Selection, name: string, value: string): Selection {
  if (valueState(card, {}, name, value) === 'soldout') return selection;

  const inStock = variantsOf(card).filter((variant) => variant.in_stock);
  let next: Selection = { [name]: value };

  for (const axis of changingOptions(card)) {
    const current = selection[axis.name];
    if (axis.name === name || current === undefined) continue;

    const candidate = { ...next, [axis.name]: current };
    if (inStock.some((variant) => matches(variant, candidate))) next = candidate;
  }

  return next;
}

// Hazır seçili değer (karar 2) sadece seçenek değişiyorsa ve stoktaysa başlangıç seçimi olur.
export function initialSelection(card: ProductCard): Selection {
  const selection: Selection = {};

  for (const axis of changingOptions(card)) {
    const value = card.preselected?.[axis.name];
    if (value !== undefined && axis.values.includes(value) && valueState(card, selection, axis.name, value) === 'available') {
      selection[axis.name] = value;
    }
  }

  return selection;
}

// Bütün değişen seçenekler seçildiyse o varyant (stoktaki öncelikli); varyantsız üründe ya da eksik seçimde null.
export function selectedVariant(card: ProductCard, selection: Selection): CardVariant | null {
  const variants = variantsOf(card);
  const axes = changingOptions(card);
  if (variants.length === 0 || axes.some((axis) => selection[axis.name] === undefined)) return null;

  const chosen = pick(selection, axes);
  const candidates = variants.filter((variant) => matches(variant, chosen));

  return candidates.find((variant) => variant.in_stock) ?? candidates[0] ?? null;
}

export function canAddToCart(card: ProductCard, selection: Selection): boolean {
  if (variantsOf(card).length === 0) return card.stock > 0;

  return selectedVariant(card, selection)?.in_stock === true;
}

// Seçilen varyantın fiyatı; seçim tamamlanmadıysa kalan stoktaki varyantlardan en düşüğü (fiyatlar farklıysa
// "başlayan"). Ürünün ana fiyatı sadece varyant yoksa ya da stokta kalan varyant yoksa kullanılır (karar I).
export function displayPrice(card: ProductCard, selection: Selection): DisplayPrice {
  const variants = variantsOf(card);
  if (variants.length === 0) return cardPrice(card);

  const chosen = selectedVariant(card, selection);
  if (chosen !== null) return withList(chosen.price, chosen.discount_price, false);

  const partial = pick(selection, changingOptions(card));
  const remaining = variants.filter((variant) => variant.in_stock && matches(variant, partial));
  if (remaining.length === 0) return cardPrice(card);

  // G3: "…TL'den başlayan" geçerli (indirimli) fiyatla.
  const price = (variant: CardVariant) => Number(effective(variant.price, variant.discount_price));
  const cheapest = remaining.reduce((min, variant) => (price(variant) < price(min) ? variant : min));
  const samePrice = remaining.every((variant) => price(variant) === price(cheapest));

  return withList(cheapest.price, cheapest.discount_price, !samePrice);
}

// Harf bedenleri bilinen sırayla; hepsi "sayı + aynı birim" ise (40, 41 / 64 GB, 128 GB) sayı sırasıyla; değilse
// katalogdaki ilk görülme sırası.
export function sortOptionValues(values: string[]): string[] {
  const unique = [...new Set(values)];
  const sizeIndex = (value: string) => SIZE_ORDER.indexOf(value.trim().toUpperCase());

  if (unique.length > 0 && unique.every((value) => sizeIndex(value) >= 0)) {
    return [...unique].sort((a, b) => sizeIndex(a) - sizeIndex(b));
  }

  const measures = unique.map(parseMeasure);
  if (measures.every((m) => m !== null) && new Set(measures.map((m) => m!.unit)).size === 1) {
    return [...unique].sort((a, b) => parseMeasure(a)!.amount - parseMeasure(b)!.amount);
  }

  return unique;
}

function parseMeasure(value: string): { amount: number; unit: string } | null {
  const match = /^(\d+(?:[.,]\d+)?)\s*(\D*)$/.exec(value.trim());
  return match ? { amount: Number(match[1].replace(',', '.')), unit: match[2].trim().toLowerCase() } : null;
}

function variantsOf(card: ProductCard): CardVariant[] {
  return card.variants ?? [];
}

function optionValue(variant: CardVariant, name: string): string | undefined {
  return variant.options.find((option) => option.name === name)?.value;
}

function matches(variant: CardVariant, selection: Selection): boolean {
  return Object.entries(selection).every(([name, value]) => optionValue(variant, name) === value);
}

function withoutKey(selection: Selection, key: string): Selection {
  return Object.fromEntries(Object.entries(selection).filter(([name]) => name !== key));
}

// Seçimin sadece değişen seçeneklere ait kısmı (eski/bozuk anahtarlar eşleşmeyi bozmasın).
function pick(selection: Selection, axes: OptionAxis[]): Selection {
  return Object.fromEntries(
    axes.filter((axis) => selection[axis.name] !== undefined).map((axis) => [axis.name, selection[axis.name]]),
  );
}
