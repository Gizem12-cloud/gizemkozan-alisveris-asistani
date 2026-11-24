import { beforeEach, expect, it } from 'vitest';
import { loadSession } from '../../src/widget/storage';

// Karar 6 (güncel): bot eminse sepete kendisi ekler. Oturuma eylem değil SONUCU yazılır; sayfa yenilenince ya da
// sohbet oturumdan geri yüklenince ekleme tekrar çalışmaz. Yarıda kalmış ("pending") ekleme geri yüklenince
// "unknown" olur (widget sadece "Sepete git" gösterir, eklemeyi yeniden denemez).
const STORE = 'st_test';

function saveWithCartAdd(cartAdd: unknown) {
  sessionStorage.setItem(
    'tsoftchat:session',
    JSON.stringify({
      storeKey: STORE,
      conversationId: 7,
      open: true,
      platform: 'tsoft',
      messages: [{ role: 'assistant', content: 'Kaban Mont, 1 adet', cartAdd }],
    }),
  );
}

const BASE = { productId: 5, externalId: '780', variantId: null, quantity: 1 };

beforeEach(() => sessionStorage.clear());

it('ekleme sonucu oturumdan geri gelir (eklendi / eklenemedi / geri alındı)', () => {
  for (const status of ['added', 'failed', 'undone'] as const) {
    saveWithCartAdd({ ...BASE, status, ...(status === 'failed' ? { message: 'Bu Ürün Satışa Kapalıdır' } : {}) });

    const restored = loadSession(STORE)?.messages[0].cartAdd;

    expect(restored).toMatchObject({ ...BASE, status });
  }
});

it('yarıda kalmış ekleme geri yüklenince tekrar çalışacak hâlde gelmez', () => {
  saveWithCartAdd({ ...BASE, status: 'pending' });

  expect(loadSession(STORE)?.messages[0].cartAdd?.status).toBe('unknown');
});