import { afterEach, describe, expect, it } from 'vitest';
import { createDevCart } from '../../src/widget/platforms/dev/cart';
import ProductCardView from '../../src/widget/ProductCardView';
import { replySpeech } from '../../src/widget/voice/spokenReply';
import { buttons, render, type Rendered } from './support/dom';

// Gece işi 7c-2 (2026-12-01): fiyatı bayi girişiyle görünen ürünün kartı — fiyat yok, "Fiyatı görmek için bayi girişi
// gerekiyor", "Sepete ekle" ve seçenek butonları yok, ad ve fotoğrafın ürün sayfası bağlantısı aynen. Fiyatı 0 / boş
// üründe fiyat satırı yazılmaz ("0,00 TL" yok). Sesli özette fiyatsız ürün fiyatsız okunur.

const DEALER = {
  id: 7, name: 'Örnek Ürün 7 - Bayi & Tanıtım Ürünü', brand: 'T-Soft', color: null, price: null, stock: 1, external_id: '777',
  variants: [{ id: '777-1', options: [{ name: 'Beden', value: 'M' }, { name: 'Renk', value: 'Siyah' }], in_stock: true, price: null },
    { id: '777-2', options: [{ name: 'Beden', value: 'L' }, { name: 'Renk', value: 'Siyah' }], in_stock: true, price: null }],
  url: '/ornek-urun-7', image_url: null, requires_product_page: false, price_requires_login: true,
};
const ZERO = { id: 8, name: 'Sıfır Fiyatlı Ürün', brand: null, color: null, price: null, stock: 1, external_id: '800', variants: [], url: '/sifir', image_url: null };

let rendered: Rendered | null = null;

afterEach(() => {
  rendered?.unmount();
  rendered = null;
});

describe('7c-2 — bayi fiyatlı ürün kartı', () => {
  it('fiyat yok, not var; Sepete ekle ve seçenekler yok; ürün sayfası bağlantısı var', async () => {
    rendered = await render(<ProductCardView product={DEALER} cart={createDevCart()} />);
    const { container } = rendered;
    expect(container.textContent).toContain('Fiyatı görmek için bayi girişi gerekiyor');
    expect(container.querySelector('.tc-card-price')).toBeNull();
    expect(container.textContent).not.toContain('TL');
    expect(buttons(container, 'Sepete ekle')).toHaveLength(0);
    expect(container.querySelectorAll('.tc-opt')).toHaveLength(0);
    expect(container.querySelector('a.tc-card-name-link')?.getAttribute('href')).toContain('/ornek-urun-7');
  });

  it('fiyatı 0 / boş ürün: fiyat satırı yok, "0,00 TL" yok; ekleme butonu kalır', async () => {
    rendered = await render(<ProductCardView product={ZERO} cart={createDevCart()} />);
    expect(rendered.container.querySelector('.tc-card-price')).toBeNull();
    expect(rendered.container.textContent).not.toContain('0,00');
    expect(buttons(rendered.container, 'Sepete ekle')).toHaveLength(1);
  });

  it('sesli özet fiyatsız ürünü fiyatsız okur ("0 lira" yok)', () => {
    expect(replySpeech({ role: 'assistant', content: 'Buldum.', products: [DEALER] })).toBe('1 ürün buldum: Örnek Ürün 7 - Bayi & Tanıtım Ürünü.');
  });
});
