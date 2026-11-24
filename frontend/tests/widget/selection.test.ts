import { describe, expect, it } from 'vitest';
import {
  canAddToCart,
  changingOptions,
  displayPrice,
  initialSelection,
  selectedVariant,
  selectValue,
  sortOptionValues,
  valueState,
} from '../../src/widget/cart/selection';
import type { CardVariant, ProductCard } from '../../src/widget/types';

// Seçenekler sıralı: { Renk: 'Siyah', Beden: 'M' } → [{ name: 'Renk', … }, { name: 'Beden', … }]
function variant(id: string, options: Record<string, string>, inStock = true, price = '799.00'): CardVariant {
  return {
    id,
    options: Object.entries(options).map(([name, value]) => ({ name, value })),
    in_stock: inStock,
    price,
  };
}

function card(variants: CardVariant[], extra: Partial<ProductCard> = {}): ProductCard {
  return {
    id: 1,
    name: 'Örnek Ürün',
    brand: null,
    color: null,
    price: '799.00',
    stock: 1,
    stock_quantity_known: false,
    external_id: '774',
    variants,
    ...extra,
  };
}

// Siyah S ve Beyaz M stokta; Siyah M ve Kırmızı S stokta yok (Kırmızı hiçbir bedende yok).
function mixedCard(): ProductCard {
  return card([
    variant('1', { Renk: 'Siyah', Beden: 'S' }),
    variant('2', { Renk: 'Siyah', Beden: 'M' }, false),
    variant('3', { Renk: 'Beyaz', Beden: 'M' }),
    variant('4', { Renk: 'Kırmızı', Beden: 'S' }, false),
  ]);
}

describe('kartta seçenekler (karar 1)', () => {
  it('sadece değişen seçenek için buton çıkar', () => {
    const tekRenk = card([
      variant('808', { Renk: 'Sarı', Beden: 'L' }),
      variant('809', { Renk: 'Sarı', Beden: 'XS' }),
      variant('812', { Renk: 'Sarı', Beden: 'M' }),
    ]);
    const bedensiz = card([variant('1', { Renk: 'Siyah' }), variant('2', { Renk: 'Kahverengi' })]);
    const tekVaryant = card([variant('1', { Renk: 'Siyah' })]);

    expect(changingOptions(tekRenk)).toEqual([{ name: 'Beden', values: ['XS', 'M', 'L'] }]);
    expect(changingOptions(bedensiz)).toEqual([{ name: 'Renk', values: ['Siyah', 'Kahverengi'] }]);
    expect(changingOptions(tekVaryant)).toEqual([]);
    // Seçilecek bir şey yoksa doğrudan "Sepete ekle".
    expect(canAddToCart(tekVaryant, {})).toBe(true);
    expect(selectedVariant(tekVaryant, {})?.id).toBe('1');
  });

  it('varyantsız ürün seçimsiz eklenir', () => {
    const stokta = card([], { stock: 1 });
    const stoksuz = card([], { stock: 0 });

    expect(changingOptions(stokta)).toEqual([]);
    expect(selectedVariant(stokta, {})).toBeNull();
    expect(canAddToCart(stokta, {})).toBe(true);
    expect(canAddToCart(stoksuz, {})).toBe(false);
  });

  it('bütün değişen seçenekler seçilmeden eklenemez', () => {
    const c = card([
      variant('1', { Renk: 'Siyah', Beden: 'S' }),
      variant('2', { Renk: 'Beyaz', Beden: 'S' }),
      variant('3', { Renk: 'Beyaz', Beden: 'M' }),
    ]);

    expect(canAddToCart(c, { Renk: 'Beyaz' })).toBe(false);
    expect(selectedVariant(c, { Renk: 'Beyaz' })).toBeNull();
    expect(selectedVariant(c, { Renk: 'Beyaz', Beden: 'M' })?.id).toBe('3');
    expect(canAddToCart(c, { Renk: 'Beyaz', Beden: 'M' })).toBe(true);
  });

  it('değerler anlamlı sırada', () => {
    expect(sortOptionValues(['L', 'XS', 'XL', 'S', 'M'])).toEqual(['XS', 'S', 'M', 'L', 'XL']);
    expect(sortOptionValues(['42', '40', '41'])).toEqual(['40', '41', '42']);
    expect(sortOptionValues(['512 GB', '64 GB', '256 GB', '128 GB'])).toEqual(['64 GB', '128 GB', '256 GB', '512 GB']);
    // Bilinen bir düzen yoksa katalogdaki ilk görülme sırası.
    expect(sortOptionValues(['Siyah', 'Beyaz', 'Mavi'])).toEqual(['Siyah', 'Beyaz', 'Mavi']);
  });
});

