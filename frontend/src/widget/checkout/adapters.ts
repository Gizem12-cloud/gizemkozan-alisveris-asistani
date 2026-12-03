import { createDevCheckout } from '../platforms/dev/checkout';
import { createTsoftCheckout } from '../platforms/tsoft/checkout';
import { rememberKnownAddress, rememberKnownName } from '../personalData';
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
    adapter = withKnownPersonalData(FACTORIES[platform]());
    instances.set(platform, adapter);
  }

  return adapter;
}

// Gün işi G6: bu sayfada yüklenen kayıtlı adreslerin ad soyadı ve açık adres parçaları widget'ın belleğine (gönderilecek
// mesajda "[ad]" / "[adres bilgisi]" ile değiştirilir — personalData.ts).
function withKnownPersonalData(adapter: CheckoutAdapter): CheckoutAdapter {
  const addresses = adapter.addresses.bind(adapter);
  return Object.assign(adapter, {
    addresses: async () => {
      const list = await addresses();
      for (const item of list ?? []) {
        rememberKnownName(item.name);
        rememberKnownAddress(item.line);
      }
      return list;
    },
  });
}
