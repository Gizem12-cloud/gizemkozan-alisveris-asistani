import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import { ORDER_PAGE_TEXT } from '../../src/widget/flows/useFlows';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, click, flush, json, render, type, type Rendered } from './support/dom';
import { FakeRecognition, installBrowserSpeech } from './support/voice';

// Yazılı / sesli komutla ürün işlemleri ve widget butonlarının karşılıkları (2026-11-23 gece), geliştirme platformunda
// (sahte uçlar) ve sahte backend'le: sipariş kartının adımları yazıyla (ve ileri sarma), Vazgeç sorusu, seçenekli soru
// butonları, kart seçiminin odak olarak gitmesi, sepete eklemenin sonucu, sepet satırı komutları, favoriler, hoparlör ve
// hiç tıklamadan sesli akış. Widget'ın kendi komutları backend'e gitmez.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };

const variant = (id: string, color: string, size: string) => ({
  id,
  options: [{ name: 'Renk', value: color }, { name: 'Beden', value: size }],
  in_stock: true,
  price: 1099.9,
});
const KLASIK = {
  id: 11, name: 'Rota Erkek Kumaş Klasik Pantolon', brand: 'Rota', color: null, price: 1099.9, stock: 1, external_id: 'RT-0011',
  variants: [variant('RT-0011-SYH-M', 'Siyah', 'M'), variant('RT-0011-GRI-M', 'Gri', 'M'), variant('RT-0011-SYH-L', 'Siyah', 'L')],
};
const JOGGER = { id: 12, name: 'Rota Erkek Jogger Pantolon', brand: 'Rota', color: 'Gri', price: 749.9, stock: 1, external_id: 'RT-0012', variants: [] };

let rendered: Rendered | null = null;
let chats: { message: string; context?: Record<string, unknown> }[] = [];

function reply(message: string): Record<string, unknown> {
  const m = message.toLocaleLowerCase('tr-TR');
  if (m === 'pantolon arıyorum') {
    return { reply: 'Hangisine bakıyorsun: Kadın / Erkek?', question: { text: 'Hangisine bakıyorsun: Kadın / Erkek?', options: [{ label: 'Kadın' }, { label: 'Erkek' }] } };
  }
  if (m === 'erkek') return { reply: 'Kriterlerine uygun stoktaki ürünleri buldum.', products: [KLASIK, JOGGER] };
  if (m === 'en pahalısı') return { reply: 'Gösterdiğim ürünlerin en pahalısı: Rota Erkek Kumaş Klasik Pantolon (1.099,90 TL).', products: [KLASIK] };
  if (m === 'siyah m ekle') {
    return {
      reply: 'Rota Erkek Kumaş Klasik Pantolon (Siyah, M) ×1 sepetine ekleniyor.',
      products: [KLASIK],
      actions: [{ type: 'cart_add', product_id: 11, variant_id: 'RT-0011-SYH-M', quantity: 1 }],
    };
  }
  if (m === 'sepeti göster') return { reply: 'Sepetin:', actions: [{ type: 'get_cart' }] };
  if (m === 'siparişi tamamla') return { reply: 'Siparişini birlikte hazırlayalım.', actions: [{ type: 'start_checkout' }] };
  return { reply: 'Tamam.' };
}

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
      if (String(url).endsWith('/api/widget/history')) return json({ conversations: [] });
      if (String(url).endsWith('/api/widget/chat')) {
        const body = JSON.parse(String(init?.body)) as { message: string; context?: Record<string, unknown> };
        chats.push({ message: body.message, context: body.context });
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
const devCart = (items: { productId: string; variantId: string | null; quantity: number }[]) =>
  window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify(items));

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
}

const review = (container: HTMLElement) => container.querySelector('.tc-review')?.textContent ?? '';

