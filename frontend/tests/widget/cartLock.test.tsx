import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import { BACK_TO_SUMMARY, CART_LOCKED_TEXT } from '../../src/widget/flows/texts';
import { loadSession } from '../../src/widget/storage';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, click, flush, json, render, type, type Rendered } from './support/dom';

// Gece işi S (Gizem, 2026-12-01): sepet, ödeme yöntemi seçilene kadar düzenlenebilir; seçildikten sonra akış açıkken
// widget içinden değiştirilemez (sepeti göster salt okunur; cart_add / add_to_cart çalışmaz; yerel sepet komutları,
// kart butonları ve "Geri al" not verir). Geri ile ya da [Özet'e dön] ile Özet'e gelinince kilit kalkar, ödeme ileride
// yeniden sorulur. Yenilemede kilit geri gelir (FlowRef.cartLocked). Geliştirme platformu ve sahte backend; mağazaya
// sepet isteği gitmediği geliştirme sepetinin (sessionStorage) değişmemesiyle doğrulanır.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };
const KABAN = { id: 5, name: 'Kaban Mont', brand: null, color: null, price: 799, stock: 1, external_id: '790', variants: [] };

let rendered: Rendered | null = null;
let chats: string[] = [];
let flag = false;

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
  chats = [];
  flag = false;
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      const features = { features: { in_chat_order: flag } };
      if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [], ...features });
      if (String(url).endsWith('/api/widget/chat')) {
        const { message } = JSON.parse(String(init?.body)) as { message: string };
        chats.push(message);
        const base = { conversation_id: 1, products: [], actions: [], platform: 'json', ...features };
        if (message === 'siparişi tamamla') return json({ ...base, reply: 'Siparişini birlikte hazırlayalım.', actions: [{ type: 'start_checkout' }] });
        if (message === 'sepeti göster') return json({ ...base, reply: 'Sepetin:', actions: [{ type: 'get_cart' }] });
        if (message === 'mont göster') return json({ ...base, reply: 'Buldum.', products: [KABAN] });
        if (message === 'kaban mont ekle') return json({ ...base, reply: 'Kaban Mont ×1 sepetine ekleniyor.', products: [KABAN], actions: [{ type: 'cart_add', product_id: 5, variant_id: null, quantity: 1 }] });
        if (message === 'kaban montu sepete at') return json({ ...base, reply: 'Kaban Mont eklensin mi?', products: [KABAN], actions: [{ type: 'add_to_cart', product_id: 5, quantity: 1 }] });
        return json({ ...base, reply: 'Tamam.' });
      }
      throw new Error(`Beklenmeyen istek: ${url}`);
    }),
  );
  window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
  window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: '780', variantId: null, quantity: 1 }]));
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const devCart = () => window.sessionStorage.getItem('tsoftchat:devcart');
const aria = (container: HTMLElement, label: string) => [...container.querySelectorAll<HTMLButtonElement>(`button[aria-label="${label}"]`)];
const lastList = (container: HTMLElement) => [...container.querySelectorAll('.tc-cart-list')].at(-1) as HTMLElement;
const assistantTexts = (container: HTMLElement) => [...container.querySelectorAll('.tc-message-assistant')].map((m) => m.textContent ?? '');
const lockNotes = (container: HTMLElement) => assistantTexts(container).filter((text) => text === CART_LOCKED_TEXT).length;

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
  await flush(10);
}

// Ürün kartı ve "Sepete eklendi" satırı, sonra sipariş kartında ödeme seçilir (son adım).
async function lockedChat(): Promise<HTMLElement> {
  rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
  const { container } = rendered;
  await flush(8);
  await send(container, 'mont göster');
  await send(container, 'kaban mont ekle');
  expect(container.textContent).toContain('Sepete eklendi: Kaban Mont ×1');
  await send(container, 'siparişi tamamla');
  await send(container, 'birinci adres, evet, aras kargo, kapıda nakit');
  await flush(10);
  expect(container.querySelector('.tc-review')?.textContent).toContain('ÖdemeKapıda ödeme · Nakit');
  return container;
}

