import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import { ORDER_PAGE_TEXT } from '../../src/widget/flows/useFlows';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, click, flush, json, render, type, type Rendered } from './support/dom';
import { FakeRecognition, installBrowserSpeech } from './support/voice';

// Sohbet içi son onay (2026-11-24, madde 16): bayrak arkasında (backend WIDGET_IN_CHAT_ORDER, varsayılan KAPALI), sadece
// havale / EFT ve kapıda ödemede. Son adımda özet + sözleşme metinleri + işaretsiz kutu + "Siparişi onayla (ödeme
// yükümlülüğü doğar)"; onay sadece elle (yazılı / sesli komut onay vermez); çift tıklamada tek sipariş; hata olursa ödeme
// sayfası. Geliştirme adaptörüyle uçtan uca (hiçbir mağazaya istek yok; sipariş sahte, geliştirme sepeti boşalır).

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };
const CONFIRM = 'Siparişi onayla (ödeme yükümlülüğü doğar)';

let rendered: Rendered | null = null;
let chats: string[] = [];
let flag: boolean | undefined = true;

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
  window.history.replaceState(null, '', '/');
  chats = [];
  flag = true;
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      const features = flag === undefined ? {} : { features: { in_chat_order: flag } };
      if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [], ...features });
      if (String(url).endsWith('/api/widget/history')) return json({ conversations: [] });
      if (String(url).endsWith('/api/widget/chat')) {
        const body = JSON.parse(String(init?.body)) as { message: string };
        chats.push(body.message);
        const start = body.message === 'siparişi tamamla';
        return json({
          conversation_id: 1,
          products: [],
          platform: 'json',
          reply: start ? 'Siparişini birlikte hazırlayalım.' : 'Tamam.',
          actions: start ? [{ type: 'start_checkout' }] : [],
          ...features,
        });
      }
      throw new Error(`Beklenmeyen istek: ${url}`);
    }),
  );
  window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
  window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: 'RT-0011', variantId: 'Siyah M', quantity: 2 }]));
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
  await flush();
}

// Sipariş kartının son adımına: adres → telefon → kargo → ödeme (yazıyla).
async function toFinish(container: HTMLElement, payment: string) {
  await send(container, 'siparişi tamamla');
  await send(container, 'devam et');
  await send(container, 'birinci adres');
  await send(container, 'evet');
  await send(container, 'aras kargo');
  await send(container, payment);
  await flush();
}

const checkbox = (container: HTMLElement) => container.querySelector<HTMLInputElement>('.tc-agreement-check input')!;
const devCart = () => window.sessionStorage.getItem('tsoftchat:devcart');