describe('sipariş kartı yazılı komutlarla', () => {
  it('devam → birinci adres → evet → aras → kapıda nakit → geri → havale → siparişi tamamla; komutlar backend’e gitmez', async () => {
    member();
    devCart([{ productId: 'RT-0011', variantId: 'RT-0011-SYH-M', quantity: 1 }]);
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'siparişi tamamla');
    await send(container, 'devam et');
    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');
    await send(container, 'birinci adres');
    expect(container.textContent).toContain('„Ev” adresi seçildi.');
    await send(container, 'evet');
    expect(container.textContent).toContain('Kargo seçeneğini seç:');
    await send(container, 'aras kargo olsun');
    await send(container, 'kapıda nakit');
    expect(review(container)).toContain('ÖdemeKapıda ödeme · Nakit');

    await send(container, 'geri');
    expect(container.textContent).toContain('Ödeme yöntemini seç:');
    await send(container, 'havale');
    expect(review(container)).toContain('ÖdemeHavale / EFT');

    await send(container, 'siparişi tamamla');
    expect(navigation.go).toHaveBeenCalledWith('#siparis');
    expect(container.textContent).toContain(ORDER_PAGE_TEXT);
    expect(chats.map((c) => c.message)).toEqual(['siparişi tamamla']);
  });

  // 2026-11-24 (madde 19): telefon ve kargo atlanmaz. Cümlede cevabı yoksa sorulur; "kapıda nakit" saklanır ve kargo
  // seçilince ödeme adımında uygulanır (eskiden telefon kendiliğinden onaylanıp varsayılan kargo seçiliyordu).
  it('ileri sarma: telefon ve kargo sorulur; telefon adımındaki "kapıda nakit" saklanır, kargodan sonra uygulanır', async () => {
    member();
    devCart([{ productId: 'RT-0011', variantId: null, quantity: 1 }]);
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'siparişi tamamla');
    await send(container, 'birinci adres');
    await flush();
    expect(container.textContent).toContain('Siparişte 0532 *** ** 47 numarası kullanılsın mı?');

    await send(container, 'kapıda nakit');
    await flush();
    expect(container.textContent).toContain('Önce telefon: Siparişte sonu 47 olan numaran kullanılsın mı?');
    expect(container.textContent).toContain('Siparişte 0532 *** ** 47 numarası kullanılsın mı?');

    await send(container, 'evet');
    await flush();
    // İki kargo var: sorulur.
    expect(container.textContent).toContain('Kargo seçeneğini seç:');
    await send(container, 'aras kargo');
    await flush();
    expect(review(container)).toContain('Teslimat adresiEv (Kadıköy / İstanbul)');
    expect(review(container)).toContain('KargoAras Kargo');
    expect(review(container)).toContain('ÖdemeKapıda ödeme · Nakit');
    expect(chats.map((c) => c.message)).toEqual(['siparişi tamamla']);
  });

  it('ileri sarma: aynı cümlede cevaplanan sorular atlanır ("birinci adres, evet, aras kargo, kapıda kredi kartı")', async () => {
    member();
    devCart([{ productId: 'RT-0011', variantId: null, quantity: 1 }]);
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'siparişi tamamla');
    await send(container, 'birinci adres, evet, aras kargo, kapıda kredi kartı');
    await flush();
    await flush();
    expect(review(container)).toContain('Teslimat adresiEv (Kadıköy / İstanbul)');
    expect(review(container)).toContain('Telefon0532 *** ** 47');
    expect(review(container)).toContain('KargoAras Kargo');
    expect(review(container)).toContain('ÖdemeKapıda ödeme · Kredi kartı (kapıda)');
  });

  it('ileri sarma: telefonu cevaplanmayan cümlede kargo sözü de saklanır ("ev adresi yurtiçi kargo havale")', async () => {
    member();
    devCart([{ productId: 'RT-0011', variantId: null, quantity: 1 }]);
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'siparişi tamamla');
    await send(container, 'ev adresi yurtiçi kargo havale');
    await flush();
    expect(container.textContent).toContain('Siparişte 0532 *** ** 47 numarası kullanılsın mı?');
    await send(container, 'evet');
    await flush();
    await flush();
    expect(review(container)).toContain('KargoYurtiçi Kargo');
    expect(review(container)).toContain('ÖdemeHavale / EFT');
  });

  it('"vazgeç" önce sorar; "hayır" devam ettirir; "vazgeç" + "evet" bırakır', async () => {
    member();
    devCart([{ productId: 'RT-0011', variantId: null, quantity: 1 }]);
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'siparişi tamamla');
    await send(container, 'vazgeç');
    expect(container.textContent).toContain('Sipariş hazırlığını bırakmak istediğine emin misin?');
    await send(container, 'hayır');
    expect(container.textContent).toContain('Devam ediyoruz.');
    expect(buttons(container, 'Devam et')).toHaveLength(1);

    await send(container, 'vazgeç');
    await send(container, 'evet');
    expect(container.textContent).toContain('sipariş hazırlığını bıraktım');
    expect(buttons(container, 'Devam et')).toHaveLength(0);
    expect(chats.map((c) => c.message)).toEqual(['siparişi tamamla']);
  });
});

