import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { addressOrdinalIn, ordinalIn } from '../../src/widget/commands';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';

// Gece işi B1 (2026-12-01): tarayıcının sesli tanıması "birinci adres"i "1 adres" yazıyor ve tanınmıyordu. Adres adımında
// (ve Özet'ten adres adımına ileri sarmada) "1 adres", "1.", "bir numara", "ilki", "ikincisi" o sıradaki adresi seçer.
// ordinalIn'in genel davranışı değişmez.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };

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
        return json({ conversation_id: 1, reply: 'Tamam.', products: [], actions: [], platform: 'json' });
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

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
  await flush(10);
}

async function atAddressStep(): Promise<HTMLElement> {
  rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
  const { container } = rendered;
  await flush(8);
  await send(container, 'siparişi tamamla');
  await click(button(container, 'Devam et'));
  await flush(6);
  expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');
  return container;
}

describe('B1 — adres adımında sıra sözü', () => {
  it('saf: "1 adres", "bir numara", "1.", "ilki", "ikincisi"; ordinalIn değişmedi', () => {
    expect(addressOrdinalIn('1 adres')).toBe(0);
    expect(addressOrdinalIn('2 numaralı adres')).toBe(1);
    expect(addressOrdinalIn('bir numara')).toBe(0);
    expect(addressOrdinalIn('1.')).toBe(0);
    expect(addressOrdinalIn('ilki')).toBe(0);
    expect(addressOrdinalIn('ikincisi')).toBe(1);
    expect(addressOrdinalIn('bir adres daha ekle')).toBeNull();
    expect(addressOrdinalIn('kargo ne zaman gelir')).toBeNull();
    expect(ordinalIn('1 adres')).toBeNull();
    expect(ordinalIn('adedini 2 yap')).toBeNull();
  });

  for (const [said, title] of [['1 adres', 'Ev'], ['bir numara', 'Ev'], ['1.', 'Ev'], ['ilki', 'Ev'], ['ikincisi', 'İş']] as const) {
    it(`adres adımında "${said}" → „${title}”`, async () => {
      const container = await atAddressStep();
      await send(container, said);
      expect(container.textContent).toContain(`„${title}” adresi seçildi.`);
      expect(chats).toEqual(['siparişi tamamla']);
    });
  }

  it('Özet’ten ileri sarma: "1 adres, evet, aras kargo, kapıda nakit"', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'siparişi tamamla');
    await send(container, '1 adres, evet, aras kargo, kapıda nakit');
    await flush(10);
    const review = container.querySelector('.tc-review')?.textContent ?? '';
    expect(review).toContain('Teslimat adresiEv (Kadıköy / İstanbul)');
    expect(review).toContain('ÖdemeKapıda ödeme · Nakit');
  });
});
