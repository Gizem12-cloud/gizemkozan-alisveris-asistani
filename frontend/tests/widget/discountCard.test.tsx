import { afterEach, describe, expect, it } from 'vitest';
import { createDevCart } from '../../src/widget/platforms/dev/cart';
import ProductCardView from '../../src/widget/ProductCardView';
import { loadSession, saveSession } from '../../src/widget/storage';
import { replySpeech } from '../../src/widget/voice/spokenReply';
import { buttons, render, type Rendered } from './support/dom';

// Gün işi G3 (2026-12-01): indirimli üründe kartta liste fiyatı üstü çizili, yanında indirimli fiyat; "…TL'den başlayan"
// indirimli fiyatla. Satışa kapalı üründe fiyat ve "Sepete ekle" yok, "Bu ürün şu an satışta değil".

const DISCOUNTED = {
  id: 1, name: 'Örnek Ürün 1', brand: null, color: null, price: '699.00', discount_price: '499.00', stock: 1, external_id: '771',
  variants: [], url: '/ornek-urun-1', image_url: null, requires_product_page: false,
};
const VARIANTS = {
  id: 2, name: 'Örnek Ürün 2 - Alt Ürün', brand: null, color: null, price: '9999.00', stock: 1, external_id: '779',
  variants: [
    { id: '761', options: [{ name: 'Renk', value: 'Mavi' }], in_stock: true, price: '9999.00', discount_price: '8999.00' },
    { id: '763', options: [{ name: 'Renk', value: 'Beyaz' }], in_stock: true, price: '9999.00' },
  ],
  url: '/ornek-urun-02', image_url: null, requires_product_page: false,
};
const CLOSED = {
  id: 3, name: 'Örnek Ürün 8 - Tanıtım Ürünü', brand: null, color: null, price: null, stock: 1, external_id: '778',
  variants: [{ id: '778-1', options: [{ name: 'Beden', value: 'M' }, { name: 'Renk', value: 'Siyah' }], in_stock: true, price: null },
    { id: '778-2', options: [{ name: 'Beden', value: 'L' }, { name: 'Renk', value: 'Siyah' }], in_stock: true, price: null }],
  url: '/ornek-urun-8', image_url: null, requires_product_page: false, not_for_sale: true,
};

let rendered: Rendered | null = null;

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  sessionStorage.clear();
});

describe('G3 — indirimli ve satışa kapalı ürün kartı', () => {
  it('indirimli üründe liste fiyatı üstü çizili, indirimli fiyat yanında', async () => {
    rendered = await render(<ProductCardView product={DISCOUNTED} cart={createDevCart()} />);
    const priceLine = rendered.container.querySelector('.tc-card-price');
    expect(priceLine?.querySelector('s.tc-card-price-list')?.textContent).toBe('699,00 TL');
    expect(priceLine?.textContent).toContain('499,00 TL');
    expect(buttons(rendered.container, 'Sepete ekle')).toHaveLength(1);
  });

  it('"…TL\'den başlayan" indirimli fiyatla; indirimli varyant seçilince üstü çizili liste fiyatı', async () => {
    rendered = await render(<ProductCardView product={VARIANTS} cart={createDevCart()} />);
    const priceLine = () => rendered!.container.querySelector('.tc-card-price');
    expect(priceLine()?.textContent).toContain('8.999,00 TL');
    expect(priceLine()?.textContent).toContain("'den başlayan");
    expect(priceLine()?.querySelector('s.tc-card-price-list')?.textContent).toBe('9.999,00 TL');

    buttons(rendered.container, 'Beyaz')[0].click();
    await Promise.resolve();
    expect(priceLine()?.textContent).toBe('9.999,00 TL');
  });

  it('satışa kapalı: fiyat, seçenek ve Sepete ekle yok; not ve bağlantı var', async () => {
    rendered = await render(<ProductCardView product={CLOSED} cart={createDevCart()} />);
    const { container } = rendered;
    expect(container.textContent).toContain('Bu ürün şu an satışta değil');
    expect(container.querySelector('.tc-card-price')).toBeNull();
    expect(container.textContent).not.toContain('TL');
    expect(buttons(container, 'Sepete ekle')).toHaveLength(0);
    expect(container.querySelectorAll('.tc-opt')).toHaveLength(0);
    expect(container.querySelector('a.tc-card-name-link')?.getAttribute('href')).toContain('/ornek-urun-8');
  });

  it('oturum kaydı indirim ve satış durumunu korur; sesli özet geçerli fiyatı okur', () => {
    saveSession('st_test', { conversationId: 1, messages: [{ role: 'assistant', content: 'Buldum.', products: [DISCOUNTED, CLOSED] }] } as never);
    const products = loadSession('st_test')?.messages[0].products ?? [];
    expect(products[0].discount_price).toBe('499.00');
    expect(products[1].not_for_sale).toBe(true);
    expect(replySpeech({ role: 'assistant', content: 'Buldum.', products: [DISCOUNTED] })).toContain('499');
    expect(replySpeech({ role: 'assistant', content: 'Buldum.', products: [CLOSED] })).toBe('1 ürün buldum: Örnek Ürün 8 - Tanıtım Ürünü.');
  });
});
