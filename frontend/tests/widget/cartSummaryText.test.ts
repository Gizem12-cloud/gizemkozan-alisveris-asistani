import { describe, expect, it } from 'vitest';
import { cartSnapshot, cartSnapshotText, cartSummaryText } from '../../src/widget/cart/summaryText';
import type { CartContents, CartLine } from '../../src/widget/cart/types';

// "sepetimde ne var" yazılı cevabı (2026-11-23): mağazanın o anki sepetinden, listeyle aynı sayılar, Türkçe tutar.
// Eski hata: sayfa değişkenlerinden "24 ürün, 51632.9 TL" (gerçek sepet 2 ürün, 2.700 TL).

function line(overrides: Partial<CartLine>): CartLine {
  return {
    productId: '1',
    variantId: null,
    title: 'Ürün',
    variantName: '',
    quantity: 1,
    lineTotal: null,
    imageUrl: null,
    url: null,
    min: 1,
    max: null,
    step: 1,
    role: 'item',
    ...overrides,
  };
}

function contents(lines: CartLine[], total: number | null): CartContents {
  return { lines, count: lines.reduce((sum, l) => sum + l.quantity, 0), total };
}

describe('sepet cevabının yazısı', () => {
  it('2 ürün, 2.700 TL → Türkçe biçim', () => {
    expect(cartSummaryText(contents([line({ productId: '1' }), line({ productId: '2' })], 2700))).toBe('Sepetinde 2 ürün var. Toplam tutar: 2.700,00 TL.');
  });

  it('adet kalemden fazlaysa ikisi de yazılır', () => {
    expect(cartSummaryText(contents([line({ quantity: 3 }), line({ productId: '2' })], 51632.9))).toBe(
      'Sepetinde 2 ürün var (toplam 4 adet). Toplam tutar: 51.632,90 TL.',
    );
  });

  it('paketin parçaları ayrı kalem ya da adet sayılmaz', () => {
    const lines = [line({ role: 'package', productId: 'p' }), line({ role: 'package-part', productId: 'a', quantity: 2 }), line({ role: 'package-part', productId: 'b' })];
    expect(cartSummaryText(contents(lines, 1500))).toBe('Sepetinde 1 ürün var. Toplam tutar: 1.500,00 TL.');
  });

  it('tutar bilinmiyorsa sadece kalem; boş sepet', () => {
    expect(cartSummaryText(contents([line({})], null))).toBe('Sepetinde 1 ürün var.');
    expect(cartSummaryText(contents([], 0))).toBe('Sepetin boş.');
  });
});

// 2026-11-24 (madde 14): liste kapandıktan sonra balonda boş "Sepetin:" yerine kısa özet.
describe('sepetin kısa özeti', () => {
  it('kalem, adet ve Türkçe tutar', () => {
    expect(cartSnapshotText({ items: 4, quantity: 4, total: 2448.7 })).toBe('Sepetin: 4 ürün · 2.448,70 TL');
    expect(cartSnapshotText({ items: 4, quantity: 6, total: null })).toBe('Sepetin: 4 ürün (6 adet)');
    expect(cartSnapshotText({ items: 0, quantity: 0, total: null })).toBe('Sepetin boş.');
  });

  it('paket parçaları ayrı kalem sayılmaz', () => {
    const contents: CartContents = {
      lines: [line({ quantity: 2 }), line({ productId: '2', role: 'package' }), line({ productId: '3', role: 'package-part' })],
      count: 4,
      total: 10,
    };
    expect(cartSnapshot(contents)).toEqual({ items: 2, quantity: 3, total: 10 });
  });
});
