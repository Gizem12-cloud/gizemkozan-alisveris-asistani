import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import { ON_ORDER_PAGE_TEXT } from '../../src/widget/flows/useFlows';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';

// Gece işi B5 (2026-12-01): ödeme sayfasında "siparişi tamamla" → backend start_checkout'la "Siparişini birlikte
// hazırlayalım." diyor; widget yalnız tek mesaj gösterir: "Zaten ödeme sayfasındasın; siparişi buradan tamamlayabilirsin."
// (backend'in metni eklenmez). Ödeme sayfası dışında bugünkü gibi.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };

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
      if (String(url).endsWith('/api/widget/chat')) return json({ conversation_id: 1, reply: 'Siparişini birlikte hazırlayalım.', products: [], actions: [{ type: 'start_checkout' }], platform: 'json' });
      throw new Error(`Beklenmeyen istek: ${url}`);
    }),
  );
  window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
  window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: '780', variantId: null, quantity: 1 }]));
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  window.history.replaceState(null, '', '/');
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const assistantTexts = (container: HTMLElement) => [...container.querySelectorAll('.tc-message-assistant')].map((m) => m.textContent ?? '');

async function complete(): Promise<HTMLElement> {
  rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
  const { container } = rendered;
  await flush(8);
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, 'siparişi tamamla');
  await click(button(container, 'Gönder'));
  await flush(10);
  return container;
}

describe('B5 — ödeme sayfasında tek mesaj', () => {
  it('ödeme sayfasında: yalnız "Zaten ödeme sayfasındasın…"; "hazırlayalım" balonu yok', async () => {
    window.history.replaceState(null, '', '/#siparis');
    const container = await complete();
    const texts = assistantTexts(container);
    expect(texts.filter((text) => text === ON_ORDER_PAGE_TEXT)).toHaveLength(1);
    expect(texts.some((text) => text.includes('Siparişini birlikte hazırlayalım.'))).toBe(false);
  });

  it('ödeme sayfası dışında bugünkü gibi: kart açılır', async () => {
    const container = await complete();
    expect(assistantTexts(container).some((text) => text.includes('Siparişini birlikte hazırlayalım.'))).toBe(true);
    expect(assistantTexts(container).some((text) => text === ON_ORDER_PAGE_TEXT)).toBe(false);
  });
});