describe('stok durumları (karar 3, H, çarpı)', () => {
  it('değerin üç durumunu ayırır: seçilebilir, uyuşmuyor, stokta yok', () => {
    const c = mixedCard();
    const secim = { Renk: 'Siyah', Beden: 'S' };

    expect(valueState(c, secim, 'Renk', 'Siyah')).toBe('available');
    // Beyaz stokta var ama S bedeni yok: soluk, basılabilir.
    expect(valueState(c, secim, 'Renk', 'Beyaz')).toBe('conflict');
    // Siyah M stokta değil ama Beyaz M var: soluk, basılabilir.
    expect(valueState(c, { Renk: 'Siyah' }, 'Beden', 'M')).toBe('conflict');
    // Kırmızı hiçbir bedende stokta değil: çarpılı, basılamaz — seçimden bağımsız.
    expect(valueState(c, secim, 'Renk', 'Kırmızı')).toBe('soldout');
    expect(valueState(c, {}, 'Renk', 'Kırmızı')).toBe('soldout');
    // Stokta olmayan değer de listede kalır (çarpılı gösterilir).
    expect(changingOptions(c).find((o) => o.name === 'Renk')?.values).toContain('Kırmızı');
  });

  it('uyuşmayan değere basınca diğer seçim temizlenir, takılma olmaz', () => {
    const c = mixedCard();

    const beyaz = selectValue(c, { Renk: 'Siyah', Beden: 'S' }, 'Renk', 'Beyaz');
    expect(beyaz).toEqual({ Renk: 'Beyaz' });
    expect(valueState(c, beyaz, 'Beden', 'M')).toBe('available');

    const beyazM = selectValue(c, beyaz, 'Beden', 'M');
    expect(beyazM).toEqual({ Renk: 'Beyaz', Beden: 'M' });
    expect(selectedVariant(c, beyazM)?.id).toBe('3');
    expect(canAddToCart(c, beyazM)).toBe(true);

    // Uyuşan seçim korunur.
    expect(selectValue(c, { Renk: 'Siyah' }, 'Beden', 'S')).toEqual({ Renk: 'Siyah', Beden: 'S' });
  });

  it('hiçbir kombinasyonda stokta olmayan değere basılamaz', () => {
    const c = mixedCard();
    const secim = { Renk: 'Siyah', Beden: 'S' };

    expect(selectValue(c, secim, 'Renk', 'Kırmızı')).toEqual(secim);
    expect(selectValue(c, {}, 'Renk', 'Kırmızı')).toEqual({});
    expect(canAddToCart(c, { Renk: 'Siyah', Beden: 'M' })).toBe(false);
  });
});

describe('hazır seçili renk (karar 2)', () => {
  it('sadece stokta olan hazır seçili değer başlangıç seçimi olur', () => {
    const variants = [
      variant('1', { Renk: 'Siyah', Beden: 'S' }),
      variant('2', { Renk: 'Beyaz', Beden: 'S' }),
      variant('3', { Renk: 'Kırmızı', Beden: 'S' }, false),
    ];

    expect(initialSelection(card(variants, { preselected: { Renk: 'Siyah' } }))).toEqual({ Renk: 'Siyah' });
    expect(initialSelection(card(variants, { preselected: { Renk: 'Kırmızı' } }))).toEqual({});
    expect(initialSelection(card(variants, { preselected: { Renk: 'Yeşil' } }))).toEqual({});
    expect(initialSelection(card(variants))).toEqual({});
  });
});

describe('fiyat (karar 4, I)', () => {
  it('seçim tamamlanmamışken farklı fiyatlarda en düşüğü "…den başlayan" olur', () => {
    const c = card(
      [
        variant('760', { Renk: 'Siyah', Hafıza: '512 GB' }, true, '24000.00'),
        variant('761', { Renk: 'Mavi', Hafıza: '64 GB' }, true, '10999.00'),
        variant('763', { Renk: 'Beyaz', Hafıza: '64 GB' }, true, '10999.00'),
        // Stokta olmayan daha ucuz varyant "başlayan" fiyata girmez.
        variant('764', { Renk: 'Kırmızı', Hafıza: '64 GB' }, false, '8999.00'),
      ],
      { price: '9999.00' },
    );

    // Ürünün ana fiyatı (9.999) kullanılmaz: o fiyata satılan stokta varyant yok.
    expect(displayPrice(c, {})).toEqual({ price: '10999.00', from: true });
    // Kalan stoktaki varyantların fiyatı aynı: düz fiyat.
    expect(displayPrice(c, { Hafıza: '64 GB' })).toEqual({ price: '10999.00', from: false });
    expect(displayPrice(c, { Renk: 'Siyah', Hafıza: '512 GB' })).toEqual({ price: '24000.00', from: false });
  });

  it('varyantsız ya da tek fiyatlı üründe "başlayan" yok', () => {
    expect(displayPrice(card([], { price: '699.00' }), {})).toEqual({ price: '699.00', from: false });

    const tekFiyat = card([variant('1', { Beden: 'S' }), variant('2', { Beden: 'M' })]);
    expect(displayPrice(tekFiyat, {})).toEqual({ price: '799.00', from: false });
  });
});