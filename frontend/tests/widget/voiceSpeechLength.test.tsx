import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import { shortenSpeech } from '../../src/widget/voice/spokenReply';
import WidgetChat from '../../src/widget/WidgetChat';
import { flush, json, render, type Rendered } from './support/dom';
import { FakeRecognition, installBrowserSpeech } from './support/voice';

// Gece işi C2 (2026-12-01): sesli cevaplar kısalır — sipariş kartının Özet tarifi "N ürün, toplam X lira Y kuruş";
// sohbet içi son adımda sözleşme cümlesi yerine "Onaylamak için kutuyu işaretleyip butona bas.". Testli okuma metinleri
// ve ekrandaki metin değişmez.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };

let rendered: Rendered | null = null;
let flag = false;

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
  flag = false;
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string) => {
      const features = { features: { in_chat_order: flag } };
      if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [], ...features });
      return json({ conversation_id: 1, reply: 'Siparişini birlikte hazırlayalım.', products: [], actions: [{ type: 'start_checkout' }], platform: 'json', ...features });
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

describe('C2 — kısa sesli cevaplar (saf)', () => {
  it('Özet tarifi ve sohbet içi son adım kısalır; başka metin değişmez', () => {
    expect(shortenSpeech('Siparişini birlikte hazırlayalım. Sepetinde 2 ürün var (toplam 3 adet), genel toplam 3.647,80 TL. Devam edelim mi?')).toBe(
      'Siparişini birlikte hazırlayalım. 2 ürün, toplam 3647 lira 80 kuruş. Devam edelim mi?',
    );
    expect(
      shortenSpeech('Özet: adres Ev, kargo Aras Kargo, ödeme Havale / EFT. Siparişi burada onaylamak için sözleşmeleri okuyup kutuyu işaretle ve "Siparişi onayla"ya elle bas; ödeme sayfasında tamamlamak istersen "ödeme sayfasına geç" de.'),
    ).toBe('Özet: adres Ev, kargo Aras Kargo, ödeme Havale / EFT. Onaylamak için kutuyu işaretleyip butona bas.');
    expect(shortenSpeech('Sepetinde 2 ürün var. Toplam tutar: 2700 lira.')).toBe('Sepetinde 2 ürün var. Toplam tutar: 2700 lira.');
  });
});

describe('C2 — sesli modda', () => {
  async function voiceTurns(lines: [string, string][]): Promise<string> {
    const speech = installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await act(async () => container.querySelector<HTMLButtonElement>('button[aria-label="Sesli konuş"]')!.click());
    await flush();
    for (const [said, heard] of lines) {
      const before = speech.utterances.length;
      await act(async () => {
        FakeRecognition.last().hear(said, true);
        FakeRecognition.last().end();
      });
      await flush(10);
      await vi.waitFor(() => expect(speech.utterances.slice(before).map((u) => u.text).join(' ')).toContain(heard));
      speech.finishSpeaking();
      await flush();
    }
    return speech.utterances.map((u) => u.text).join(' ');
  }

  it('sipariş kartının Özet tarifi: "1 ürün, toplam 100 lira. Devam edelim mi?"', async () => {
    const spoken = await voiceTurns([['siparişi tamamla', 'Devam edelim mi?']]);
    expect(spoken).toContain('1 ürün, toplam 100 lira. Devam edelim mi?');
    expect(spoken).not.toContain('genel toplam 100,00 TL');
  });

  it('bayrak açık son adım: sözleşme cümlesi yerine kısa yönerge', async () => {
    flag = true;
    const spoken = await voiceTurns([
      ['siparişi tamamla', 'Devam edelim mi?'],
      ['birinci adres, evet, aras kargo, havale', 'Onaylamak için kutuyu işaretleyip butona bas.'],
    ]);
    expect(spoken).not.toContain('sözleşmeleri okuyup');
    expect(spoken).not.toContain('Deneme Kullanıcı');
  });
});