describe('sohbet içi son onay (bayrak açık)', () => {
  it('kapıda nakit: özet, sözleşme metinleri, işaretsiz kutu; kutu işaretlenince onay; çift tıklamada tek sipariş', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await toFinish(container, 'kapıda nakit');

    const review = container.querySelector('.tc-review')!.textContent;
    expect(review).toContain('Teslimat adresiEv (Kadıköy / İstanbul)');
    expect(review).toContain('KargoAras Kargo');
    expect(review).toContain('ÖdemeKapıda ödeme · Nakit');
    expect(container.querySelector('[aria-label="Siparişindeki ürünler"]')!.textContent).toContain('Ürün RT-0011 · Siyah M × 2');
    expect(container.textContent).toContain('Genel toplam (sahte)');
    // Sözleşmelerin tam metni kartta.
    expect([...container.querySelectorAll('.tc-agreement-title')].map((e) => e.textContent)).toEqual(['Ön Bilgilendirme Formu', 'Mesafeli Satış Sözleşmesi']);
    expect(container.textContent).toContain('Madde 3 — Ödeme: seçilen ödeme yöntemiyle.');
    expect(container.textContent).toContain("Ön Bilgilendirme Formu'nu ve Mesafeli Satış Sözleşmesi'ni okudum ve onaylıyorum.");

    // Kutu işaretsiz başlar; buton kapalı.
    expect(checkbox(container).checked).toBe(false);
    expect(button(container, CONFIRM).disabled).toBe(true);

    await click(checkbox(container));
    expect(button(container, CONFIRM).disabled).toBe(false);
    const confirm = button(container, CONFIRM);
    await act(async () => {
      confirm.click();
      confirm.click();
    });
    await flush();

    const done = [...container.querySelectorAll('.tc-message-assistant')].filter((e) => e.textContent?.startsWith('Siparişin alındı'));
    expect(done).toHaveLength(1);
    expect(done[0].textContent).toMatch(/^Siparişin alındı, teşekkürler! Sipariş numaran: DEV-\d{6}\./);
    expect(container.querySelector<HTMLAnchorElement>('a[href="#siparislerim"]')!.textContent).toBe('Siparişlerim');
    // Kart kapandı, sepet boşaldı (sahte sipariş), ödeme sayfasına gidilmedi; ikinci tıklama ikinci sipariş açmadı.
    expect(container.querySelector('.tc-agreements')).toBeNull();
    expect(devCart()).toBeNull();
    expect(navigation.go).not.toHaveBeenCalled();
    // Kart adımları backend'e gitmez.
    expect(chats).toEqual(['siparişi tamamla']);

    // Sayfa değişse de kart bir daha açılmaz, sonuç mesajı kalır.
    const stored = JSON.parse(window.sessionStorage.getItem('tsoftchat:session')!) as { messages: { content: string; link?: unknown }[]; inChatOrder: boolean };
    expect(stored.inChatOrder).toBe(true);
    expect(stored.messages.at(-1)).toMatchObject({ link: { label: 'Siparişlerim', url: '#siparislerim' } });
  });

  it('yazılı ya da sesli "siparişi onayla" son onayı VERMEZ: kutu ve buton elle', async () => {
    const speech = installBrowserSpeech();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await toFinish(container, 'havale');
    expect(container.querySelector('.tc-review')!.textContent).toContain('ÖdemeHavale / EFT');
    expect(container.querySelector('.tc-agreements')).not.toBeNull();

    await send(container, 'siparişi onayla');
    expect(container.textContent).toContain('Son onayı sesle ya da yazıyla veremezsin');
    expect(checkbox(container).checked).toBe(false);

    await click(container.querySelector<HTMLButtonElement>('button[aria-label="Sesli konuş"]')!);
    for (const words of ['siparişi tamamla', 'evet', 'devam']) {
      await act(async () => {
        FakeRecognition.last().hear(words, true);
        FakeRecognition.last().end();
      });
      await flush();
    }
    await vi.waitFor(() => expect(speech.speaking()).toContain('Son onayı sesle ya da yazıyla veremezsin'));
    // Sipariş oluşmadı: sepet duruyor, kart açık, sonuç mesajı yok.
    expect(devCart()).not.toBeNull();
    expect(container.querySelector('.tc-agreements')).not.toBeNull();
    expect(container.textContent).not.toContain('Siparişin alındı');
    expect(navigation.go).not.toHaveBeenCalled();
  });

  it('"ödeme sayfasına geç" ve "Ödeme sayfasında tamamla": sipariş oluşturulmaz, ödeme sayfası açılır', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await toFinish(container, 'kapıda nakit');

    await click(button(container, 'Ödeme sayfasında tamamla'));
    expect(navigation.go).toHaveBeenCalledWith('#siparis');
    expect(container.textContent).toContain(ORDER_PAGE_TEXT);
    expect(devCart()).not.toBeNull();
  });

  it('kredi kartı (online) sohbette onaylanmaz: sözleşme / kutu yok, son adım ödeme sayfası', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await send(container, 'siparişi tamamla');
    await send(container, 'devam et');
    await send(container, 'birinci adres');
    await send(container, 'evet');
    await send(container, 'aras kargo');
    await send(container, 'kredi kartı');

    expect(container.querySelector('.tc-review')!.textContent).toContain('ÖdemeKredi kartı');
    expect(container.querySelector('.tc-agreements')).toBeNull();
    expect(buttons(container, CONFIRM)).toHaveLength(0);
    await click(button(container, 'Siparişi tamamla'));
    expect(navigation.go).toHaveBeenCalledWith('#siparis');
    expect(devCart()).not.toBeNull();
  });

  it('sipariş sohbette tamamlanamazsa (hata) ödeme sayfasına yönlendirilir, mesajla', async () => {
    window.history.replaceState(null, '', '/?siparis=hata');
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await toFinish(container, 'kapıda nakit');

    await click(checkbox(container));
    await click(button(container, CONFIRM));
    await flush();

    expect(navigation.go).toHaveBeenCalledWith('#siparis');
    expect(container.textContent).toContain('Sipariş burada tamamlanamadı; ödeme sayfasında devam edebilirsin.');
    expect(container.textContent).not.toContain('Siparişin alındı');
    expect(devCart()).not.toBeNull();
  });
});

describe('sohbet içi son onay (bayrak kapalı — varsayılan)', () => {
  for (const [name, value] of [['kapalı', false], ['cevapta yok', undefined]] as const) {
    it(`bayrak ${name}: son adım her zaman mağazanın ödeme sayfası; sözleşme / onay kutusu yok`, async () => {
      flag = value;
      rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
      const { container } = rendered;
      await toFinish(container, 'kapıda nakit');

      expect(container.querySelector('.tc-review')!.textContent).toContain('ÖdemeKapıda ödeme · Nakit');
      expect(container.querySelector('.tc-agreements')).toBeNull();
      expect(buttons(container, CONFIRM)).toHaveLength(0);
      expect(container.textContent).toContain('Son onay, sözleşmeler ve ödeme mağazanın güvenli ödeme sayfasında yapılır.');

      await click(button(container, 'Siparişi tamamla'));
      expect(navigation.go).toHaveBeenCalledWith('#siparis');
      expect(devCart()).not.toBeNull();
    });
  }
});
