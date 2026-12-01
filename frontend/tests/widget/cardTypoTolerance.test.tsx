import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { correctedCardWord, osaDistance, parseCardCommand } from '../../src/widget/commands';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';

// Gece işi — yazım toleransı (A7'nin widget kısmı, 2026-12-01): yalnız sipariş kartı açıkken ve yalnız kartın 5+ harfli
// sabit gezinme kelimelerinde (devam, vazgeç, hayır, tamamla, siparişi…). Kural backend'deki CheckoutIntent::corrected ile
// aynı. Negatifler: "gri al" (kart açık / kapalı) son eklemeyi geri almaz; kartta "gri" Geri değil; "tamam" "tamamla"
// değil; "kapda" ve "havle" ödeme seçmez.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };
const KABAN = { id: 5, name: 'Kaban Mont', brand: null, color: null, price: 799, stock: 1, external_id: '790', variants: [] };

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
      const { message } = JSON.parse(String(init?.body)) as { message: string };
      chats.push(message);
      const base = { conversation_id: 1, products: [], actions: [], platform: 'json' };
      if (message === 'siparişi tamamla') return json({ ...base, reply: 'Siparişini birlikte hazırlayalım.', actions: [{ type: 'start_checkout' }] });
      if (message === 'kaban mont ekle') return json({ ...base, reply: 'Kaban Mont ×1 sepetine ekleniyor.', products: [KABAN], actions: [{ type: 'cart_add', product_id: 5, variant_id: null, quantity: 1 }] });
      return json({ ...base, reply: 'Tamam.' });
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

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
  await flush(10);
}

async function openCard(): Promise<HTMLElement> {
  rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
  const { container } = rendered;
  await flush(8);
  await send(container, 'siparişi tamamla');
  return container;
}

describe('yazım toleransı — saf', () => {
  it('mesafe kuralı backend ile aynı; kısa kelimeler ve kart dışı sözler düzeltilmez', () => {
    expect(osaDistance('deavm', 'devam')).toBe(1);
    expect(correctedCardWord('deavm')).toBe('devam');
    expect(correctedCardWord('vazgee')).toBe('vazgec');
    expect(correctedCardWord('tamamlaa')).toBe('tamamla');
    expect(correctedCardWord('siparsi')).toBe('siparisi');
    expect(correctedCardWord('tamam')).toBe('tamam');
    expect(correctedCardWord('gri')).toBe('gri');
    expect(correctedCardWord('kapda')).toBe('kapda');
    expect(correctedCardWord('havle')).toBe('havle');
    expect(parseCardCommand('deavm')).toEqual({ type: 'continue' });
    expect(parseCardCommand('tamam')).toEqual({ type: 'yes' });
    expect(parseCardCommand('gri')).toBeNull();
    expect(parseCardCommand('gri al')).toBeNull();
    // Seçilebilen ad korunur: "Devamlı Kargo" diye bir kargo varken "devamı" düzeltilmez.
    expect(parseCardCommand('devami', ['devamli', 'kargo'])).toBeNull();
  });
});

describe('yazım toleransı — kart', () => {
  it('kart açıkken "deavm" Devam, "vazgee" Vazgeç sorusu, "siparsi tamamlaa" (Özet) "Önce bu adımı bitirelim."', async () => {
    const container = await openCard();
    await send(container, 'siparsi tamamlaa');
    expect(container.textContent).toContain('Önce bu adımı bitirelim.');
    await send(container, 'deavm');
    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');
    await send(container, 'vazgee');
    expect(container.textContent).toContain('Sipariş hazırlığını bırakmak istediğine emin misin?');
    expect(chats).toEqual(['siparişi tamamla']);
  });

  it('kartta "gri" Geri sayılmaz; "tamam" tamamla sayılmaz', async () => {
    const container = await openCard();
    await send(container, 'devam');
    await send(container, 'gri');
    // Kart adres adımında kalır (Özet'e dönmedi).
    expect(container.textContent).not.toContain('Bir önceki adıma döndüm.');
    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');
    // "tamam" (evet) tamamla sayılmaz: tamamla olsaydı adres adımında "Önce bu adımı bitirelim." derdi.
    await send(container, 'tamam');
    expect(container.textContent).not.toContain('Önce bu adımı bitirelim.');
    expect(navigation.go).not.toHaveBeenCalled();
  });

  it('"kapda" ve "havle" ödeme seçmez', async () => {
    const container = await openCard();
    await send(container, 'birinci adres, evet, aras kargo');
    await flush(10);
    expect(container.textContent).toContain('Ödeme yöntemini seç:');
    await send(container, 'kapda');
    expect(container.querySelector('.tc-review')).toBeNull();
    expect(container.textContent).not.toContain('seçildi.');
    await click(button(container, 'Devam et'));
    await flush(8);
    await send(container, 'Ev');
    await send(container, 'evet');
    await send(container, 'aras kargo');
    await send(container, 'havle');
    expect(container.querySelector('.tc-review')).toBeNull();
    expect(container.textContent).not.toContain('Havale / EFT seçildi.');
  });

  it('"gri al" son eklemeyi geri almaz (kart kapalıyken ve açıkken)', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'kaban mont ekle');
    const added = devCart();
    await send(container, 'gri al');
    expect(devCart()).toBe(added);
    expect(container.textContent).not.toContain('Son ekleme geri alındı.');

    await send(container, 'siparişi tamamla');
    await send(container, 'gri al');
    expect(devCart()).toBe(added);
    expect(container.textContent).not.toContain('Son ekleme geri alındı.');
  });
});
