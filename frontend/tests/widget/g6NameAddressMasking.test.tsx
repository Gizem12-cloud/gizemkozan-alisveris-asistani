import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import {
  forgetKnownPersonalData,
  hasAddressMarker,
  maskAddress,
  maskKnownPersonalData,
  maskPersonalData,
  rememberKnownAddress,
  rememberKnownName,
} from '../../src/widget/personalData';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, click, flush, json, render, type, type Rendered } from './support/dom';

// Gün işi G6 (2026-12-01): widget bildiği kişisel ifadeleri (üyenin adı soyadı, bu sayfada yüklenmiş kayıtlı adreslerin en az
// 2 kelimelik parçaları) gönderilecek mesajda "[ad]" / "[adres bilgisi]" ile değiştirir; adres işareti içeren mesaj
// backend'e gitmez, widget "Adres eklemek mi istiyorsun?" diye sorar. Oturum kaydına "[adres bilgisi]".

const ADDRESSES = vi.hoisted(() => [
  { id: 'ev', title: 'Ev', detail: 'Kadıköy / İstanbul', name: 'Ayşe Yılmaz', line: 'Moda Mahallesi, Gül Konutları B Blok', phone: '05321234547' },
]);

vi.mock('../../src/widget/platforms/dev/checkout', async (importOriginal) => {
  const mod = await importOriginal<typeof import('../../src/widget/platforms/dev/checkout')>();
  return {
    ...mod,
    createDevCheckout: () => {
      const base = mod.createDevCheckout();
      return { ...base, addresses: async () => ADDRESSES.map((item) => ({ ...item })) };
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
  forgetKnownPersonalData();
  chats = [];
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [] });
      if (String(url).endsWith('/api/widget/chat')) {
        chats.push((JSON.parse(String(init?.body)) as { message: string }).message);
        return json({ conversation_id: 1, reply: 'Tamamdır.', products: [], actions: [], platform: 'json' });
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

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
  await flush(10);
}

const stored = () => window.sessionStorage.getItem('tsoftchat:session') ?? '';

async function open(loggedIn: boolean): Promise<HTMLElement> {
  if (loggedIn) window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
  rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
  await flush(8);
  // platform bilinsin (karşılama ucu "json" döner)
  return rendered.container;
}

describe('G6 — kurallar', () => {
  it('adres işareti: mahalle / sokak / cadde / bulvar / apartman ve kısaltmaları; no:, kat, daire tek başına değil', () => {
    for (const text of ['Moda Mah. Lale Sok. No:7', 'Bağdat Caddesi 12', 'Atatürk Bulvarı', 'Papatya Apt. kat 2', 'lale sokağında oturuyorum', 'Gül sk. 5']) {
      expect(hasAddressMarker(text)).toBe(true);
    }
    for (const text of ['sipariş no: 12345 nerede', 'daire etek var mı', '3 kat daha ucuz', 'İstanbul', 'Kadıköy ilçesine kargo']) {
      expect(hasAddressMarker(text)).toBe(false);
    }
    expect(maskAddress('Moda Mah. Lale Sok. No:7 34710 Kadıköy; kargo ne zaman?')).toBe('[adres bilgisi]; kargo ne zaman?');
    expect(maskPersonalData('adresim Lale Sokak No 7')).toBe('[adres bilgisi]');
  });

  it('bilinen ad soyad ve en az 2 kelimelik adres parçaları; tek kelime maskelenmez', () => {
    rememberKnownName('Ayşe Yılmaz');
    rememberKnownName('Ayşe');
    rememberKnownAddress('Moda Mahallesi, Lale Sokak No 7, Kadıköy');
    expect(maskKnownPersonalData('AYŞE YILMAZ adına lale sokak no 7 için Kadıköy fiyatı')).toBe('[ad] adına [adres bilgisi] için Kadıköy fiyatı');
    expect(maskKnownPersonalData('Ayşe için bir hediye')).toBe('Ayşe için bir hediye');
    expect(maskKnownPersonalData('Moda Mahallesi tarafı')).toBe('[adres bilgisi] tarafı');
  });
});

describe('G6 — widget', () => {
  it('işaretli adres: backend isteği yok, soru + Evet / Hayır, oturum kaydında "[adres bilgisi]"; Hayır → "Tamam."', async () => {
    const container = await open(true);
    await send(container, 'Moda Mah. Lale Sok. No 7 adresime gönder');

    expect(chats).toEqual([]);
    expect(container.textContent).toContain('Adres eklemek mi istiyorsun?');
    expect(stored()).toContain('[adres bilgisi]');
    expect(stored()).not.toContain('Lale');
    expect([...container.querySelectorAll('.tc-message-user')].map((m) => m.textContent)).toContain('Moda Mah. Lale Sok. No 7 adresime gönder');

    await click(button(container, 'Hayır'));
    await flush(4);
    expect(container.textContent).toContain('Tamam.');
    expect(buttons(container, 'Evet')).toHaveLength(0);
    expect(chats).toEqual([]);
  });

  it('Evet (üye): boş yeni adres formu açılır; yazıyla "evet" de', async () => {
    const container = await open(true);
    await send(container, 'Bağdat Caddesi No 5');
    await send(container, 'evet');
    await flush(10);

    expect(chats).toEqual([]);
    expect(container.querySelector('form, .tc-form')).not.toBeNull();
    expect(container.textContent).toContain('Adres başlığı');
  });

  it('Evet (misafir): "Adres eklemek için giriş yapmalısın." + giriş kartı', async () => {
    const container = await open(false);
    await send(container, 'Bağdat Caddesi No 5');
    await click(button(container, 'Evet'));
    await flush(6);

    expect(container.textContent).toContain('Adres eklemek için giriş yapmalısın.');
    expect(buttons(container, 'Giriş yap').length + container.querySelectorAll('input[type="password"]').length).toBeGreaterThan(0);
    expect(chats).toEqual([]);
  });

  it('yüklenmiş kayıtlı adresin parçası ve adı soyadı gönderilecek mesajda maskeli; ekranda yazıldığı gibi', async () => {
    const container = await open(true);
    await send(container, 'adreslerim');
    await flush(10);
    // Adres işareti olmayan parça ("Gül Konutları B Blok") ve ad soyad: mesaj gider, maskeli.
    await send(container, 'Ayşe Yılmaz için gül konutları b blok tarafına hediye öner');

    expect(chats).toEqual(['[ad] için [adres bilgisi] tarafına hediye öner']);
    expect(stored()).not.toContain('Yılmaz');
    expect(stored()).not.toContain('Konutları');
    expect([...container.querySelectorAll('.tc-message-user')].map((m) => m.textContent)).toContain('Ayşe Yılmaz için gül konutları b blok tarafına hediye öner');
  });
});
