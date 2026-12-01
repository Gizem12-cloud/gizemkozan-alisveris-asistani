import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, click, flush, json, render, type, type Rendered } from './support/dom';
import { FakeRecognition, installBrowserSpeech } from './support/voice';

// Gece işi T (2026-12-01): korunan davranışların sonraki aşamalardan (S kilidi, 7b, 7d) önce kilitlenmesi. Kod
// değişmedi; bu testler bugünkü davranışı yazar. Geliştirme platformu (sahte sepet / sipariş uçları) ve sahte backend.
// T1 sepet listesi ve Özet'in − / + / ×'i; T2 sesli okumada kişisel veri yok; T3 ses yolundan giden mesaj yazılanla aynı
// yoldan; T4 ileri sarma yazıyla ve sesle aynı, iki yöntemli saklı söz ödemeyi seçmez.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };

let rendered: Rendered | null = null;
let chats: { body: Record<string, unknown>; credentials: RequestCredentials | undefined }[] = [];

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
        const body = JSON.parse(String(init?.body)) as Record<string, unknown>;
        chats.push({ body, credentials: init?.credentials });
        const message = String(body.message);
        if (message === 'siparişi tamamla') return json({ conversation_id: 1, reply: 'Siparişini birlikte hazırlayalım.', products: [], actions: [{ type: 'start_checkout' }], platform: 'json' });
        if (message === 'sepeti göster') return json({ conversation_id: 1, reply: 'Sepetin:', products: [], actions: [{ type: 'get_cart' }], platform: 'json' });
        return json({ conversation_id: 1, reply: 'Tamam.', products: [], actions: [], platform: 'json' });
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

const member = () => window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
const devCart = (items: { productId: string; variantId: string | null; quantity: number }[]) =>
  window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify(items));
const cartItems = () => JSON.parse(window.sessionStorage.getItem('tsoftchat:devcart') ?? '[]') as { productId: string; quantity: number }[];
const aria = (container: HTMLElement, label: string) => [...container.querySelectorAll<HTMLButtonElement>(`button[aria-label="${label}"]`)];
const lastCard = (container: HTMLElement) => [...container.querySelectorAll('.tc-form')].at(-1) as HTMLElement;
const review = (container: HTMLElement) => container.querySelector('.tc-review')?.textContent ?? '';

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
  await flush(8);
}

async function say(text: string) {
  await act(async () => {
    FakeRecognition.last().hear(text, true);
    FakeRecognition.last().end();
  });
  await flush(8);
}

describe('T1 — sepet listesi ve Özet düzenlemesi', () => {
  it('kart kapalıyken (Vazgeç sonrası) sepet listesinde − / + / × ve [Siparişi tamamla] çalışır', async () => {
    member();
    devCart([
      { productId: '780', variantId: null, quantity: 2 },
      { productId: '781', variantId: null, quantity: 1 },
    ]);
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'siparişi tamamla');
    await click(button(container, 'Vazgeç'));
    await click(button(container, 'Evet, bırak'));

    await send(container, 'sepeti göster');
    const list = () => [...container.querySelectorAll('.tc-cart-list')].at(-1) as HTMLElement;
    expect(aria(list(), 'Bir artır')).toHaveLength(2);

    await click(aria(list(), 'Bir azalt')[0]);
    await flush(8);
    expect(cartItems().find((item) => item.productId === '780')?.quantity).toBe(1);
    await click(aria(list(), 'Bir artır')[0]);
    await flush(8);
    expect(cartItems().find((item) => item.productId === '780')?.quantity).toBe(2);
    await click(aria(list(), '781 sepetten çıkar')[0]);
    await flush(8);
    expect(cartItems().map((item) => item.productId)).toEqual(['780']);

    await click(buttons(list(), 'Siparişi tamamla')[0]);
    await flush(12);
    expect(buttons(container, 'Devam et')).toHaveLength(1);
    expect(lastCard(container).textContent).toContain('Ürün 780');
  });

  it('kart açık ve Özet adımındayken Özet’in − / + / ×’i çalışır', async () => {
    member();
    devCart([
      { productId: '780', variantId: null, quantity: 1 },
      { productId: '781', variantId: null, quantity: 1 },
    ]);
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'siparişi tamamla');

    await click(aria(lastCard(container), 'Bir artır')[1]);
    await flush(10);
    expect(cartItems().find((item) => item.productId === '781')?.quantity).toBe(2);
    await click(aria(lastCard(container), 'Bir azalt')[1]);
    await flush(10);
    expect(cartItems().find((item) => item.productId === '781')?.quantity).toBe(1);
    await click(aria(lastCard(container), 'Ürün 780 sepetten çıkar')[0]);
    await flush(10);
    expect(cartItems().map((item) => item.productId)).toEqual(['781']);
    expect(buttons(container, 'Devam et')).toHaveLength(1);
  });
});

