import { describe, expect, it } from 'vitest';
import { bubbleLift } from '../../src/widget/placement';

// 06 Tur 5b (c): sohbet baloncuğu sayfanın altına yapışık sabit öğelerin (çerez onayı, alt menü) üstüne binmez.
// Kutular ekran koordinatında (getBoundingClientRect gibi). Ekran 375×800; baloncuk 60px, sağdan ve alttan 20px,
// yani yatayda 295-355 arası. Sonuç: baloncuğun alttan boşluğu (px).
const VIEW = { width: 375, height: 800 };

function box(left: number, top: number, right: number, bottom: number) {
  return { left, top, right, bottom };
}

describe('baloncuğun alttan boşluğu', () => {
  it('engel yoksa varsayılan 20px', () => {
    expect(bubbleLift([], VIEW)).toBe(20);
  });

  it('alttaki tam genişlik çerez onayının üstüne 12px boşlukla çıkar', () => {
    expect(bubbleLift([box(0, 680, 375, 800)], VIEW)).toBe(132);
  });

  it('birden fazla engelde en yüksek olan belirler', () => {
    expect(bubbleLift([box(0, 740, 375, 800), box(250, 700, 375, 800)], VIEW)).toBe(112);
  });

  it('ekranın büyük kısmını kaplayan katman (ayar penceresi, çekmece) yok sayılır', () => {
    expect(bubbleLift([box(0, 0, 375, 800)], VIEW)).toBe(20);
    expect(bubbleLift([box(0, 300, 375, 800)], VIEW)).toBe(20);
  });

  it('alta yapışık olmayan ya da baloncuğun hizasında olmayan öğe yok sayılır', () => {
    expect(bubbleLift([box(0, 600, 375, 700)], VIEW)).toBe(20);
    expect(bubbleLift([box(0, 700, 200, 800)], VIEW)).toBe(20);
  });

  it('görünmeyen (yüksekliği ya da genişliği sıfır) öğe yok sayılır', () => {
    expect(bubbleLift([box(0, 800, 375, 800)], VIEW)).toBe(20);
    expect(bubbleLift([box(320, 700, 320, 800)], VIEW)).toBe(20);
  });
});