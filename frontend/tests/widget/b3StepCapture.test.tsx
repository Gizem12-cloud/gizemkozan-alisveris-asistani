import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { isQuestion } from '../../src/widget/commands';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, click, field, flush, json, render, type, type Rendered } from './support/dom';
import { FakeRecognition, installBrowserSpeech } from './support/voice';

// Gece işi B3 (Gizem, 2026-12-01): sipariş kartının Adres ve Telefon adımlarında kartın komutu olmayan ve soru olmayan
// metin backend'e / modele gitmez; widget kendi içinde eşleştirir. Soru bugünkü gibi backend'e gider ("Siparişe devam
// edelim mi?"). Yakalanan mesaj ekranda görünür ama oturum kaydına "[adres bilgisi]" / "[telefon]" yazılır.

const ADDRESSES = vi.hoisted(() => [
  { id: 'ev', title: 'Ev', detail: 'Aladağ / Adana', name: 'Deneme Kullanıcı', line: 'Çiçek Sokak No 1', phone: '05321234547' },
  { id: 'test', title: 'Test', detail: 'Esenler / İstanbul', name: 'Deneme Kullanıcı', line: 'Lale Sokak Papatya Apt', phone: '05321234547' },
  { id: 'ofis', title: 'Ofis', detail: 'Kadıköy / İstanbul', name: 'Deneme Kullanıcı', line: 'Gül Sokak Papatya Apt', phone: '05321234547' },
]);

vi.mock('../../src/widget/platforms/dev/checkout', async (importOriginal) => {
  const mod = await importOriginal<typeof import('../../src/widget/platforms/dev/checkout')>();
  return {
    ...mod,
    createDevCheckout: () => {
      const base = mod.createDevCheckout();
      return { ...base, addresses: async () => ADDRESSES.map((item) => ({ ...item })), setAddress: async () => base.setAddress('ev') };
    },
  };
});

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
        return json({ conversation_id: 1, reply: 'Kargo 2-3 günde gelir.', products: [], actions: [], platform: 'json' });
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

const stored = () => window.sessionStorage.getItem('tsoftchat:session') ?? '';
const choiceTitles = (container: HTMLElement) =>
  [...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].map((b) => b.querySelector('span')?.textContent ?? '');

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

async function atPhoneStep(): Promise<HTMLElement> {
  const container = await atAddressStep();
  await send(container, 'Ev');
  expect(container.textContent).toContain('Siparişte 0532 *** ** 47 numarası kullanılsın mı?');
  return container;
}

describe('B3 — soru tanımı', () => {
  it('"?" ile biter; soru eki; soru sözcüğü', () => {
    expect(isQuestion('kargo ne zaman gelir')).toBe(true);
    expect(isQuestion('kapıda ödeme var mı')).toBe(true);
    expect(isQuestion('yardım eder misin')).toBe(true);
    expect(isQuestion('bu adres doğru?')).toBe(true);
    expect(isQuestion('kaça geliyor')).toBe(true);
    expect(isQuestion('Lale Sokak')).toBe(false);
    expect(isQuestion('bilmiyorum')).toBe(false);
    expect(isQuestion('0532 123 45 67')).toBe(false);
  });
});

describe('B3 — adres adımı', () => {
  it('tek adrese uyan söz ("Lale Sokak") → onay sorusu; backend isteği yok; oturum kaydında metin yok; Evet seçer', async () => {
    const container = await atAddressStep();
    await send(container, 'Lale Sokak');

    expect(container.textContent).toContain('„Test” (Esenler / İstanbul) adresini mi seçiyorsun?');
    expect(chats).toEqual(['siparişi tamamla']);
    expect(stored()).toContain('[adres bilgisi]');
    expect(stored()).not.toContain('Lale');
    // Ekranda müşterinin balonu görünür.
    expect([...container.querySelectorAll('.tc-message-user')].map((m) => m.textContent)).toContain('Lale Sokak');

    await click(button(container, 'Evet'));
    await flush(6);
    expect(container.textContent).toContain('Siparişte 0532 *** ** 47 numarası kullanılsın mı?');
  });

  it('"Başka adres" listeyi yeniden gösterir; yazıyla "hayır" da', async () => {
    const container = await atAddressStep();
    await send(container, 'Lale Sokak');
    await click(button(container, 'Başka adres'));
    expect(choiceTitles(container)).toEqual(['Ev', 'Test', 'Ofis']);

    await send(container, 'Lale Sokak');
    await send(container, 'hayır');
    expect(choiceTitles(container)).toEqual(['Ev', 'Test', 'Ofis']);
  });

  it('iki adrese uyan söz ("Papatya") → "Hangi adres…" + yalnız uyanlar', async () => {
    const container = await atAddressStep();
    await send(container, 'Papatya');
    expect(container.textContent).toContain('Hangi adres: „Test” (Esenler / İstanbul) mu, „Ofis” (Kadıköy / İstanbul) mu?');
    expect(choiceTitles(container)).toEqual(['Test', 'Ofis']);
    expect(chats).toEqual(['siparişi tamamla']);
  });

  it('hiçbiri uymuyor → "Bu adresi kayıtlı adreslerinde bulamadım." + Yeni adres ekle; liste açık', async () => {
    const container = await atAddressStep();
    await send(container, 'Begonya Sokak');
    expect(container.textContent).toContain('Bu adresi kayıtlı adreslerinde bulamadım.');
    expect(buttons(container, 'Yeni adres ekle')).toHaveLength(1);
    expect(choiceTitles(container)).toEqual(['Ev', 'Test', 'Ofis']);
    expect(chats).toEqual(['siparişi tamamla']);
    expect(stored()).not.toContain('Begonya');
  });

  it('ilçe / il sözü bugünkü gibi doğrudan seçer ("Esenler İstanbul")', async () => {
    const container = await atAddressStep();
    await send(container, 'Esenler İstanbul');
    expect(container.textContent).toContain('„Test” adresi seçildi.');
  });

  it('"kargo ne zaman gelir" (soru) → bugünkü gibi backend + "Siparişe devam edelim mi?"', async () => {
    const container = await atAddressStep();
    await send(container, 'kargo ne zaman gelir');
    expect(chats).toEqual(['siparişi tamamla', 'kargo ne zaman gelir']);
    expect(container.textContent).toContain('Siparişe devam edelim mi?');
  });
});

