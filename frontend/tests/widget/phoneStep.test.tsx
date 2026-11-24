import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { AddressValues, CheckoutAdapter } from '../../src/widget/checkout/types';
import { CheckoutCard } from '../../src/widget/flows/CheckoutCard';
import { navigation } from '../../src/widget/flows/navigation';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';

// Telefon adımı (2026-11-24, madde 13): "Hayır, başka numara" widget'ta numara alanı açar (TR cep telefonu kuralı). T-Soft'ta
// siparişe özel telefon alanı yok: numara seçilen adrese kaydedilir (address/get/{ID} değerleri + yeni numara →
// address/save/{ID}) ve "Adresindeki telefon güncellendi" denir; ardından kargo. "Geri" telefon sorusuna döner. Numara
// sadece formda ve mağazaya giden istekte: mesaja, oturuma, backend'e gitmez; form açıkken sohbet kutusu kapalı.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };
const NEW_NUMBER = '0555 111 22 33';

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
        const body = JSON.parse(String(init?.body)) as { message: string };
        chats.push(body.message);
        const start = body.message === 'siparişi tamamla';
        return json({ conversation_id: 1, products: [], platform: 'json', reply: 'Tamam.', actions: start ? [{ type: 'start_checkout' }] : [] });
      }
      throw new Error(`Beklenmeyen istek: ${url}`);
    }),
  );
  window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
  window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: 'RT-0011', variantId: null, quantity: 1 }]));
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

const phoneInput = (container: HTMLElement) => container.querySelector<HTMLInputElement>('.tc-phone-form input[type="tel"]')!;
const chatInput = (container: HTMLElement) => container.querySelector<HTMLInputElement>('.tc-input input')!;

async function toPhoneStep(container: HTMLElement) {
  await send(container, 'siparişi tamamla');
  await send(container, 'devam et');
  await send(container, 'birinci adres');
  // Geliştirme adaptörü sayfa boyunca tek örnek: önceki testte kaydedilen numara görünebilir.
  expect(container.textContent).toMatch(/Siparişte 05\d\d \*\*\* \*\* \d\d numarası kullanılsın mı\?/);
}

