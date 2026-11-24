import { createDevAccount } from '../platforms/dev/account';
import { createTsoftAccount } from '../platforms/tsoft/account';
import type { AccountAdapter } from './types';

// Hesap adaptörü backend'in gönderdiği platformdan seçilir (06 karar A ile aynı). Yeni bir e-ticaret altyapısı için
// sadece bu tabloya bir satır ve platforms/<platform>/account.ts eklenir. Tanınmayan platform: null (karşılamada
// giriş / üye ol butonları çıkmaz).
const FACTORIES: Record<string, () => AccountAdapter> = {
  tsoft: createTsoftAccount,
  json: createDevAccount,
};

// Bekleyen kayıt (doğrulama adımı) adaptörün hafızasında; platform başına tek örnek.
const instances = new Map<string, AccountAdapter>();

export function accountAdapterFor(platform: string | null): AccountAdapter | null {
  // Object.hasOwn: "toString" gibi nesnenin kendi olmayan adları platform sayılmasın.
  if (platform === null || !Object.hasOwn(FACTORIES, platform)) return null;

  let adapter = instances.get(platform);
  if (!adapter) {
    adapter = FACTORIES[platform]();
    instances.set(platform, adapter);
  }

  return adapter;
}
