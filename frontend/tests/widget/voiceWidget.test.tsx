import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import { BROWSER_PRIVACY_NOTE } from '../../src/widget/voice/browser';
import { VOICE_TEXT } from '../../src/widget/voice/texts';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type Rendered } from './support/dom';
import { FakeRecognition, installBrowserSpeech } from './support/voice';

// Sesli konuşma widget'ın içinde (2026-11-23), sahte Web Speech + sahte backend (geliştirme platformu): bir sesli
// sohbetin yolculuğu (dinle → gönder → kartlar + sesli özet → yine dinle), söz kesme, form duraklatması ve Devam,
// sekme gizlenince kapanma, bas-konuş, destek yoksa butonlar yok, konuşmadan çıkan metnin maskelenmesi.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };
const PRODUCTS = [
  { id: 1, name: 'Nehir Kanvas Sırt Çantası', brand: 'Nehir', color: null, price: 899.9, stock: 1 },
  { id: 2, name: 'Deri Omuz Çantası', brand: 'Nehir', color: null, price: '1250.00', stock: 1 },
  { id: 3, name: 'Hasır Şapka', brand: null, color: null, price: 349, stock: 1 },
];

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
        const products = message.includes('çanta') ? PRODUCTS : [];
        return json({ conversation_id: 1, reply: products.length ? 'Şu ürünleri buldum.' : 'Tamam, not aldım.', products, actions: [], platform: 'json' });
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
  Object.defineProperty(document, 'visibilityState', { value: 'visible', configurable: true });
});

// Başlıktaki simge butonu (adı "Sesli konuş").
const START = 'button[aria-label="Sesli konuş"]';
const startButton = (container: HTMLElement) => container.querySelector<HTMLButtonElement>(START)!;
const bar = (container: HTMLElement) => container.querySelector('.tc-voice-bar')?.textContent ?? '';

// Kullanıcı söyler ve susar (tarayıcı dinlemeyi bitirir).
async function say(text: string) {
  await act(async () => {
    FakeRecognition.last().hear(text, true);
    FakeRecognition.last().end();
  });
  await flush();
}

