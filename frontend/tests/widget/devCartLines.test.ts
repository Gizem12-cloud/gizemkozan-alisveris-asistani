import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createDevCart } from '../../src/widget/platforms/dev/cart';

// 06 Tur 8 + karar 6: geliştirme sepeti (platform json, widget-dev.html) T-Soft adaptörüyle aynı arayüzü sunar;
// mağazaya hiç istek atmaz.
beforeEach(() => sessionStorage.clear());
afterEach(() => vi.unstubAllGlobals());

it('geliştirme sepeti satırları listeler, adet değiştirir ve çıkarır', async () => {
  const fetchMock = vi.fn();
  vi.stubGlobal('fetch', fetchMock);
  const cart = createDevCart();
  await cart.add({ productId: 'LN-0001', variantId: 'LN-0001-BYZ-M', quantity: 2 });
  await cart.add({ productId: 'LN-0002', variantId: null, quantity: 1 });

  let contents = await cart.getContents();
  expect(contents!.lines.map((line) => [line.productId, line.variantId, line.quantity, line.role])).toEqual([
    ['LN-0001', 'LN-0001-BYZ-M', 2, 'item'],
    ['LN-0002', null, 1, 'item'],
  ]);
  expect(contents!.count).toBe(3);

  expect(await cart.setQuantity('LN-0001', 'LN-0001-BYZ-M', 5)).toEqual({ ok: true });
  expect(await cart.removeLine('LN-0002', null)).toEqual({ ok: true });

  contents = await createDevCart().getContents();
  expect(contents!.lines.map((line) => [line.productId, line.quantity])).toEqual([['LN-0001', 5]]);
  expect(fetchMock).not.toHaveBeenCalled();
});

it('geliştirme sepetinde geri al sadece eklenen adedi düşer', async () => {
  const cart = createDevCart();
  await cart.add({ productId: 'LN-0001', variantId: null, quantity: 1 });
  await cart.add({ productId: 'LN-0001', variantId: null, quantity: 2 });

  expect(await cart.undoAdd({ productId: 'LN-0001', variantId: null, quantity: 2 })).toEqual({ ok: true });
  expect((await cart.getContents())!.lines.map((line) => line.quantity)).toEqual([1]);

  await cart.undoAdd({ productId: 'LN-0001', variantId: null, quantity: 1 });
  expect((await cart.getContents())!.lines).toEqual([]);
});