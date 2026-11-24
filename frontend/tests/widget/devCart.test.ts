import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createDevCart } from '../../src/widget/platforms/dev/cart';

beforeEach(() => sessionStorage.clear());
afterEach(() => vi.unstubAllGlobals());

it('geliştirme sepeti (platform json) mağazaya istek atmadan sayar', async () => {
  const fetchMock = vi.fn();
  vi.stubGlobal('fetch', fetchMock);
  const cart = createDevCart();

  expect(cart.available()).toBe(true);
  expect((await cart.add({ productId: 'LN-0001', variantId: 'LN-0001-BYZ-M', quantity: 2 })).ok).toBe(true);
  expect(await createDevCart().getBasket()).toEqual({ count: 2, total: null });
  expect(fetchMock).not.toHaveBeenCalled();
});