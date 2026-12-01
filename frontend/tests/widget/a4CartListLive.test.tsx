import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';
import { FakeRecognition, installBrowserSpeech } from './support/voice';

// Gece işi A4 (2026-12-01): açık sipariş kartı yokken "sepeti göster / getir" (yazılı ve sesli) her zaman canlı listeyi
// açar; kısa özet ("Sepetin: 1 ürün") yalnız kapanan eski liste balonunda. Bugünkü kod bunu sağlıyor (demo'daki özet
// balonu sipariş kartından sonra kapanan listeydi — korunan davranış); bu test beklentiyi kilitler.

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
    vi.fn(async (url: string, init?: RequestInit) => {
      if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [] });
      const { message } = JSON.parse(String(init?.body)) as { message: string };
      if (message.includes('tamamla')) return json({ conversation_id: 1, reply: 'Siparişini birlikte hazırlayalım.', products: [], actions: [{ type: 'start_checkout' }], platform: 'json' });
      if (message.includes('sepet')) return json({ conversation_id: 1, reply: 'Sepetin:', products: [], actions: [{ type: 'get_cart' }], platform: 'json' });
      return json({ conversation_id: 1, reply: 'Tamam.', products: [], actions: [], platform: 'json' });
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

const liveLists = (container: HTMLElement) => container.querySelectorAll('.tc-cart-list').length;
const bubbles = (container: HTMLElement) => [...container.querySelectorAll('.tc-message-assistant')].map((m) => m.textContent ?? '');

describe('A4 — "sepeti göster" canlı liste', () => {
  it('yazıyla: kapanan karttan sonra "sepeti göster" ve "sepeti getir" canlı liste; eski liste balonunda kısa özet', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    const send = async (text: string) => {
      await type(container.querySelector<HTMLInputElement>('.tc-input input')!, text);
      await click(button(container, 'Gönder'));
      await flush(10);
    };

    await send('sepeti göster');
    expect(liveLists(container)).toBe(1);
    await send('siparişi tamamla');
    await click(button(container, 'Vazgeç'));
    await click(button(container, 'Evet, bırak'));
    await send('sepeti göster');
    expect(liveLists(container)).toBe(1);
    expect(container.querySelector('.tc-cart-list button[aria-label="Bir artır"]')).not.toBeNull();
    await send('sepeti getir');
    expect(liveLists(container)).toBe(1);
    expect(bubbles(container).filter((text) => text === 'Sepetin: 1 ürün').length).toBeGreaterThanOrEqual(2);
  });

  it('sesle: aynı', async () => {
    const speech = installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await click(container.querySelector<HTMLButtonElement>('button[aria-label="Sesli konuş"]')!);
    async function turn(text: string, heard: string) {
      const before = speech.utterances.length;
      await act(async () => {
        FakeRecognition.last().hear(text, true);
        FakeRecognition.last().end();
      });
      await flush(10);
      await vi.waitFor(() => expect(speech.utterances.slice(before).map((u) => u.text).join(' ')).toContain(heard));
      speech.finishSpeaking();
      await flush();
    }

    await turn('sepeti göster', 'Sepetinde 1 ürün var.');
    await turn('siparişi tamamla', 'Devam edelim mi?');
    await turn('vazgeç', 'emin misin');
    await turn('evet', 'bıraktım');
    await turn('sepeti göster', 'Sepetinde 1 ürün var.');
    expect(liveLists(container)).toBe(1);
    expect(container.querySelector('.tc-cart-list button[aria-label="Bir artır"]')).not.toBeNull();
  });
});
