import { afterEach, describe, expect, it } from 'vitest';
import { readPageContext } from '../../src/widget/platforms';
import { isTsoftPage, readTsoftPageContext } from '../../src/widget/platforms/tsoft/pageContext';

// T-Soft sayfa değişkenleri: demo mağazada gözlenen biçim (Gizem, 2026-10-06 ve 2026-10-18).
const g = globalThis as unknown as Record<string, unknown>;
const PAGE_GLOBALS = ['PAGE_TYPE', 'PRODUCT_DATA', 'MEMBER_INFO', 'CART_INFO', 'CART_COUNT', 'CART_TOTAL', 'SEP_THO', 'SEP_DEC'];

afterEach(() => {
  for (const name of PAGE_GLOBALS) delete g[name];
});

describe('T-Soft sayfa bağlamı: sepet (karar B)', () => {
  it('adet ve tutar sayfa değişkenlerinden, tutar 2 haneye yuvarlanır', () => {
    g.PAGE_TYPE = 'cart';
    g.PRODUCT_DATA = [];
    g.CART_COUNT = 4;
    g.CART_TOTAL = 2895.99999997;

    expect(readTsoftPageContext()).toEqual({ page_type: 'cart', cart: { count: 4, total: 2896 } });
  });

  it('temanın eklemeden sonra yazdığı Türkçe biçimli tutar çözülür', () => {
    g.SEP_THO = '.';
    g.SEP_DEC = ',';
    g.CART_COUNT = 3;
    g.CART_TOTAL = '2.397,00';
    expect(readTsoftPageContext().cart).toEqual({ count: 3, total: 2397 });

    g.CART_TOTAL = '1.234,5';
    expect(readTsoftPageContext().cart).toEqual({ count: 3, total: 1234.5 });

    // Ayraç değişkenleri yoksa temanın varsayılanı: binlik ".", ondalık ",".
    delete g.SEP_THO;
    delete g.SEP_DEC;
    g.CART_TOTAL = '2.397,00';
    expect(readTsoftPageContext().cart).toEqual({ count: 3, total: 2397 });
  });

  it('CART_COUNT kullanılamıyorsa CART_INFO (tema 99 üstünü "99+" yazar)', () => {
    g.CART_INFO = { COUNT: 120, TOTAL: 15000.004 };
    expect(readTsoftPageContext().cart).toEqual({ count: 120, total: 15000 });

    g.CART_COUNT = '99+';
    g.CART_TOTAL = 15000.004;
    expect(readTsoftPageContext().cart).toEqual({ count: 120, total: 15000 });
  });

  it('boş sepet ve çözülemeyen tutar', () => {
    // Tema sepet boşaltılınca adet "0", tutar "0,00" metni yazar.
    g.CART_COUNT = '0';
    g.CART_TOTAL = '0,00';
    expect(readTsoftPageContext().cart).toEqual({ count: 0, total: 0 });

    // Tutar çözülemezse sadece adet gider; adet de yoksa sepet hiç gönderilmez.
    g.CART_COUNT = 2;
    g.CART_TOTAL = 'bilinmiyor';
    expect(readTsoftPageContext().cart).toEqual({ count: 2 });

    delete g.CART_COUNT;
    delete g.CART_TOTAL;
    expect(readTsoftPageContext()).not.toHaveProperty('cart');
  });
});

describe('sayfa okuyucunun seçimi (karar J)', () => {
  it('T-Soft sayfası değilse bağlam boş; T-Soft sayfasıysa ilk mesajda da okunur', () => {
    expect(isTsoftPage()).toBe(false);
    expect(readPageContext()).toEqual({});

    g.PAGE_TYPE = 'product';
    g.PRODUCT_DATA = [{ id: '774', name: 'Örnek Ürün 4', price: 665.83333333, total_price: 799 }];

    expect(isTsoftPage()).toBe(true);
    expect(readPageContext()).toEqual({ page_type: 'product', product: { id: '774', name: 'Örnek Ürün 4', price: 799 } });
  });
});