describe('S — ödeme seçildikten sonra sepet kilidi', () => {
  it('kilitsizken (kart Özet’te) Özet’in − / + / ×’i ve yazıyla sepet komutu çalışır', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'siparişi tamamla');
    await click(aria(container, 'Bir artır')[0]);
    await flush(10);
    expect(JSON.parse(devCart()!)[0].quantity).toBe(2);
    expect(lockNotes(container)).toBe(0);
  });

  it('c) yerel sepet komutları, d) kart butonu, e) Geri al, b) cart_add / add_to_cart: not + [Özet’e dön], sepet değişmez', async () => {
    const container = await lockedChat();
    const before = devCart();

    await send(container, 'adedini 2 yap');
    await send(container, 'sepetten çıkar');
    await send(container, 'bir tane daha');
    await send(container, 'geri al');
    expect(lockNotes(container)).toBe(4);

    // d) ürün kartındaki "Sepete ekle" görünür; basınca not.
    const add = [...container.querySelectorAll<HTMLButtonElement>('.tc-add')][0];
    expect(add).toBeDefined();
    await click(add);
    await flush(6);
    expect(lockNotes(container)).toBe(5);

    // e) "Sepete eklendi" satırındaki Geri al.
    await click(buttons(container, 'Geri al')[0]);
    await flush(6);
    expect(lockNotes(container)).toBe(6);

    // b) backend'in cart_add ve add_to_cart'ı çalışmaz; metin, ekleme satırı ve onay kartı yok.
    const cards = container.querySelectorAll('.tc-card').length;
    await send(container, 'kaban mont ekle');
    await send(container, 'kaban montu sepete at');
    expect(lockNotes(container)).toBe(8);
    expect(container.querySelectorAll('.tc-card').length).toBe(cards);
    expect(container.querySelectorAll('.tc-card-confirm')).toHaveLength(0);
    expect(assistantTexts(container).filter((text) => text.includes('sepetine ekleniyor'))).toHaveLength(1);

    expect(devCart()).toBe(before);
    expect(buttons(container, BACK_TO_SUMMARY).length).toBeGreaterThan(0);
    // Sipariş kartı açık (araya "Siparişe devam edelim mi?" girmedi).
    expect(buttons(container, 'Siparişi tamamla')).toHaveLength(1);
  });

  it('a) "sepeti göster" listesi salt okunur: − / + / × ve [Siparişi tamamla] yok; not + [Özet’e dön]', async () => {
    const container = await lockedChat();
    const before = devCart();

    await send(container, 'sepeti göster');
    const list = lastList(container);
    expect(aria(list, 'Bir artır')).toHaveLength(0);
    expect(list.querySelectorAll('.tc-cart-remove')).toHaveLength(0);
    expect(buttons(list, 'Siparişi tamamla')).toHaveLength(0);
    expect(list.textContent).toContain(CART_LOCKED_TEXT);
    expect(buttons(list, BACK_TO_SUMMARY)).toHaveLength(1);
    expect(devCart()).toBe(before);
  });

  it('[Özet’e dön]: Özet’e gelinir, kilit kalkar; adres, telefon, kargo, ödeme yeniden sorulur', async () => {
    const container = await lockedChat();
    await send(container, 'sepetten çıkar');
    await click(button(container, BACK_TO_SUMMARY));
    await flush(10);

    expect(buttons(container, BACK_TO_SUMMARY)).toHaveLength(0);
    expect(buttons(container, 'Devam et')).toHaveLength(1);
    await click(aria(container, 'Bir artır')[0]);
    await flush(10);
    expect(JSON.parse(devCart()!)[0].quantity).toBe(2);

    await click(button(container, 'Devam et'));
    await flush(6);
    await click([...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith('Ev'))!);
    await click(button(container, 'Evet'));
    await click([...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith('Aras'))!);
    await flush(6);
    expect(container.textContent).toContain('Ödeme yöntemini seç:');
  });

  it('Geri ile Özet’e dönülünce kilit kalkar (yazıyla sepet komutu çalışır)', async () => {
    const container = await lockedChat();
    for (let i = 0; i < 5; i++) {
      await click(button(container, 'Geri'));
      await flush(6);
    }
    expect(buttons(container, 'Devam et')).toHaveLength(1);
    expect(aria(container, 'Bir artır').length).toBeGreaterThan(0);

    await send(container, 'sepeti göster');
    expect(aria(lastList(container), 'Bir artır').length).toBeGreaterThan(0);
    expect(lastList(container).textContent).not.toContain(CART_LOCKED_TEXT);
  });

  it('yenileme: kart ödeme sonrası bir adımdan geri gelince kilit de gelir', async () => {
    await lockedChat();
    rendered!.unmount();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={loadSession(CONFIG.storeKey)} />);
    const { container } = rendered;
    await flush(10);
    const before = devCart();

    await send(container, 'adedini 3 yap');
    expect(lockNotes(container)).toBe(1);
    await send(container, 'sepeti göster');
    expect(aria(lastList(container), 'Bir artır')).toHaveLength(0);
    expect(devCart()).toBe(before);
  });

  it('bayrak açıkken son adım (sohbet içi onay) etkilenmez', async () => {
    flag = true;
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'siparişi tamamla');
    await send(container, 'birinci adres, evet, aras kargo, kapıda nakit');
    await flush(10);

    expect(buttons(container, 'Siparişi onayla (ödeme yükümlülüğü doğar)')).toHaveLength(1);
    expect(container.querySelector<HTMLInputElement>('.tc-agreement-check input')?.checked).toBe(false);
    await send(container, 'sepetten çıkar');
    expect(lockNotes(container)).toBe(1);
  });
});
