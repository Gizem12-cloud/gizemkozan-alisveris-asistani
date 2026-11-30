import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import { EMPTIED_TEXT } from '../../src/widget/flows/useFlows';
import { CartAddLine } from '../../src/widget/CartViews';
import { createDevCart } from '../../src/widget/platforms/dev/cart';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, click, flush, json, render, type, type Rendered } from './support/dom';

// 2026-12-01: sipariş kartının Özet adımında her satırda − / + / × (mevcut sepet adaptörüyle); sonra satırlar ve
// toplamlar mağazadan taze okunur; bu kartta yapılan değişiklikle sepet boşalırsa kart kapanır, TEK "Sepetin boşaldı."
// Ayrıca STATE.md → "Korunacak davranışlar (Gizem onaylı)" içinde testi olmayan iki madde: sepet listesinde − / + / × ve
// [Siparişi tamamla]; yazıyla eklemede "Sepete eklendi" satırında Geri al · Sepetimi göster · Sepete git.
// Geliştirme platformu (sahte sepet / sipariş uçları, sessionStorage) ve sahte backend.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };
const KABAN = { id: 5, name: 'Kaban Mont', brand: null, color: null, price: 799, stock: 1, external_id: '780', variants: [] };

let rendered: Rendered | null = null;
let chats: string[] = [];

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
  chats = [];
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [] });
      if (String(url).endsWith('/api/widget/chat')) {
        const { message } = JSON.parse(String(init?.body)) as { message: string };
        chats.push(message);
        if (message === 'siparişi tamamla') return json({ conversation_id: 1, reply: 'Siparişini birlikte hazırlayalım.', products: [], actions: [{ type: 'start_checkout' }], platform: 'json' });
        if (message === 'sepeti göster') return json({ conversation_id: 1, reply: 'Sepetin:', products: [], actions: [{ type: 'get_cart' }], platform: 'json' });
        if (message === 'kaban mont ekle') {
          return json({ conversation_id: 1, reply: 'Kaban Mont ×1 sepetine ekleniyor.', products: [KABAN], actions: [{ type: 'cart_add', product_id: 5, variant_id: null, quantity: 1 }], platform: 'json' });
        }
        return json({ conversation_id: 1, reply: 'Tamam.', products: [], actions: [], platform: 'json' });
      }
      throw new Error(`Beklenmeyen istek: ${url}`);
    }),
  );
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const member = () => window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
const devCart = (items: { productId: string; variantId: string | null; quantity: number }[]) =>
  window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify(items));
const cartItems = () => JSON.parse(window.sessionStorage.getItem('tsoftchat:devcart') ?? '[]') as { productId: string; quantity: number }[];

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
  await flush(10);
}

const aria = (container: HTMLElement, label: string) => [...container.querySelectorAll<HTMLButtonElement>(`button[aria-label="${label}"]`)];
const summaryCard = (container: HTMLElement) => [...container.querySelectorAll('.tc-form')].at(-1) as HTMLElement;
const assistantTexts = (container: HTMLElement) => [...container.querySelectorAll('.tc-message')].map((m) => m.textContent ?? '');

async function openSummary(): Promise<HTMLElement> {
  member();
  rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
  await flush(8);
  await send(rendered.container, 'siparişi tamamla');
  return rendered.container;
}