describe('sesli sohbet modu', () => {
  it('yolculuk: Sesli konuş → dinler → gönderir → kartlar ekranda, özet sesli → okuma bitince yine dinler', async () => {
    const speech = installBrowserSpeech({ voices: [{ name: 'Yelda', lang: 'tr-TR', localService: true }] });
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await click(startButton(container));
    expect(bar(container)).toContain('Dinliyorum...');
    // İlk kullanımda gizlilik notu.
    expect(container.textContent).toContain(BROWSER_PRIVACY_NOTE);
    expect(FakeRecognition.last().lang).toBe('tr-TR');

    await act(async () => FakeRecognition.last().hear('nehir çanta'));
    expect(bar(container)).toContain('“nehir çanta”');

    await say('nehir çanta var mı');
    expect(chats).toEqual(['nehir çanta var mı']);
    // Kullanıcının mesajı ve kartlar ekranda.
    expect([...container.querySelectorAll('.tc-message-user')].map((m) => m.textContent)).toEqual(['nehir çanta var mı']);
    expect(container.querySelectorAll('.tc-card')).toHaveLength(3);
    expect(bar(container)).toContain('Konuşuyorum...');
    expect(speech.speaking()).toBe(
      '3 ürün buldum. İlki Nehir Kanvas Sırt Çantası, 899 lira 90 kuruş. İkincisi Deri Omuz Çantası, 1250 lira. Üçüncüsü Hasır Şapka, 349 lira.',
    );

    const watching = FakeRecognition.last();
    await act(async () => speech.finishSpeaking());
    expect(bar(container)).toContain('Dinliyorum...');
    expect(watching.aborted).toBe(true);
    expect(FakeRecognition.last()).not.toBe(watching);

    // Bitir: mikrofon bırakılır, çubuk kapanır, "Sesli konuş" geri gelir.
    const mic = FakeRecognition.last();
    await click(button(container, 'Bitir'));
    expect(mic.aborted).toBe(true);
    expect(container.querySelector('.tc-voice-bar')).toBeNull();
    expect(container.querySelectorAll(START)).toHaveLength(1);
  });

  it('bot konuşurken kullanıcı konuşursa okuma kesilir ve söylediği gönderilir', async () => {
    const speech = installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await click(startButton(container));
    await say('çanta göster');
    expect(bar(container)).toContain('Konuşuyorum...');
    speech.synth.cancel.mockClear();

    // Ara sonuç okumayı kesmez; kesinleşen söz parçası (2+ yeni kelime) keser, aynı dinleme sürer.
    await act(async () => FakeRecognition.last().hear('hayır not al'));
    expect(speech.synth.cancel).not.toHaveBeenCalled();
    await act(async () => FakeRecognition.last().hear('hayır not al', true));
    expect(speech.synth.cancel).toHaveBeenCalled();
    expect(speech.speaking()).toBe('');
    expect(bar(container)).toContain('Dinliyorum...');

    // Kullanıcı sözünü bitirir (Chrome: kesinleşen parçanın ardına yeni parça).
    await say('lütfen');
    expect(chats).toEqual(['çanta göster', 'hayır not al lütfen']);
  });

  it('giriş formu açılınca duraklar ve söyler; form kapanınca Devam ile sürer', async () => {
    const speech = installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await click(startButton(container));
    const mic = FakeRecognition.last();

    await click(button(container, 'Giriş yap'));
    expect(bar(container)).toContain(VOICE_TEXT.formPaused);
    expect(speech.speaking()).toBe(VOICE_TEXT.formPaused);
    expect(mic.aborted).toBe(true);
    expect(button(container, 'Devam').disabled).toBe(true);

    await click(button(container, 'Vazgeç'));
    const sessions = FakeRecognition.instances.length;
    expect(button(container, 'Devam').disabled).toBe(false);
    await click(button(container, 'Devam'));
    expect(bar(container)).toContain('Dinliyorum...');
    expect(FakeRecognition.instances.length).toBe(sessions + 1);
  });

  it('sekme gizlenince kapanır, mikrofon bırakılır, not görünür', async () => {
    installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await click(startButton(container));
    const mic = FakeRecognition.last();

    await act(async () => {
      Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true });
      document.dispatchEvent(new Event('visibilitychange'));
    });

    expect(mic.aborted).toBe(true);
    expect(container.querySelector('.tc-voice-bar')).toBeNull();
    expect(container.textContent).toContain(VOICE_TEXT.hidden);
  });

  it('konuşmadan çıkan metin normal mesaj gibi maskelenir (oturum kaydında telefon yok)', async () => {
    installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    await click(startButton(rendered.container));

    await say('telefonum 0532 765 43 21');

    const stored = JSON.stringify({ ...window.sessionStorage });
    expect(stored).toContain('[telefon gizlendi]');
    expect(stored).not.toContain('765 43 21');
  });
});

describe('bas-konuş ve destek', () => {
  it('mikrofon butonu: söylenen mesaj kutusuna yazılır, Gönder’e basılana kadar gönderilmez', async () => {
    installBrowserSpeech({ synthesis: false });
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    const input = container.querySelector<HTMLInputElement>('.tc-input input')!;

    // Sesli okuma yok: sohbet modu yok, bas-konuş var.
    expect(container.querySelectorAll(START)).toHaveLength(0);
    await click(container.querySelector<HTMLButtonElement>('button[aria-label="Sesle yaz"]')!);
    await act(async () => FakeRecognition.last().hear('kırmızı çanta'));
    expect(input.value).toBe('kırmızı çanta');

    await act(async () => FakeRecognition.last().end());
    expect(container.querySelector('button[aria-label="Sesle yaz"]')).not.toBeNull();
    expect(chats).toEqual([]);

    await click(button(container, 'Gönder'));
    expect(chats).toEqual(['kırmızı çanta']);
  });

  it('tarayıcı desteklemiyorsa ses butonları görünmez', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);

    expect(rendered.container.querySelectorAll(START)).toHaveLength(0);
    expect(rendered.container.querySelector('.tc-mic')).toBeNull();
  });

  it('panel kapanınca mikrofon bırakılır', async () => {
    installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    await click(startButton(rendered.container));
    const mic = FakeRecognition.last();

    await click(rendered.container.querySelector<HTMLButtonElement>('.tc-close')!);

    expect(mic.aborted).toBe(true);
  });
});
