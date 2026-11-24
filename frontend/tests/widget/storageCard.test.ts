import { beforeEach, expect, it } from 'vitest';
import { loadSession } from '../../src/widget/storage';

// 06 Tur 5b: kartın fotoğraf, bağlantı ve "ürün sayfasında seç" alanları sayfa geçişinde oturumdan geri gelir.
// Kayıt güvenilmez veri (aynı sayfadaki her script yazabilir): tipi bozuk alan düşer, kart yine görünür.
const STORE = 'st_test';
const BASE_CARD = {
  id: 1,
  name: 'Örnek Ürün 9',
  brand: 'T-Soft',
  color: null,
  price: '799.00',
  stock: 1,
  external_id: '780',
  variants: [],
};

function saveRaw(card: Record<string, unknown>) {
  sessionStorage.setItem(
    'tsoftchat:session',
    JSON.stringify({
      storeKey: STORE,
      conversationId: 7,
      open: true,
      platform: 'tsoft',
      messages: [{ role: 'assistant', content: 'Buyur', products: [card] }],
    }),
  );
}

beforeEach(() => sessionStorage.clear());

it('fotoğraf, bağlantı ve ürün sayfası bayrağı oturumdan geri gelir', () => {
  saveRaw({ ...BASE_CARD, image_url: 'https://public.tsoftstatic.com/Data/K/D78/828.webp', url: '/ornek-urun-9', requires_product_page: true });

  const card = loadSession(STORE)?.messages[0].products?.[0];

  expect(card).toMatchObject({
    image_url: 'https://public.tsoftstatic.com/Data/K/D78/828.webp',
    url: '/ornek-urun-9',
    requires_product_page: true,
  });
});

it('tipi bozuk alan düşer, kart yine görünür', () => {
  saveRaw({ ...BASE_CARD, image_url: 42, url: { href: '/x' }, requires_product_page: 'evet' });

  const card = loadSession(STORE)?.messages[0].products?.[0];

  expect(card?.name).toBe('Örnek Ürün 9');
  expect(card).not.toHaveProperty('image_url');
  expect(card).not.toHaveProperty('url');
  expect(card).not.toHaveProperty('requires_product_page');
});