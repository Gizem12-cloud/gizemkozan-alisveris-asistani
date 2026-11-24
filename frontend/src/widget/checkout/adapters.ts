import { createDevCheckout } from '../platforms/dev/checkout';
import { createTsoftCheckout } from '../platforms/tsoft/checkout';
import type { CheckoutAdapter } from './types';

// Sipariş adaptörü backend'in gönderdiği platformdan seçilir (hesap ve sepet adaptörü gibi). Yeni bir e-ticaret
// altyapısı için bu tabloya bir satır ve platforms/<platform>/checkout.ts eklenir.
const FACTORIES: Record<string, () => CheckoutAdapter> = {
  tsoft: createTsoftCheckout,
  json: createDevCheckout,
};

const instances = new Map<string, CheckoutAdapter>();

export function checkoutAdapterFor(platform: string | null): CheckoutAdapter | null {
  // Object.hasOwn: "toString" gibi nesnenin kendi olmayan adları platform sayılmasın.
  if (platform === null || !Object.hasOwn(FACTORIES, platform)) return null;

  let adapter = instances.get(platform);
  if (!adapter) {
    adapter = FACTORIES[platform]();
    instances.set(platform, adapter);
  }

  return adapter;
}
