import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { questionParticle, topChoices } from '../../src/widget/commands';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, click, flush, json, render, type, type Rendered } from './support/dom';

// Gece işi B2 (2026-12-01): adres; adı, ilçesi ya da iliyle seçilebilir. Özet adımında il / ilçe / başlık sözü de adres
// adımına taşınır; adres adımında tek adrese uyan söz doğrudan seçer; birden çok adres uyarsa "Hangi adres: … mı, … mu?"
// + yalnız uyan adreslerin butonları. Geliştirme platformunun adres listesi bu dosyada üç adresle değiştirilir.

const ADDRESSES = vi.hoisted(() => [
  { id: 'ev', title: 'Ev', detail: 'Aladağ / Adana', name: 'Deneme Kullanıcı', line: 'Çiçek Sokak No 1', phone: '05321234547' },
  { id: 'test', title: 'Test', detail: 'Esenler / İstanbul', name: 'Deneme Kullanıcı', line: 'Lale Sokak No 2', phone: '05321234547' },
  { id: 'ofis', title: 'Ofis', detail: 'Kadıköy / İstanbul', name: 'Deneme Kullanıcı', line: 'Gül Sokak No 3', phone: '05321234547' },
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

const choiceTitles = (container: HTMLElement) =>
  [...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].map((b) => b.querySelector('span')?.textContent ?? '');

async function openSummary(): Promise<HTMLElement> {
  rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
  const { container } = rendered;
  await flush(8);
  await send(container, 'siparişi tamamla');
  return container;
}

describe('B2 — adres il / ilçe / başlıkla', () => {
  it('saf: eşit uyan seçenekler ve soru eki', () => {
    const labels = ADDRESSES.map((item) => [item.title, item.detail]);
    expect(topChoices('İstanbul', labels)).toEqual([1, 2]);
    expect(topChoices('Esenler İstanbul', labels)).toEqual([1]);
    expect(topChoices('kırmızı elbise', labels)).toEqual([]);
    expect(questionParticle('Adana')).toBe('mı');
    expect(questionParticle('İstanbul')).toBe('mu');
  });

  it('Özet’te "Esenler İstanbul" → adres adımında „Test” seçilir; backend’e gitmez', async () => {
    const container = await openSummary();
    await send(container, 'Esenler İstanbul');
    await flush(10);
    expect(container.textContent).toContain('Siparişte 0532 *** ** 47 numarası kullanılsın mı?');
    expect(chats).toEqual(['siparişi tamamla']);
  });

  it('adres adımında "İstanbul" (iki adres) → "Hangi adres…" + yalnız uyan butonlar; "Başka adres" listeyi geri getirir', async () => {
    const container = await openSummary();
    await click(button(container, 'Devam et'));
    await flush(6);
    await send(container, 'İstanbul');

    expect(container.textContent).toContain('Hangi adres: „Test” (Esenler / İstanbul) mu, „Ofis” (Kadıköy / İstanbul) mu?');
    expect(choiceTitles(container)).toEqual(['Test', 'Ofis']);
    expect(chats).toEqual(['siparişi tamamla']);

    await click(button(container, 'Başka adres'));
    expect(choiceTitles(container)).toEqual(['Ev', 'Test', 'Ofis']);
  });

  it('Özet’ten "İstanbul" → adres adımında aynı soru; "Ofis" yazınca seçilir', async () => {
    const container = await openSummary();
    await send(container, 'İstanbul');
    await flush(10);
    expect(container.textContent).toContain('Hangi adres: „Test” (Esenler / İstanbul) mu, „Ofis” (Kadıköy / İstanbul) mu?');
    await send(container, 'Ofis');
    expect(container.textContent).toContain('„Ofis” adresi seçildi.');
    expect(buttons(container, 'Evet')).toHaveLength(1);
  });

  it('başlık ("Ev") ve ilçe ("Aladağ") adres adımında doğrudan seçer; soru cümlesi seçmez', async () => {
    const container = await openSummary();
    await click(button(container, 'Devam et'));
    await flush(6);
    await send(container, 'Aladağ');
    expect(container.textContent).toContain('„Ev” adresi seçildi.');
  });
});