describe('B3 — telefon adımı', () => {
  it('"0532 123 45 67" → onay → Evet → "başka numara" formu dolu açılır; numara kayda girmez', async () => {
    const container = await atPhoneStep();
    await send(container, '0532 123 45 67');
    expect(container.textContent).toContain('Bu numarayı mı kullanalım?');
    expect(chats).toEqual(['siparişi tamamla']);
    expect(stored()).toContain('[telefon]');
    expect(stored()).not.toContain('123 45 67');

    await click(button(container, 'Evet'));
    expect(field(container, 'Yeni cep telefonu').value).toBe('05321234567');
    expect(stored()).not.toContain('05321234567');
  });

  it('Hayır → telefon adımının kendi sorusu ve butonları', async () => {
    const container = await atPhoneStep();
    await send(container, '0532 123 45 67');
    await click(button(container, 'Hayır'));
    expect(container.textContent).toContain('Siparişte 0532 *** ** 47 numarası kullanılsın mı?');
    expect(buttons(container, 'Hayır, başka numara')).toHaveLength(1);
  });

  it('"bilmiyorum" → "Bunu numara olarak anlayamadım." + adımın butonları; backend’e gitmez', async () => {
    const container = await atPhoneStep();
    await send(container, 'bilmiyorum');
    expect(container.textContent).toContain('Bunu numara olarak anlayamadım.');
    expect(buttons(container, 'Hayır, başka numara')).toHaveLength(1);
    expect(chats).toEqual(['siparişi tamamla']);
  });
});

describe('B3 — ses yolu', () => {
  async function say(text: string) {
    await act(async () => {
      FakeRecognition.last().hear(text, true);
      FakeRecognition.last().end();
    });
    await flush(10);
  }

  it('aynı senaryolar sesle: onay sorusu okunur (açık adres okunmaz), numara onayı; backend’e gitmez', async () => {
    const speech = installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await click(container.querySelector<HTMLButtonElement>('button[aria-label="Sesli konuş"]')!);
    const spoken = () => speech.utterances.map((u) => u.text).join(' ');
    async function turn(text: string, heard: string) {
      await say(text);
      await vi.waitFor(() => expect(spoken()).toContain(heard));
      speech.finishSpeaking();
      await flush();
    }

    await turn('siparişi tamamla', 'Devam edelim mi?');
    await turn('devam', 'Siparişin hangi adrese gelsin?');
    await turn('Lale Sokak', '„Test” (Esenler / İstanbul) adresini mi seçiyorsun?');
    await turn('evet', 'sonu 47 olan numaran');
    await turn('0532 123 45 67', 'Bu numarayı mı kullanalım?');
    await turn('bilmiyorum', 'Bunu numara olarak anlayamadım. Siparişte sonu 47 olan numaran kullanılsın mı?');
    expect(buttons(container, 'Hayır, başka numara')).toHaveLength(1);

    expect(chats).toEqual(['siparişi tamamla']);
    for (const secret of ['Lale', 'Papatya', '123 45 67', 'Deneme Kullanıcı']) expect(spoken()).not.toContain(secret);
    expect(stored()).not.toContain('Lale');
    expect(stored()).not.toContain('123 45 67');
  });
});
