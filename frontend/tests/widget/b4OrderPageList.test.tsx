import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, click, flush, json, render, type, type Rendered } from './support/dom';

// Gece işi B4 (2026-12-01): mağazanın ödeme sayfasında (/order; geliştirmede #siparis) "sepeti göster" listesi, sepet
// kilitli (EOC0001) olmasa da her zaman salt okunur: − / + / × ve [Siparişi tamamla] yok; kilitli sepetin notu ve sitenin
// sepet sayfası bağlantısı. Ödeme sayfası dışında bugünkü gibi düzenlenebilir.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };
const NOTE = 'Ödeme adımındasın; sepeti değiştirmek için sitenin sepet sayfasına dönebilirsin.';

let rendered: Rendered | null = null;

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string) => {
      if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [] });
      if (String(url).endsWith('/api/widget/chat')) return json({ conversation_id: 1, reply: 'Sepetin:', products: [], actions: [{ type: 'get_cart' }], platform: 'json' });
      throw new Error(`Beklenmeyen istek: ${url}`);
    }),
  );
  window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
  window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: '780', variantId: null, quantity: 2 }]));
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  window.history.replaceState(null, '', '/');
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

async function showCart(): Promise<HTMLElement> {
  rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
  const { container } = rendered;
  await flush(8);
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, 'sepeti göster');
  await click(button(container, 'Gönder'));
  await flush(10);
  return container.querySelector('.tc-cart-list') as HTMLElement;
}

describe('B4 — ödeme sayfasında sepet listesi', () => {
  it('ödeme sayfasında: salt okunur, not, [Siparişi tamamla] yok', async () => {
    window.history.replaceState(null, '', '/#siparis');
    const list = await showCart();
    expect(list.querySelectorAll('button[aria-label="Bir artır"]')).toHaveLength(0);
    expect(list.querySelectorAll('.tc-cart-remove')).toHaveLength(0);
    expect(buttons(list, 'Siparişi tamamla')).toHaveLength(0);
    expect(list.textContent).toContain(NOTE);
    expect(list.textContent).toContain('2 adet');
  });

  it('ödeme sayfası dışında bugünkü gibi düzenlenebilir', async () => {
    const list = await showCart();
    expect(list.querySelectorAll('button[aria-label="Bir artır"]')).toHaveLength(1);
    expect(buttons(list, 'Siparişi tamamla')).toHaveLength(1);
    expect(list.textContent).not.toContain(NOTE);
  });
});