describe('sohbet', () => {
  it('seçenekli soru butonları: basınca seçenek mesaj olarak gider, butonlar kalkar; yazmak da çalışır', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'pantolon arıyorum');
    const options = container.querySelector('.tc-question-options');
    expect([...options!.querySelectorAll('button')].map((b) => b.textContent)).toEqual(['Kadın', 'Erkek']);

    await click(button(container, 'Erkek'));
    expect(chats.map((c) => c.message)).toEqual(['pantolon arıyorum', 'Erkek']);
    expect(container.querySelector('.tc-question-options')).toBeNull();
    expect(container.textContent).toContain('Rota Erkek Jogger Pantolon');
  });

  it('kartta seçim yapılan ürün sonraki mesajda odak olarak gider; yeni kartlar gelince silinir', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await send(container, 'erkek');

    await click(button(container, 'Siyah'));
    await send(container, 'M ekle');
    expect(chats[1].context?.focus).toEqual({ product_id: 11, options: { Renk: 'Siyah' } });

    await send(container, 'erkek');
    await send(container, 'M ekle');
    expect(chats[3].context?.focus).toBeUndefined();
  });

  it('sepete doğrudan eklemede ürün ve seçenekler, ardından mağazanın güncel sepeti', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'siyah M ekle');
    await flush();
    expect(container.textContent).toContain('Sepete eklendi: Rota Erkek Kumaş Klasik Pantolon (Siyah, M) ×1');
    expect(container.textContent).toContain('Sepetinde 1 ürün var.');

    // "geri al": son ekleme geri alınır (backend'e gitmez).
    await send(container, 'geri al');
    expect(container.textContent).toContain('Son ekleme geri alındı.');
    expect(JSON.parse(window.sessionStorage.getItem('tsoftchat:devcart') ?? '[]')).toEqual([]);
    expect(chats.map((c) => c.message)).toEqual(['siyah M ekle']);
  });

  it('sepet satırı: "adedini 3 yap", "sepetten çıkar" (tek satırda ad gerekmez); birden çok satırda sorar', async () => {
    devCart([{ productId: 'RT-0011', variantId: 'RT-0011-SYH-M', quantity: 1 }]);
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await send(container, 'sepeti göster');

    await send(container, 'adedini 3 yap');
    expect(container.textContent).toContain('RT-0011 (RT-0011-SYH-M) adedi 3 oldu. Sepetinde 1 ürün var (toplam 3 adet).');

    await send(container, 'sepetten çıkar');
    expect(container.textContent).toContain('Sepetten çıkarıldı: RT-0011 (RT-0011-SYH-M). Sepetin boş.');

    devCart([{ productId: 'A1', variantId: null, quantity: 1 }, { productId: 'B2', variantId: null, quantity: 1 }]);
    await send(container, 'sepetten çıkar');
    expect(container.textContent).toContain('Hangisini? 1) A1 2) B2');
    await send(container, 'ikincisini sepetten çıkar');
    expect(JSON.parse(window.sessionStorage.getItem('tsoftchat:devcart') ?? '[]')).toEqual([{ productId: 'A1', variantId: null, quantity: 1 }]);
    expect(chats.map((c) => c.message)).toEqual(['sepeti göster']);
  });

  it('"geçmişi göster" geçmiş panelini açar', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'geçmişi göster');
    expect(container.querySelector('button[aria-pressed="true"]')?.textContent).toBe('Geçmiş');
    expect(chats).toEqual([]);
  });
});

describe('favoriler', () => {
  it('misafir kalbe basınca giriş kartı; komutla da', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await send(container, 'en pahalısı');

    await click(container.querySelector<HTMLButtonElement>('button[aria-label="Favorilere ekle"]')!);
    expect(container.textContent).toContain('Favorilere eklemek için giriş yapmalısın.');
    expect(container.querySelector<HTMLInputElement>('.tc-input input')!.disabled).toBe(true);
  });

  it('üye: kalp ekler / çıkarır; "bunu favorilere ekle", "favorilerimi göster", "favorilerden çıkar"', async () => {
    member();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await send(container, 'erkek');

    const heart = () => container.querySelector<HTMLButtonElement>('.tc-card button.tc-fav')!;
    await click(heart());
    expect(heart().getAttribute('aria-pressed')).toBe('true');
    await click(heart());
    expect(heart().getAttribute('aria-pressed')).toBe('false');

    await send(container, 'ikincisini favorilere ekle');
    expect(container.textContent).toContain('Rota Erkek Jogger Pantolon favorilerine eklendi.');

    await send(container, 'en pahalısı');
    await send(container, 'bunu favorilere ekle');
    expect(container.textContent).toContain('Rota Erkek Kumaş Klasik Pantolon favorilerine eklendi.');

    await send(container, 'favorilerimi göster');
    const list = container.querySelector('.tc-favorites')!.textContent;
    expect(list).toContain('Favorilerinde 2 ürün var.');
    // Geliştirme favorisinde ad yok: sohbette gösterilen karttan.
    expect(list).toContain('Ürün RT-0012');

    await send(container, 'bunu favorilerden çıkar');
    expect(container.textContent).toContain('Rota Erkek Kumaş Klasik Pantolon favorilerinden çıkarıldı.');
    expect(chats.map((c) => c.message)).toEqual(['erkek', 'en pahalısı']);
  });
});

