import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { CartListView } from '../../src/widget/CartViews';
import { createTsoftCart } from '../../src/widget/platforms/tsoft/cart';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';

// "sepetimde ne var" hatası (2026-11-23): cevap sayfa değişkenlerinden (CART_COUNT / CART_TOTAL) "24 ürün, 51632.9 TL"
// diyordu; gerçek sepet 2 ürün, 2.700 TL. Artık yazı da liste de mağazanın o anki sepetinden (cart/load), Türkçe
// biçimde; widget'ta, sitede ya da başka sekmede yapılan değişiklikten sonraki cevap güncel.

const g = globalThis as unknown as Record<string, unknown>;
let rendered: Rendered | null = null;

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  for (const name of ['CART_COUNT', 'CART_TOTAL', 'PAGE_LINK', 'CART_CSRF_TOKEN']) delete g[name];
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const summary = (container: HTMLElement) => [...container.querySelectorAll('.tc-cart-list-summary')].map((e) => e.textContent);

function tsoftRow(cartId: number, id: string, count: number, priceTotal: number) {
  return { CART_ID: cartId, ID: id, VARIANT_ID: 0, TITLE: `Ürün ${id}`, VARIANT_NAME: '', COUNT: count, PRICE_TOTAL: priceTotal, PERSONALIZATION_ID: 0 };
}

describe('T-Soft sepet cevabı', () => {
  it('sayfa değişkenleri bayatken bile yazı cart/load’dan; sitede değişince (sekmeye dönüş) güncellenir', async () => {
    // Sayfa yüklendiğinde dolan, artık bayat değişkenler.
    g.CART_COUNT = 24;
    g.CART_TOTAL = 51632.9;
    g.PAGE_LINK = { CART: 'sepet' };
    let load = { PRODUCTS: [tsoftRow(0, '776', 1, 1200), tsoftRow(1, '779', 1, 1500)], PRICE_GENERAL: 2700 };
    const fetchMock = vi.fn(async (url: string, init?: RequestInit) => {
      if (!url.startsWith('/srv/service/cart/load')) throw new Error(`beklenmeyen istek: ${url}`);
      expect(init?.cache).toBe('no-store');
      return json(load);
    });
    vi.stubGlobal('fetch', fetchMock);

    rendered = await render(<CartListView cart={createTsoftCart()} version={0} onChanged={() => {}} />);
    expect(summary(rendered.container)).toEqual(['Sepetinde 2 ürün var. Toplam tutar: 2.700,00 TL.']);
    expect(rendered.container.textContent).not.toContain('24');
    expect(rendered.container.textContent).not.toContain('51632');

    // Başka sekmede / sitede sepet değişti; müşteri sohbete döndü.
    load = { PRODUCTS: [tsoftRow(0, '776', 3, 3600)], PRICE_GENERAL: 3600 };
    await act(async () => {
      window.dispatchEvent(new Event('focus'));
    });
    await flush();

    expect(summary(rendered.container)).toEqual(['Sepetinde 1 ürün var (toplam 3 adet). Toplam tutar: 3.600,00 TL.']);
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });
});

describe('sohbette "sepetimde ne var" (geliştirme sepeti)', () => {
  const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
  const EMPTY = { conversationId: null, messages: [], open: true, platform: null };
  const CART_KEY = 'tsoftchat:devcart';

  function stubBackend() {
    const replies: string[] = [];
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string, init?: RequestInit) => {
        if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [] });
        if (String(url).endsWith('/api/widget/chat')) {
          // Backend'in sepet cevabı rakamsız; sayılar widget'ta sepetten.
          const body = JSON.parse(String(init?.body)) as { message: string };
          replies.push(body.message);
          return json({ conversation_id: 1, reply: 'Sepetin:', products: [], actions: [{ type: 'get_cart' }], platform: 'json' });
        }
        throw new Error(`Beklenmeyen istek: ${url}`);
      }),
    );
    return replies;
  }

  async function ask(container: HTMLElement) {
    await type(container.querySelector<HTMLInputElement>('.tc-input input')!, 'sepetimde ne var');
    await click(button(container, 'Gönder'));
    await flush();
  }

  it('başka sekmede sepet değişince sonraki cevap güncel; yazı ve liste aynı sayıyı gösterir', async () => {
    window.sessionStorage.setItem(CART_KEY, JSON.stringify([{ productId: '780', variantId: null, quantity: 1 }]));
    stubBackend();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await ask(container);
    expect(summary(container)).toEqual(['Sepetinde 1 ürün var.']);

    // Başka sekme sepete iki ürün daha ekledi (aynı oturum deposu).
    window.sessionStorage.setItem(
      CART_KEY,
      JSON.stringify([
        { productId: '780', variantId: null, quantity: 2 },
        { productId: '781', variantId: null, quantity: 1 },
      ]),
    );
    await ask(container);

    const latest = summary(container).pop();
    expect(latest).toBe('Sepetinde 2 ürün var (toplam 3 adet).');
    const lists = container.querySelectorAll('.tc-cart-list');
    expect(lists[lists.length - 1].querySelectorAll('.tc-cart-line')).toHaveLength(2);
  });

  it('widget’ta adet değişince listedeki yazı da değişir', async () => {
    window.sessionStorage.setItem(CART_KEY, JSON.stringify([{ productId: '780', variantId: null, quantity: 1 }]));
    stubBackend();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await ask(container);
    await click(container.querySelector<HTMLButtonElement>('.tc-cart-list button[aria-label*="artır"]')!);

    expect(summary(container)).toEqual(['Sepetinde 1 ürün var (toplam 2 adet).']);
  });
});
