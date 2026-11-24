import type { AddToCartInput, CartAdapter, CartChangeResult, CartLine } from '../../cart/types';

// Geliştirme sepeti (platform json — yerel test mağazası): hiçbir mağazaya istek atmaz, eklenenleri
// sessionStorage'da tutar. widget-dev.html sepet kutusunu 'tsoftchat:devcart' olayıyla günceller.

const KEY = 'tsoftchat:devcart';
const MAX_QUANTITY = 10;

export const DEV_CART_EVENT = 'tsoftchat:devcart';

export function createDevCart(): CartAdapter {
  return {
    available: () => true,

    async add(input) {
      if (!Number.isInteger(input.quantity) || input.quantity < 1 || input.quantity > MAX_QUANTITY) {
        return { ok: false, message: `Geçersiz adet (1-${MAX_QUANTITY}).` };
      }

      const items = [...readItems(), { productId: input.productId, variantId: input.variantId, quantity: input.quantity }];
      writeItems(items);
      window.dispatchEvent(new CustomEvent(DEV_CART_EVENT, { detail: { items } }));

      return { ok: true, message: 'Sepete eklendi (geliştirme sepeti).' };
    },

    async getBasket() {
      return { count: readItems().reduce((sum, item) => sum + item.quantity, 0), total: null };
    },

    cartUrl: () => null,

    // Tur 8: aynı ürün + varyant tek satır (eklemeler birleşir); başlık yok, kimlik gösterilir.
    async getContents() {
      const lines = merged(readItems()).map(toLine);
      return { lines, count: lines.reduce((sum, line) => sum + line.quantity, 0), total: null };
    },

    async setQuantity(productId, variantId, quantity) {
      return change(productId, variantId, () => quantity);
    },

    async removeLine(productId, variantId) {
      return change(productId, variantId, () => 0);
    },

    async undoAdd(input) {
      return change(input.productId, input.variantId, (current) => current - input.quantity);
    },
  };
}

// Satırın yeni adedi (0 ya da altı: satır silinir); satır yoksa başarısız.
function change(productId: string, variantId: string | null, next: (current: number) => number): CartChangeResult {
  const items = merged(readItems());
  const index = items.findIndex((item) => item.productId === productId && item.variantId === variantId);
  if (index === -1) return { ok: false, message: 'Bu ürün geliştirme sepetinde yok.' };

  const quantity = next(items[index].quantity);
  const updated = quantity > 0 ? items.map((item, i) => (i === index ? { ...item, quantity } : item)) : items.filter((_, i) => i !== index);
  writeItems(updated);
  window.dispatchEvent(new CustomEvent(DEV_CART_EVENT, { detail: { items: updated } }));

  return { ok: true };
}

function merged(items: AddToCartInput[]): AddToCartInput[] {
  const result: AddToCartInput[] = [];

  for (const item of items) {
    const existing = result.find((line) => line.productId === item.productId && line.variantId === item.variantId);
    if (existing) {
      existing.quantity += item.quantity;
    } else {
      result.push({ ...item });
    }
  }

  return result;
}

function toLine(item: AddToCartInput): CartLine {
  return {
    productId: item.productId,
    variantId: item.variantId,
    title: item.productId,
    variantName: item.variantId ?? '',
    quantity: item.quantity,
    lineTotal: null,
    imageUrl: null,
    url: null,
    min: 1,
    max: null,
    step: 1,
    role: 'item',
  };
}

function readItems(): AddToCartInput[] {
  try {
    const data: unknown = JSON.parse(window.sessionStorage.getItem(KEY) ?? '[]');
    return Array.isArray(data) ? data.filter(isItem) : [];
  } catch {
    return [];
  }
}

function writeItems(items: AddToCartInput[]): void {
  try {
    window.sessionStorage.setItem(KEY, JSON.stringify(items));
  } catch {
    // Depolama kapalı: geliştirme sepeti sadece bu sayfada (olayla) görünür.
  }
}

function isItem(value: unknown): value is AddToCartInput {
  if (typeof value !== 'object' || value === null) return false;
  const item = value as Record<string, unknown>;

  return (
    typeof item.productId === 'string' &&
    (item.variantId === null || typeof item.variantId === 'string') &&
    typeof item.quantity === 'number'
  );
}
