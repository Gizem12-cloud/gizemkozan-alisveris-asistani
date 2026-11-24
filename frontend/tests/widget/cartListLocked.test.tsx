import { afterEach, describe, expect, it, vi } from 'vitest';
import { CartListView } from '../../src/widget/CartViews';
import type { CartAdapter, CartContents } from '../../src/widget/cart/types';
import { buttons, flush, render, type Rendered } from './support/dom';

// Ödeme adımında kilitli sepet (2026-11-24, madde 14): liste ödeme sayfasının özetinden gösterilir, satırlar salt okunur,
// "Siparişi tamamla" yok (zaten ödeme sayfasındayız); okununca özet için onLoaded çağrılır.

let rendered: Rendered | null = null;
afterEach(() => {
  rendered?.unmount();
  rendered = null;
});

const LOCKED: CartContents = {
  lines: [
    { productId: '776', variantId: '796', title: 'Örnek Ürün 6', variantName: 'Siyah L', quantity: 2, lineTotal: 1597.98, imageUrl: null, url: null, min: 1, max: null, step: 1, role: 'item' },
  ],
  count: 2,
  total: 1597.98,
  locked: true,
};

function adapter(contents: CartContents): CartAdapter {
  return {
    available: () => true,
    add: vi.fn(),
    getBasket: async () => null,
    cartUrl: () => '/sepet',
    getContents: async () => contents,
    setQuantity: vi.fn(),
    removeLine: vi.fn(),
    undoAdd: vi.fn(),
  } as unknown as CartAdapter;
}

describe('kilitli sepet listesi', () => {
  it('satırlar salt okunur, not görünür, "Siparişi tamamla" yok; onLoaded özet için çağrılır', async () => {
    const onLoaded = vi.fn();
    const cart = adapter(LOCKED);
    rendered = await render(<CartListView cart={cart} version={0} onChanged={() => {}} onCheckout={() => {}} onLoaded={onLoaded} />);
    await flush();
    const { container } = rendered;

    expect(container.textContent).toContain('Örnek Ürün 6');
    expect(container.textContent).toContain('Ödeme adımındasın; sepeti değiştirmek için sitenin sepet sayfasına dönebilirsin.');
    expect(buttons(container, 'Siparişi tamamla')).toHaveLength(0);
    expect(container.querySelectorAll('.tc-cart-list button[aria-label*="azalt"], .tc-cart-list button[aria-label*="çıkar"]')).toHaveLength(0);
    expect(onLoaded).toHaveBeenCalledWith(LOCKED);
  });

  it('kilitsiz sepette "Siparişi tamamla" görünür', async () => {
    rendered = await render(<CartListView cart={adapter({ ...LOCKED, locked: undefined })} version={0} onChanged={() => {}} onCheckout={() => {}} />);
    await flush();
    expect(buttons(rendered.container, 'Siparişi tamamla')).toHaveLength(1);
  });
});
