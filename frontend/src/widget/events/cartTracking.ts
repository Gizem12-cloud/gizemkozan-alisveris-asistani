import type { CartAdapter } from '../cart/types';
import { trackWidgetEvent } from './index';

// Sprint Bölüm 3: widget'ın kendi sepet işlemleri olay olur (sohbetten ekleme, kart butonu, sepet listesinde ×,
// "Geri al"). Bunlar mağazanın ucuna doğrudan gider, temanın kancalarından geçmez — çift sayım yok. Sadece başarılı
// işlem sayılır. Adet değiştirme (− / +) sayılmaz: artış/azalış farkı adaptörde bilinmiyor.
export function withEventTracking(adapter: CartAdapter): CartAdapter {
  return {
    available: () => adapter.available(),
    add: async (input) => {
      const result = await adapter.add(input);
      if (result.ok) {
        trackWidgetEvent({
          type: 'add_to_cart',
          product_id: input.productId,
          ...(input.variantId ? { variant_id: input.variantId } : {}),
          quantity: input.quantity,
        });
      }
      return result;
    },
    getBasket: () => adapter.getBasket(),
    cartUrl: () => adapter.cartUrl(),
    getContents: () => adapter.getContents(),
    setQuantity: (productId, variantId, quantity) => adapter.setQuantity(productId, variantId, quantity),
    removeLine: async (productId, variantId) => {
      const result = await adapter.removeLine(productId, variantId);
      if (result.ok) {
        trackWidgetEvent({ type: 'remove_from_cart', product_id: productId, ...(variantId ? { variant_id: variantId } : {}) });
      }
      return result;
    },
    undoAdd: async (input) => {
      const result = await adapter.undoAdd(input);
      if (result.ok) {
        trackWidgetEvent({
          type: 'remove_from_cart',
          product_id: input.productId,
          ...(input.variantId ? { variant_id: input.variantId } : {}),
          quantity: input.quantity,
        });
      }
      return result;
    },
  };
}
