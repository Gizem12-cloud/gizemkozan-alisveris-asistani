import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';

// 2026-12-01 — demo: "siparişi tamamla" → özet → adres → telefon → (tek kargo kendiliğinden) sonrasında ödeme yöntemi
// kartta sorulmadan geçiliyordu. Kök: telefon cevabından kalan söz ödeme adımına taşınıyor ve içinde birden çok yöntem
// geçse de (botun okuduğu yöntem listesinin yankısı, "havale ya da kapıda") gevşek eşleştirmeyle tek yönteme bağlanıyordu;
// tek kargo kendiliğinden seçildiği için bu, telefon cevabının hemen ardından oluyordu. Kural: ödeme adımı her akışta
// sorulur; yalnız müşteri BU akışta tek bir yöntemi açıkça söylediyse atlanır. Önceki akışlardan / oturumlardan kalan
// seçimler adım atlatmaz. Gerçek T-Soft adaptörü, sahte mağaza uçları (istek mağazaya gitmez), bayrak açık ve kapalı.

const g = globalThis as unknown as Record<string, unknown>;
const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };

let rendered: Rendered | null = null;
let paymentCalls: string[] = [];

const ok = (body: unknown) => new Response(JSON.stringify(body), { status: 200 });

function stubStore(inChatOrder: boolean, selectedPayment = '-1') {
  paymentCalls = [];
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: string, init?: RequestInit) => {
      const url = String(input);
      if (url.endsWith('/api/widget/recommendations')) return json({ platform: 'tsoft', products: [], features: { in_chat_order: inChatOrder } });
      if (url.endsWith('/api/widget/chat')) {
        const { message } = JSON.parse(String(init?.body)) as { message: string };
        const start = message === 'siparişi tamamla';
        return json({
          conversation_id: 1,
          reply: start ? 'Siparişini birlikte hazırlayalım.' : 'Tamam.',
          products: [],
          actions: start ? [{ type: 'start_checkout' }] : [],
          platform: 'tsoft',
          features: { in_chat_order: inChatOrder },
        });
      }
      if (url.includes('cart/load')) {
        return ok({ PRODUCTS: [{ ID: '1', TITLE: 'Kaban Mont', VARIANT_NAME: 'Siyah M', COUNT: 1, PRICE_TOTAL: 799 }], PRICE_GENERAL: 799, PRICE_CART: 799, IS_CARGO_FREE: 1, DISPLAY_CARGO: 1, MIN_ORDER_PRICE: 0 });
      }
      if (url.includes('address/get-list')) {
        return ok({ ADDRESSES: [{ ID: '11', TITLE: 'Ev', NAME: 'Deneme', SURNAME: 'Kullanıcı', ADDRESS: 'Moda Caddesi 5', CITY: 'İstanbul', TOWN: 'Kadıköy', MOBILE_PHONE: '5321234547', STATUSDELIVERY: '1' }] });
      }
      if (url.includes('set-address')) return ok({ status: true });
      // Demo mağaza gibi tek kargo: kendiliğinden seçilir.
      if (url.includes('get-cargo-companies')) return ok({ CARGO_COMPANY_LIST: [{ ID: '4', NAME: 'Aras Kargo', RAWTOTAL: 0, RAWISDEFAULT: 1 }] });
      if (url.includes('get-payment-types')) {
        return ok({
          PAYMENT_LIST: [
            { ID: '-1', NAME: 'Havale / EFT' },
            { ID: '-3', NAME: 'Kapıda Ödeme', SERVICEAMOUNTRAW: 19.9, OPTIONS: [{ ID: '1', NAME: 'Nakit', DEFAULT_VALUE: '1' }, { ID: '2', NAME: 'Kredi kartı' }] },
          ],
          // Mağazanın oturumunda önceki akıştan seçili kalan yöntem: sadece işaret, seçim değil.
          SELECTED_PAYMENT_TYPE: { id: selectedPayment },
        });
      }
      if (url.includes('setPaymentTitleFromTab')) {
        paymentCalls.push(url);
        return ok({ status: 1 });
      }
      if (url.includes('get-summary')) return ok({ AMOUNTS: { TOTAL: 799 } });
      return ok({});
    }),
  );
}

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
  g.PAGE_LINK = { CART: 'sepet', ORDER: 'order' };
  g.MEMBER_INFO = { ID: '55', FIRST_NAME: 'Deneme' };
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  delete g.PAGE_LINK;
  delete g.MEMBER_INFO;
});

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
  await flush(12);
}

const card = (container: HTMLElement) => {
  const forms = [...container.querySelectorAll('.tc-form')];
  return forms.at(-1)?.textContent ?? '';
};
const choice = (container: HTMLElement, label: string) => {
  const found = [...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith(label));
  if (!found) throw new Error(`"${label}" seçeneği yok. Ekran: ${container.textContent}`);
  return found;
};

