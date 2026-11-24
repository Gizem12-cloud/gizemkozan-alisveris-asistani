import { withEventTracking } from '../events/cartTracking';
import { createDevCart } from '../platforms/dev/cart';
import { createTsoftCart } from '../platforms/tsoft/cart';
import type { CartAdapter } from './types';

let unavailableWarned = false;

// Sepet adaptörü backend'in gönderdiği platformdan seçilir (06 karar A); bağlamı okuyan modülün seçimi ayrı
// (sayfaya bakarak, karar J). Tanınmayan platformda ya da sayfada gerekenler yoksa null: kartta sepet butonu çıkmaz.
export function cartAdapterFor(platform: string | null): CartAdapter | null {
  const adapter = platform === 'tsoft' ? createTsoftCart() : platform === 'json' ? createDevCart() : null;
  if (adapter === null) return null;

  if (!adapter.available()) {
    // T-Soft sepet ucu ve CART_CSRF_TOKEN belgelenmemiş: tema değişirse buton sessizce kaybolmasın, mağaza
    // sahibi/geliştirici konsolda görsün (sayfa başına bir kez; SONRA.md → belgelenmemiş sepet ucu).
    if (!unavailableWarned) {
      unavailableWarned = true;
      console.warn(`[tsoftchat] Sepete ekleme bu sayfada kullanılamıyor (platform: ${platform}); kartlar butonsuz gösteriliyor.`);
    }
    return null;
  }

  // Sprint Bölüm 3: başarılı ekleme/çıkarma olay olarak sayılır (izin yoksa hiçbir şey yapmaz).
  return withEventTracking(adapter);
}
