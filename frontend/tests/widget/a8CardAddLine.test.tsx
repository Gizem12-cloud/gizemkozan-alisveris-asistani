import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createDevCart } from '../../src/widget/platforms/dev/cart';
import ProductCardView from '../../src/widget/ProductCardView';
import type { CartAddState } from '../../src/widget/types';
import { buttons, click, flush, render, type Rendered } from './support/dom';

// Gece işi A8 (2026-12-01): karttaki "Sepete ekle" ile başarılı eklemede de yazıyla eklemedeki satırın aynısı çıkar:
// "Sepete eklendi ✓" + Geri al · Sepetimi göster · Sepete git. Geri al yalnız eklenen adedi düşer; ekleme isteği (ve
// sepet olayı — adaptörün add'i) bir kez.

const CARD = { id: 5, name: 'Kaban Mont', brand: null, color: null, price: 799, stock: 1, external_id: '790', variants: [] };

let rendered: Rendered | null = null;

beforeEach(() => {
  window.sessionStorage.clear();
  window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: '790', variantId: null, quantity: 1 }]));
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  vi.restoreAllMocks();
});

const devCart = () => JSON.parse(window.sessionStorage.getItem('tsoftchat:devcart') ?? '[]') as { productId: string; quantity: number }[];
const total = () => devCart().reduce((sum, item) => sum + item.quantity, 0);

describe('A8 — karttan eklemede satır', () => {
  it('"Sepete eklendi ✓" + Geri al · Sepetimi göster · Sepete git; Geri al yalnız eklenen adedi düşer; add bir kez', async () => {
    const base = createDevCart();
    const cart = { ...base, cartUrl: () => '/sepet' };
    const add = vi.spyOn(cart, 'add');
    const showCart = vi.fn();
    const undo = vi.fn(async (state: CartAddState) => {
      const result = await cart.undoAdd({ productId: state.externalId, variantId: state.variantId, quantity: state.quantity });
      return result.ok ? null : result.message;
    });
    rendered = await render(<ProductCardView product={CARD} cart={cart} onUndo={undo} onShowCart={showCart} />);
    const { container } = rendered;

    await click(buttons(container, 'Sepete ekle')[0]);
    await flush(6);
    expect(add).toHaveBeenCalledTimes(1);
    expect(total()).toBe(2);
    expect(container.textContent).toContain('Sepete eklendi ✓');
    expect(buttons(container, 'Geri al')).toHaveLength(1);
    expect(buttons(container, 'Sepetimi göster')).toHaveLength(1);
    expect([...container.querySelectorAll('.tc-cart-result a')].map((a) => [a.textContent, a.getAttribute('href')])).toEqual([['Sepete git', '/sepet']]);

    await click(buttons(container, 'Sepetimi göster')[0]);
    expect(showCart).toHaveBeenCalledTimes(1);

    await click(buttons(container, 'Geri al')[0]);
    await flush(6);
    expect(undo).toHaveBeenCalledTimes(1);
    expect(total()).toBe(1);
    expect(container.textContent).toContain('Geri alındı.');
    expect(add).toHaveBeenCalledTimes(1);
  });

  it('satır verilmezse (onUndo yok) eski kısa sonuç', async () => {
    rendered = await render(<ProductCardView product={CARD} cart={createDevCart()} />);
    await click(buttons(rendered.container, 'Sepete ekle')[0]);
    await flush(6);
    expect(rendered.container.textContent).toContain('Sepete eklendi ✓');
    expect(buttons(rendered.container, 'Geri al')).toHaveLength(0);
  });
});