async function open(inChatOrder: boolean, selectedPayment?: string): Promise<HTMLElement> {
  stubStore(inChatOrder, selectedPayment);
  rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
  await flush(12);
  await send(rendered.container, 'siparişi tamamla');
  return rendered.container;
}

for (const inChatOrder of [false, true]) {
  describe(`ödeme adımı (WIDGET_IN_CHAT_ORDER ${inChatOrder ? 'açık' : 'kapalı'})`, () => {
    it('butonlarla: tek kargo kendiliğinden seçilir ve söylenir, ödeme yöntemi sorulur', async () => {
      const container = await open(inChatOrder);
      await click(button(container, 'Devam et'));
      await flush(8);
      await click(choice(container, 'Ev'));
      await flush(8);
      await click(button(container, 'Evet'));
      await flush(12);

      expect(card(container)).toContain('Kargo: Aras Kargo (Ücretsiz).');
      expect(card(container)).toContain('Ödeme yöntemini seç:');
      expect(paymentCalls).toEqual([]);
      expect(navigation.go).not.toHaveBeenCalled();
    });

    it('telefon cevabında birden çok yöntem geçen cümle (yöntem listesinin yankısı) yöntem seçmez; liste sorulur', async () => {
      const container = await open(inChatOrder);
      await send(container, 'devam');
      await send(container, 'ev');
      await send(container, 'evet bu numara kullanılacak Kargo Aras Kargo ücretsiz Ödeme yöntemleri 1 Havale EFT 2 Kapıda Ödeme 19,90 TL hizmet bedeli');

      expect(card(container)).toContain('Ödeme yöntemini seç:');
      expect(paymentCalls).toEqual([]);
      expect(navigation.go).not.toHaveBeenCalled();
    });

    it('"havale ya da kapıda ödeme" (kararsız) yöntem seçmez; müşteri cevaplayınca seçilir', async () => {
      const container = await open(inChatOrder);
      await send(container, 'devam');
      await send(container, 'ev');
      await send(container, 'evet havale ya da kapıda ödeme');
      expect(card(container)).toContain('Ödeme yöntemini seç:');

      await send(container, 'havale');
      expect(paymentCalls).toHaveLength(1);
      expect(paymentCalls[0]).toContain('setPaymentTitleFromTab/-1');
      expect(container.querySelector('.tc-review')?.textContent).toContain('ÖdemeHavale / EFT');
    });

    it('BU akışta açıkça söylenen yöntem ("evet kapıda nakit") ödeme adımını atlatır', async () => {
      const container = await open(inChatOrder);
      await send(container, 'devam');
      await send(container, 'ev');
      await send(container, 'evet kapıda nakit');

      expect(container.querySelector('.tc-review')?.textContent).toContain('ÖdemeKapıda Ödeme · Nakit');
      expect(paymentCalls).toHaveLength(1);
      expect(navigation.go).not.toHaveBeenCalled();
    });

    it('saklı söz "Geri" ile geriye gidilince silinir: sonra butonla gelinen ödeme adımı sorulur', async () => {
      const container = await open(inChatOrder);
      await send(container, 'devam');
      await send(container, 'ev');
      await send(container, 'kapıda nakit');
      expect(container.textContent).toContain('Önce telefon:');

      await click(button(container, 'Geri'));
      await flush(8);
      await click(choice(container, 'Ev'));
      await flush(8);
      await click(button(container, 'Evet'));
      await flush(12);

      expect(card(container)).toContain('Ödeme yöntemini seç:');
      expect(paymentCalls).toEqual([]);
    });

    it('önceki akıştan kalanlar (oturumdaki tamamlanmış kart, ödeme sayfasına taşınan alt seçenek, mağazada seçili yöntem) adım atlatmaz', async () => {
      const container = await open(inChatOrder, '-3');
      // Önceki akış: kapıda nakitle ödeme sayfasına kadar gidildi.
      await send(container, 'devam');
      await send(container, 'ev');
      await send(container, 'evet kapıda nakit');
      // (Sahte mağazada sözleşme metni yok: bayrak açıkken de ödeme sayfasına geçiş butonu.)
      await click(button(container, 'Siparişi tamamla'));
      await flush(8);
      expect(window.sessionStorage.getItem('tsoftchat:payment-option')).toContain('"payment":"-3"');

      // Yeni akış aynı oturumda.
      const calls = paymentCalls.length;
      await send(container, 'siparişi tamamla');
      await click(button(container, 'Devam et'));
      await flush(8);
      await click(choice(container, 'Ev'));
      await flush(8);
      await click(button(container, 'Evet'));
      await flush(12);

      expect(card(container)).toContain('Ödeme yöntemini seç:');
      // Mağazada seçili kalan yöntem sadece işaretli görünür.
      expect(choice(container, 'Kapıda Ödeme').className).toContain('tc-choice-selected');
      expect(paymentCalls).toHaveLength(calls);
    });
  });
}