describe('sipariş kartı — Özet adımında satır düzenleme', () => {
  it('her satırda − / + / ×; + → adet artar, satırlar ve toplamlar taze okunur; adım değişmez', async () => {
    devCart([
      { productId: '780', variantId: null, quantity: 1 },
      { productId: '781', variantId: null, quantity: 1 },
    ]);
    const container = await openSummary();
    const card = summaryCard(container);

    expect(card.textContent).toContain('Ürün 780');
    expect(aria(card, 'Bir artır')).toHaveLength(2);
    expect(aria(card, 'Bir azalt')).toHaveLength(2);
    expect(aria(card, 'Ürün 780 sepetten çıkar')).toHaveLength(1);
    expect(card.textContent).toContain('Ara toplam (sahte)200,00 TL');

    await click(aria(card, 'Bir artır')[0]);
    await flush(10);

    expect(cartItems().find((item) => item.productId === '780')?.quantity).toBe(2);
    expect(summaryCard(container).textContent).toContain('Ara toplam (sahte)300,00 TL');
    expect(summaryCard(container).querySelector('.tc-qty-value')?.textContent).toBe('2');
    expect(buttons(container, 'Devam et')).toHaveLength(1);
    // Kartın kendi işi: backend'e gitmez.
    expect(chats).toEqual(['siparişi tamamla']);
  });

  it('× satırı çıkarır; son satır da çıkınca kart kapanır ve TEK "Sepetin boşaldı."', async () => {
    devCart([
      { productId: '780', variantId: null, quantity: 1 },
      { productId: '781', variantId: null, quantity: 1 },
    ]);
    const container = await openSummary();

    await click(aria(summaryCard(container), 'Ürün 780 sepetten çıkar')[0]);
    await flush(10);
    expect(summaryCard(container).textContent).not.toContain('Ürün 780');
    expect(summaryCard(container).textContent).toContain('Ara toplam (sahte)100,00 TL');

    await click(aria(summaryCard(container), 'Ürün 781 sepetten çıkar')[0]);
    await flush(12);

    expect(cartItems()).toEqual([]);
    expect(assistantTexts(container).filter((text) => text === EMPTIED_TEXT)).toHaveLength(1);
    expect(buttons(container, 'Devam et')).toHaveLength(0);
    expect(container.textContent).not.toContain('Sepetin boş. Önce sepetine ürün ekleyebilirsin.');
  });

  it('kart boş sepetle açılırsa eski davranış: "Sepetin boş." (kart kendiliğinden kapanmaz, "boşaldı" yok)', async () => {
    const container = await openSummary();

    expect(container.textContent).toContain('Sepetin boş. Önce sepetine ürün ekleyebilirsin.');
    expect(container.textContent).not.toContain(EMPTIED_TEXT);
  });

  it('sepet listesi açıkken sipariş kartı: tek düzenlenebilir liste (kartın Özet\'i), satırlar iki kez düzenlenmez', async () => {
    devCart([{ productId: '780', variantId: null, quantity: 1 }]);
    member();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'sepeti göster');
    await click(button(container, 'Siparişi tamamla'));
    await flush(12);

    expect(aria(container, 'Bir artır')).toHaveLength(1);
    expect(summaryCard(container).querySelectorAll('.tc-qty')).toHaveLength(1);
    expect(assistantTexts(container).filter((text) => text.includes('Siparişini birlikte hazırlayalım.'))).toHaveLength(1);
  });
});

describe('korunacak davranışlar — testi olmayanlar', () => {
  it('sepet listesinde − / + / × ve [Siparişi tamamla]', async () => {
    devCart([{ productId: '780', variantId: null, quantity: 2 }]);
    member();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'sepeti göster');
    const list = () => container.querySelector('.tc-cart-list') as HTMLElement;

    expect(aria(list(), 'Bir artır')).toHaveLength(1);
    expect(buttons(list(), 'Siparişi tamamla')).toHaveLength(1);

    await click(aria(list(), 'Bir azalt')[0]);
    await flush(8);
    expect(cartItems()[0].quantity).toBe(1);
    await click(aria(list(), 'Bir artır')[0]);
    await flush(8);
    expect(cartItems()[0].quantity).toBe(2);
    await click(aria(list(), '780 sepetten çıkar')[0]);
    await flush(8);
    expect(cartItems()).toEqual([]);
    expect(buttons(list(), 'Siparişi tamamla')).toHaveLength(0);
  });

  it('yazıyla eklemede "Sepete eklendi" satırında Geri al · Sepetimi göster · Sepete git', async () => {
    // Sohbetten (yazıyla) ekleme: satır geliştirme sepetiyle gelir.
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    await flush(8);
    await send(rendered.container, 'kaban mont ekle');
    await flush(8);
    expect(rendered.container.textContent).toContain('Sepete eklendi: Kaban Mont ×1');
    expect(buttons(rendered.container, 'Geri al')).toHaveLength(1);
    expect(buttons(rendered.container, 'Sepetimi göster')).toHaveLength(1);
    rendered.unmount();

    // Sepet sayfası bilinen mağazada (T-Soft: PAGE_LINK.CART) aynı satırda "Sepete git" de var. Geliştirme sepetinde sepet
    // sayfası olmadığı için bu kısım satırın kendisiyle, sepet sayfası olan bir adaptörle.
    const cart = { ...createDevCart(), cartUrl: () => '/sepet' };
    rendered = await render(
      <CartAddLine
        state={{ id: 'm1', productId: 5, externalId: '780', variantId: null, quantity: 1, status: 'added', label: 'Kaban Mont' }}
        cart={cart}
        onUndo={async () => null}
        onShowCart={() => {}}
      />,
    );
    const line = rendered.container;
    expect(line.textContent).toContain('Sepete eklendi: Kaban Mont ×1');
    expect(buttons(line, 'Geri al')).toHaveLength(1);
    expect(buttons(line, 'Sepetimi göster')).toHaveLength(1);
    expect([...line.querySelectorAll('a')].map((link) => [link.textContent, link.getAttribute('href')])).toEqual([['Sepete git', '/sepet']]);
  });
});
