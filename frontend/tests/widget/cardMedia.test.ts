import { describe, expect, it } from 'vitest';
import { cardInitial, productImage, productLink } from '../../src/widget/cardMedia';

// 06 Tur 5b (karar M): kartta ürün fotoğrafı ve ürün sayfası bağlantısı. Değerler backend'den gelir ama sayfaya
// bağlantı ve resim olarak girdiği için widget de denetler: bağlantı sadece mağazanın kendi adresine, resim sadece https.
const ORIGIN = 'https://magaza-a.test';

describe('ürün sayfası bağlantısı', () => {
  it('mağaza içi göreli yol olduğu gibi kullanılır', () => {
    expect(productLink('/ornek-urun-9', ORIGIN)).toBe('/ornek-urun-9');
    expect(productLink('/kategori/ornek-urun-9?renk=sari', ORIGIN)).toBe('/kategori/ornek-urun-9?renk=sari');
  });

  it('aynı mağazanın tam adresi yola çevrilir', () => {
    expect(productLink('https://magaza-a.test/ornek-urun-9', ORIGIN)).toBe('/ornek-urun-9');
  });

  it('başka adrese giden ya da betik çalıştıran bağlantı kabul edilmez', () => {
    expect(productLink('https://baska-site.test/ornek-urun-9', ORIGIN)).toBeNull();
    expect(productLink('//baska-site.test/ornek-urun-9', ORIGIN)).toBeNull();
    expect(productLink('/\\baska-site.test', ORIGIN)).toBeNull();
    expect(productLink('javascript:alert(1)', ORIGIN)).toBeNull();
    expect(productLink('ornek-urun-9', ORIGIN)).toBeNull();
  });

  it('metin olmayan ya da boş değerde bağlantı yok', () => {
    expect(productLink(null, ORIGIN)).toBeNull();
    expect(productLink(undefined, ORIGIN)).toBeNull();
    expect(productLink(42, ORIGIN)).toBeNull();
    expect(productLink('', ORIGIN)).toBeNull();
  });
});

describe('ürün fotoğrafı', () => {
  it('https adresi kullanılır', () => {
    const url = 'https://public.tsoftstatic.com/Data/K/D78/820.jpg';
    expect(productImage(url)).toBe(url);
  });

  it('https olmayan, göreli ya da metin olmayan değerde fotoğraf yok (gri kutu)', () => {
    expect(productImage('http://magaza-a.test/a.jpg')).toBeNull();
    expect(productImage('javascript:alert(1)')).toBeNull();
    expect(productImage('data:image/svg+xml;base64,PHN2Zz4=')).toBeNull();
    expect(productImage('/a.jpg')).toBeNull();
    expect(productImage('')).toBeNull();
    expect(productImage(null)).toBeNull();
    expect(productImage(42)).toBeNull();
  });
});

describe('fotoğrafsız kartın baş harfi', () => {
  it('ilk harf Türkçe kurala göre büyütülür', () => {
    expect(cardInitial('örnek ürün')).toBe('Ö');
    expect(cardInitial('ışıklı ayakkabı')).toBe('I');
    expect(cardInitial('istanbul gömleği')).toBe('İ');
    expect(cardInitial('Keten Gömlek')).toBe('K');
  });

  it('baştaki boşluk ve simgeler atlanır; harf ya da rakam yoksa boş', () => {
    expect(cardInitial('  "12 numara" bot')).toBe('1');
    expect(cardInitial('***')).toBe('');
    expect(cardInitial('')).toBe('');
  });
});