describe('T2 — sesli okumada kişisel veri yok', () => {
  it('adres adımında ve adres listesinde yalnız başlık + ilçe / il; telefon adımında yalnız son 2 hane', async () => {
    member();
    devCart([{ productId: '780', variantId: null, quantity: 1 }]);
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
    await turn('devam', 'Siparişin hangi adrese gelsin? 1) Ev, Kadıköy / İstanbul.');
    await turn('birinci adres', 'sonu 47 olan numaran');
    // Ekranda maskeli numara ve butonda ad soyad / açık adres var; okunan metinde yok.
    expect(container.textContent).toContain('0532 *** ** 47');
    for (const secret of ['Deneme Kullanıcı', 'Moda', '0532', '1234547', '05321234547', '*** **']) {
      expect(spoken(), `okunan metinde: ${secret}`).not.toContain(secret);
    }

    await turn('vazgeç', 'emin misin');
    await turn('evet', 'bıraktım');
    await turn('adreslerim', 'Kayıtlı adreslerin aşağıda');
    expect(spoken()).toContain('1) Ev, Kadıköy / İstanbul.');
    for (const secret of ['Deneme Kullanıcı', 'Moda', '0532', '1234547']) {
      expect(spoken(), `okunan metinde: ${secret}`).not.toContain(secret);
    }
  });
});

describe('T3 — ses yolundan giden mesaj yazılanla aynı yoldan', () => {
  it('oturum kaydında maskeli; backend gövdesinde bugünkü alanlar dışında alan yok; credentials omit', async () => {
    installBrowserSpeech();
    const text = 'kargo nerede, telefonum 0532 765 43 21, e-postam ali.veli@ornek-posta.com';
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);

    await send(container, text);
    await click(container.querySelector<HTMLButtonElement>('button[aria-label="Sesli konuş"]')!);
    await say(text);

    expect(chats).toHaveLength(2);
    const [typed, voiced] = chats;
    const allowed = ['store_key', 'visitor_id', 'member_id', 'conversation_id', 'message', 'context'];
    for (const chat of chats) {
      expect(Object.keys(chat.body).every((key) => allowed.includes(key))).toBe(true);
      expect(chat.credentials).toBe('omit');
    }
    expect(voiced.body.message).toBe(typed.body.message);
    expect(Object.keys(voiced.body).filter((key) => key !== 'conversation_id').sort()).toEqual(
      Object.keys(typed.body).filter((key) => key !== 'conversation_id').sort(),
    );

    const stored = JSON.stringify({ ...window.sessionStorage });
    expect(stored).toContain('[telefon gizlendi]');
    expect(stored).toContain('[e-posta gizlendi]');
    expect(stored).not.toContain('765 43 21');
    expect(stored).not.toContain('ali.veli@ornek-posta.com');
  });
});

describe('T4 — ileri sarma yazıyla ve sesle aynı', () => {
  const SENTENCE = 'birinci adres, evet, aras kargo, kapıda nakit';

  function expectFinished(container: HTMLElement) {
    expect(review(container)).toContain('Teslimat adresiEv (Kadıköy / İstanbul)');
    expect(review(container)).toContain('Telefon0532 *** ** 47');
    expect(review(container)).toContain('KargoAras Kargo');
    expect(review(container)).toContain('ÖdemeKapıda ödeme · Nakit');
    expect(buttons(container, 'Siparişi tamamla')).toHaveLength(1);
  }

  it('yazıyla: telefon ve kargo atlanmadan işlenir, son adıma gelinir', async () => {
    member();
    devCart([{ productId: '780', variantId: null, quantity: 1 }]);
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'siparişi tamamla');
    await send(container, SENTENCE);
    await flush(10);
    expectFinished(container);
    expect(chats.map((chat) => chat.body.message)).toEqual(['siparişi tamamla']);
  });

  it('sesle: aynı sonuç', async () => {
    member();
    devCart([{ productId: '780', variantId: null, quantity: 1 }]);
    const speech = installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await click(container.querySelector<HTMLButtonElement>('button[aria-label="Sesli konuş"]')!);
    await say('siparişi tamamla');
    await vi.waitFor(() => expect(speech.speaking()).toContain('Devam edelim mi?'));
    speech.finishSpeaking();
    await flush();

    await say(SENTENCE);
    await flush(10);
    await vi.waitFor(() => expect(review(container)).toContain('ÖdemeKapıda ödeme · Nakit'));
    expectFinished(container);
    expect(chats.map((chat) => chat.body.message)).toEqual(['siparişi tamamla']);
  });

  it('iki ödeme yöntemi geçen saklı söz ("havale ya da kapıda") ödemeyi seçmez; liste sorulur', async () => {
    member();
    devCart([{ productId: '780', variantId: null, quantity: 1 }]);
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await send(container, 'siparişi tamamla');
    await send(container, 'birinci adres, evet, aras kargo, havale ya da kapıda');
    await flush(10);
    expect(container.textContent).toContain('Ödeme yöntemini seç:');
    expect(review(container)).toBe('');
  });
});