describe('telefon adımı: başka numara', () => {
  it('"Hayır, başka numara" → alan; hatalı numara uyarısı; geçerli numara adrese kaydedilir, not + kargo; özet yeni numarayla', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await toPhoneStep(container);

    await click(button(container, 'Hayır, başka numara'));
    expect(phoneInput(container)).not.toBeNull();
    // Form açıkken sohbet kutusu kapalı (kişisel veri sohbete yazılmasın; sesli mod durur).
    expect(chatInput(container).disabled).toBe(true);

    await type(phoneInput(container), '0212 555 11 22');
    await click(button(container, 'Kaydet ve devam et'));
    expect(container.textContent).toContain('Cep telefonunu 05XX XXX XX XX biçiminde yaz.');

    await type(phoneInput(container), NEW_NUMBER);
    await click(button(container, 'Kaydet ve devam et'));
    await flush();

    expect(container.textContent).toContain('Adresindeki telefon güncellendi.');
    expect(container.textContent).toContain('Kargo seçeneğini seç:');
    expect(chatInput(container).disabled).toBe(false);

    await send(container, 'aras kargo');
    await send(container, 'kapıda nakit');
    expect(container.querySelector('.tc-review')!.textContent).toContain('Telefon0555 *** ** 33');

    // Numara hiçbir yere yazılmadı ve backend'e gitmedi.
    const everything = JSON.stringify({ ...window.sessionStorage }) + JSON.stringify({ ...window.localStorage }) + JSON.stringify(chats);
    for (const secret of ['5551112233', '555 111 22 33', '05551112233']) expect(everything).not.toContain(secret);
  });

  it('formdaki "Geri" telefon sorusuna döner; yazıyla "başka numara" formu açar, "geri" kapatır', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await toPhoneStep(container);

    await click(button(container, 'Hayır, başka numara'));
    await click(button(container, 'Geri'));
    expect(phoneInput(container)).toBeNull();
    expect(container.textContent).toMatch(/Siparişte 05\d\d \*\*\* \*\* \d\d numarası kullanılsın mı\?/);

    await send(container, 'başka numara');
    expect(phoneInput(container)).not.toBeNull();
    expect(container.textContent).toContain('Yeni numaranı aşağıdaki alana yaz.');
    expect(chats).toEqual(['siparişi tamamla']);
  });

  it('kart adres düzenleme uçlarıyla çalışır: adresin değerleri + yeni numara kaydedilir, sipariş adrese yeniden bağlanır', async () => {
    const values: AddressValues = { title: 'Ev', fullname: 'Ayşe Yılmaz', mobile_phone: '05321234547', city_code: '34', city: 'İstanbul', address: 'Lale Sokak 7' };
    const calls: string[] = [];
    let saved: AddressValues | null = null;
    const checkout: CheckoutAdapter = {
      capabilities: () => ({ setAddress: true, shipping: true, payment: true, addAddress: true, editAddress: true }),
      summary: async () => null,
      applyCoupon: async () => ({ status: 'ok', message: '' }),
      addresses: async () => [{ id: '77', title: 'Ev', detail: 'Kadıköy / İstanbul', phone: '05321234547' }],
      setAddress: async (id) => {
        calls.push(`setAddress ${id}`);
        return { ok: true };
      },
      shippingOptions: async () => ({ choices: [{ id: 'a', label: 'Aras Kargo', detail: null }, { id: 'y', label: 'Yurtiçi Kargo', detail: null }], message: null }),
      setShipping: async () => ({ ok: true }),
      paymentMethods: async () => ({ choices: [], message: null }),
      setPayment: async () => ({ ok: true }),
      orderSummary: async () => null,
      addressSchema: async () => null,
      regions: async () => null,
      listOptions: async () => null,
      address: async (id) => {
        calls.push(`address ${id}`);
        return { ...values };
      },
      saveAddress: async (v, id) => {
        calls.push(`saveAddress ${id}`);
        saved = v;
        return { status: 'ok', id: id ?? null };
      },
      orderUrl: () => '/order',
      newAddressUrl: () => '/adres',
      cartUrl: () => '/sepet',
      isOrderPage: () => false,
    };
    const steps: string[] = [];
    rendered = await render(
      <CheckoutCard
        checkout={checkout}
        account={null}
        startStep="address"
        onStep={(step) => steps.push(step)}
        onLogin={() => {}}
        onRegister={() => {}}
        onCancel={() => {}}
        onCartChanged={() => {}}
      />,
    );
    const { container } = rendered;
    await flush();
    await click(container.querySelector<HTMLButtonElement>('.tc-choice')!);
    await click(button(container, 'Hayır, başka numara'));
    await type(phoneInput(container), '+90 555 111 22 33');
    await click(button(container, 'Kaydet ve devam et'));
    await flush();

    expect(calls).toEqual(['setAddress 77', 'address 77', 'saveAddress 77', 'setAddress 77']);
    // Adresin diğer alanları olduğu gibi; sadece numara değişti (formdaki biçim 05XX…).
    expect(saved).toEqual({ ...values, mobile_phone: '05551112233' });
    expect(steps).toEqual(['phone', 'shipping']);
    expect(container.textContent).toContain('Adresindeki telefon güncellendi.');
  });

  it('mağaza kaydı reddederse hata alanın altında, adım ilerlemez', async () => {
    const checkout = {
      capabilities: () => ({ setAddress: true, shipping: true, payment: true, addAddress: true, editAddress: true }),
      addresses: async () => [{ id: '77', title: 'Ev', detail: '', phone: '05321234547' }],
      setAddress: async () => ({ ok: true as const }),
      address: async () => ({ title: 'Ev' }),
      saveAddress: async () => ({ status: 'error' as const, message: null, errors: { mobile_phone: 'Bu numara kullanılamaz.' } }),
      orderUrl: () => '/order',
      newAddressUrl: () => null,
      cartUrl: () => null,
      isOrderPage: () => false,
    } as unknown as CheckoutAdapter;
    rendered = await render(
      <CheckoutCard checkout={checkout} account={null} startStep="address" onStep={() => {}} onLogin={() => {}} onRegister={() => {}} onCancel={() => {}} onCartChanged={() => {}} />,
    );
    const { container } = rendered;
    await flush();
    await click(container.querySelector<HTMLButtonElement>('.tc-choice')!);
    await click(button(container, 'Hayır, başka numara'));
    await type(phoneInput(container), NEW_NUMBER);
    await click(button(container, 'Kaydet ve devam et'));
    await flush();

    expect(container.textContent).toContain('Bu numara kullanılamaz.');
    expect(phoneInput(container)).not.toBeNull();
  });
});