describe('sesli yanıt ve hiç tıklamadan sesli akış', () => {
  async function say(text: string) {
    await act(async () => {
      FakeRecognition.last().hear(text, true);
      FakeRecognition.last().end();
    });
    await flush();
  }

  it('hoparlör: varsayılan açık; kapatınca tercih saklanır; bas-konuşla gönderilen cevap okunur, yazılan okunmaz', async () => {
    const speech = installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    const speaker = () => container.querySelector<HTMLButtonElement>('.tc-header button[aria-label^="Sesli yanıt"]')!;
    expect(speaker().getAttribute('aria-pressed')).toBe('true');

    // Yazılan: okunmaz.
    await send(container, 'en pahalısı');
    expect(speech.synth.speak).not.toHaveBeenCalled();

    // Bas-konuş: kutuya yazılır, Gönder'e basınca cevap okunur.
    await click(container.querySelector<HTMLButtonElement>('button[aria-label="Sesle yaz"]')!);
    await say('erkek');
    await click(button(container, 'Gönder'));
    await vi.waitFor(() => expect(speech.speaking()).toContain('2 ürün buldum.'));

    // Hoparlörü kapatmak okumayı hemen keser ve tercih saklanır.
    await click(speaker());
    expect(speech.speaking()).toBe('');
    expect(window.localStorage.getItem('tsoftchat:voice-reply')).toBe('0');
    expect(speaker().getAttribute('aria-pressed')).toBe('false');
  });

  it('bot konuşurken Esc ya da "Sustur" okumayı hemen keser, dinlemeye döner', async () => {
    const speech = installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await click(container.querySelector<HTMLButtonElement>('button[aria-label="Sesli konuş"]')!);
    const bar = () => container.querySelector('.tc-voice-bar')?.textContent ?? '';

    await say('erkek');
    await vi.waitFor(() => expect(bar()).toContain('Konuşuyorum...'));
    await act(async () => {
      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    });
    expect(speech.speaking()).toBe('');
    expect(bar()).toContain('Dinliyorum...');

    await say('en pahalısı');
    await vi.waitFor(() => expect(bar()).toContain('Konuşuyorum...'));
    await click(button(container, 'Sustur'));
    expect(speech.speaking()).toBe('');
    expect(bar()).toContain('Dinliyorum...');
  });

  it('pantolon arıyorum → erkek → en pahalısı → siyah M ekle → sepeti göster → siparişi tamamla → birinci adres → kapıda nakit → evet → aras → siparişi tamamla', async () => {
    member();
    const speech = installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await click(container.querySelector<HTMLButtonElement>('button[aria-label="Sesli konuş"]')!);

    // Her cevap okunur, okuma bitince bot yine dinler (kullanıcı sözü bitince konuşur).
    async function turn(text: string, heard: string) {
      await say(text);
      await vi.waitFor(() => expect(speech.speaking()).toContain(heard));
      speech.finishSpeaking();
      await flush();
    }

    await turn('pantolon arıyorum', 'Hangisine bakıyorsun');
    await turn('erkek', '2 ürün buldum');
    await turn('en pahalısı', '1 ürün buldum: Rota Erkek Kumaş Klasik Pantolon, 1099 lira 90 kuruş.');
    await turn('siyah M ekle', 'Sepete eklendi: Rota Erkek Kumaş Klasik Pantolon (Siyah, M) ×1. Sepetinde 1 ürün var.');
    await turn('sepeti göster', 'Sepetinde 1 ürün var.');
    await turn('siparişi tamamla', 'Devam edelim mi?');
    await turn('birinci adres', 'Siparişte sonu 47 olan numaran kullanılsın mı?');
    // Telefon atlanmaz (madde 19): ödeme sözü saklanır, önce telefon sorulur; kargo birden fazla → sorulur.
    await turn('kapıda nakit', 'Önce telefon. Siparişte sonu 47 olan numaran kullanılsın mı?');
    await turn('evet', 'Kargo seçenekleri: 1) Aras Kargo');
    await turn('aras', 'Özet: adres Ev, kargo Aras Kargo, ödeme Kapıda ödeme Nakit.');
    await say('siparişi tamamla');
    await vi.waitFor(() => expect(navigation.go).toHaveBeenCalledWith('#siparis'));

    expect(container.textContent).toContain(ORDER_PAGE_TEXT);
    // Backend'e sadece ürün / sepet / sipariş başlatma cümleleri gitti; kart adımları gitmedi.
    expect(chats.map((c) => c.message)).toEqual(['pantolon arıyorum', 'erkek', 'en pahalısı', 'siyah M ekle', 'sepeti göster', 'siparişi tamamla']);
  });
});
