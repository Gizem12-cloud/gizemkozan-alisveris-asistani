import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';

// Gece işi A9 (2026-12-01): kullanıcının mesajıyla açılan kart ya da cevap, kullanıcı balonunun altında durur. Açık
// sipariş kartının kendi komutlarında (ör. "devam", "adreslerim", "birinci adres") kart yerinde güncellendiği için
// balonun üstünde kalıyordu; artık kart balonun altına taşınır. Kart kapandıysa (Vazgeç) yerinde kalır.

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
      return json({ conversation_id: 1, reply: 'Siparişini birlikte hazırlayalım.', products: [], actions: [{ type: 'start_checkout' }], platform: 'json' });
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

// Mesaj grupları sırasıyla: "U:<metin>" kullanıcı, "KART" açık sipariş kartı, "A:<metin>" diğer.
const order = (container: HTMLElement) =>
  [...container.querySelectorAll('.tc-message-group')].map((group) => {
    const message = group.querySelector('.tc-message');
    if (message?.classList.contains('tc-message-user')) return `U:${message.textContent}`;
    return group.querySelector('.tc-form') ? 'KART' : `A:${message?.textContent ?? ''}`;
  });

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
  await flush(10);
}

describe('A9 — kullanıcı balonu açtığı kartın üstünde', () => {
  it('kartın komutlarında kart balonun altına taşınır', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'siparişi tamamla');
    expect(order(container).slice(-2)).toEqual(['U:siparişi tamamla', 'KART']);

    await send(container, 'devam');
    expect(order(container).slice(-3)).toEqual(['U:devam', 'KART', 'A:Tamam, adrese geçiyoruz.']);
    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');

    await send(container, 'birinci adres');
    const last = order(container);
    expect(last.indexOf('U:birinci adres')).toBe(last.indexOf('KART') - 1);
    expect(last.filter((item) => item === 'KART')).toHaveLength(1);
  });

  it('Vazgeç onaylanınca kart yerinde kalır (kapanır)', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'siparişi tamamla');
    await send(container, 'vazgeç');
    await send(container, 'evet');
    const list = order(container);
    expect(list.indexOf('U:evet')).toBeGreaterThan(list.findIndex((item) => item.startsWith('A:Siparişini birlikte')));
    expect(container.textContent).toContain('sipariş hazırlığını bıraktım');
  });
});
