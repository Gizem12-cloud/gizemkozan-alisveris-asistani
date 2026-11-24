import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, click, flush, json, render, type, type Rendered } from './support/dom';

// Demo mağaza kontrolünden kalanlar (2026-11-24), geliştirme platformunda:
//   12 — "Sepete eklendi" satırında "Sepetimi göster" → sepet listesi sohbette (mağazadan taze).
//   14 — liste artık canlı değilken balonda kısa özet ("Sepetin: 1 ürün"); ödeme sayfasında sipariş kartı açılmaz.
//   15 — "merhaba / selam / iyi akşamlar": kısa sıcak karşılık (üyeyse adıyla); açık sipariş varsa "Siparişe devam
//        edelim mi?"; açılış mesajı da aynı tonda.
//   18 — "adreslerim": üyeye adres listesi (Düzenle ile), misafire giriş kartı.
// Widget'ın kendi işi olan bu cümleler backend'e gitmez.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };

let rendered: Rendered | null = null;
let chats: string[] = [];

function reply(message: string): Record<string, unknown> {
  if (message === 'siparişi tamamla') return { reply: 'Siparişini birlikte hazırlayalım.', actions: [{ type: 'start_checkout' }] };
  if (message === 'sepeti göster') return { reply: 'Sepetin:', actions: [{ type: 'get_cart' }] };
  if (message === 'ekle') return { reply: 'Ekleniyor.', products: [CARD], actions: [{ type: 'cart_add', product_id: 11, variant_id: null, quantity: 1 }] };
  return { reply: 'Hangi ürüne bakıyorsun?' };
}
const CARD = { id: 11, name: 'Kaban Mont', brand: 'Rota', color: null, price: 100, stock: 1, external_id: 'RT-0011', variants: [] };

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
  window.history.replaceState(null, '', '/');
  chats = [];
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [] });
      if (String(url).endsWith('/api/widget/history')) return json({ conversations: [] });
      if (String(url).endsWith('/api/widget/chat')) {
        const body = JSON.parse(String(init?.body)) as { message: string };
        chats.push(body.message);
        return json({ conversation_id: 1, products: [], actions: [], platform: 'json', ...reply(body.message) });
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
const devCart = () => window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: 'RT-0011', variantId: null, quantity: 1 }]));
const assistantTexts = (container: HTMLElement) => [...container.querySelectorAll('.tc-message-assistant')].map((e) => e.textContent ?? '');

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
  await flush();
}

describe('selamlaşma ve açılış', () => {
  it('misafir: açılış "Merhaba! Bugün ne bakıyorsun?"; "merhaba" kısa sıcak karşılık; backend’e gitmez', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    expect(assistantTexts(container)[0]).toBe('Merhaba! Bugün ne bakıyorsun?');

    await send(container, 'merhaba');
    expect(assistantTexts(container).at(-1)).toBe('Merhaba! Bugün ne bakıyorsun?');
    expect(chats).toEqual([]);
  });

  it('üye: adıyla ("İyi akşamlar Deneme!"); açık sipariş varsa ardından "Siparişe devam edelim mi?" ve "evet" ile devam', async () => {
    member();
    devCart();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    expect(assistantTexts(container)[0]).toBe('Merhaba Deneme! Bugün ne bakıyorsun?');

    await send(container, 'iyi akşamlar');
    expect(assistantTexts(container).at(-1)).toBe('İyi akşamlar Deneme! Bugün ne bakıyorsun?');

    await send(container, 'siparişi tamamla');
    expect(container.querySelector('.tc-summary-lines')).not.toBeNull();
    await send(container, 'selam');
    const texts = assistantTexts(container);
    expect(texts.at(-2)).toBe('Selam Deneme! Bugün ne bakıyorsun?');
    expect(texts.at(-1)).toContain('Siparişe devam edelim mi?');
    expect(container.querySelector('.tc-summary-lines')).toBeNull();

    await send(container, 'evet');
    expect(container.querySelector('.tc-summary-lines')).not.toBeNull();
    expect(chats).toEqual(['siparişi tamamla']);
  });
});

describe('adreslerim', () => {
  it('misafir: giriş kartı', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await send(container, 'adreslerim');

    expect(container.textContent).toContain('Adreslerini görmek için giriş yapmalısın.');
    expect(container.querySelector('.tc-form input[type="password"]')).not.toBeNull();
    expect(chats).toEqual([]);
  });

  it('üye: kayıtlı adresler (Düzenle ile); Düzenle formu mağazadaki değerlerle açar; Kapat', async () => {
    member();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await send(container, 'adreslerimi göster');

    expect(container.textContent).toContain('Kayıtlı adreslerin:');
    const rows = [...container.querySelectorAll('.tc-choice-static')].map((e) => e.textContent);
    expect(rows).toEqual(['EvKadıköy / İstanbulDeneme KullanıcıModa Caddesi No 5 Daire 2', 'İşÇankaya / AnkaraDeneme KullanıcıAtatürk Bulvarı No 100 Kat 4']);
    expect(buttons(container, 'Düzenle')).toHaveLength(2);

    await click(buttons(container, 'Düzenle')[0]);
    await flush();
    const title = container.querySelector<HTMLInputElement>('.tc-form input[name="title"], .tc-form input')!;
    expect(title.value).toBe('Ev');
    // Form açıkken sohbet kutusu kapalı.
    expect(container.querySelector<HTMLInputElement>('.tc-input input')!.disabled).toBe(true);
    await click(button(container, 'Vazgeç'));
    await flush();

    await click(button(container, 'Kapat'));
    expect(container.querySelector('.tc-choice-static')).toBeNull();
    expect(chats).toEqual([]);
  });

  it('açık sipariş kartında "adreslerim" kartın adres adımına döner', async () => {
    member();
    devCart();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await send(container, 'siparişi tamamla');
    await send(container, 'adreslerim');

    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');
    expect(container.querySelectorAll('.tc-choice-static')).toHaveLength(0);
  });
});

describe('sepeti gösterme ve özet', () => {
  it('"Sepete eklendi" satırında "Sepetimi göster" → liste sohbette; eski liste balonunda kısa özet', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await send(container, 'ekle');
    await flush();
    expect(container.textContent).toContain('Sepete eklendi');

    await click(button(container, 'Sepetimi göster'));
    await flush();
    expect(container.querySelectorAll('.tc-cart-list')).toHaveLength(1);
    expect(container.querySelector('.tc-cart-list')!.textContent).toContain('RT-0011');

    // Yeni bir sepet cevabı gelince eski liste kapanır, balonunda boş "Sepetin:" yerine kısa özet kalır.
    await send(container, 'sepeti göster');
    await flush();
    const texts = assistantTexts(container);
    expect(texts.filter((text) => text === 'Sepetin: 1 ürün')).toHaveLength(1);
    expect(texts.at(-1)).toBe('Sepetin:');
    expect(container.querySelectorAll('.tc-cart-list')).toHaveLength(1);
    // Buton backend'e gitmedi.
    expect(chats).toEqual(['ekle', 'sepeti göster']);
  });

  it('ödeme sayfasındayken "siparişi tamamla" kart açmaz; "sepeti göster" listeyi gösterir, akış açılıp kapanmaz', async () => {
    member();
    devCart();
    window.history.replaceState(null, '', '/#siparis');
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'siparişi tamamla');
    expect(container.textContent).toContain('Zaten ödeme sayfasındasın; siparişi buradan tamamlayabilirsin.');
    expect(container.querySelector('.tc-summary-lines')).toBeNull();

    await send(container, 'sepeti göster');
    await flush();
    expect(container.querySelector('.tc-cart-list')).not.toBeNull();
    for (const text of ['Bu adım kapandı', 'Tamam, bıraktım', 'Siparişe devam edelim mi?']) expect(container.textContent).not.toContain(text);
  });
});
