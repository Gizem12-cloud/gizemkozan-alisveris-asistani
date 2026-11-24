import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import { DEV_CODE } from '../../src/widget/platforms/dev/account';
import { loadSession } from '../../src/widget/storage';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, checkbox, click, field, flush, json, pick, render, selectField, textArea, type, type Rendered } from './support/dom';

// Uçtan uca kişisel veri testi (inceleme, 2026-10-21; adres formu ve T-Soft adres listesi 2026-11-23; adres butonunda ad
// soyad + kısaltılmış açık adres, adres düzenleme ve ödeme alt seçeneği 2026-11-23 akşam): geliştirme
// platformunda (sahte uçlar) üyelik + doğrulama kodu → sayfa yenilenmesi → sipariş hazırlığı (indirim kodu, araya soru,
// adres, telefon, kargo, ödeme), widget'ta yeni adres ve giriş; T-Soft'ta (sahte mağaza) adres listesi cevabı + yeni
// adres + kargo + ödeme + özet yürütülür. Müşterinin yazdığı e-posta, telefon, şifre, kod ve gösterilen adres / telefon; sessionStorage'da,
// localStorage'da ve bizim backend'e giden hiçbir isteğin adresinde ya da gövdesinde bulunmamalı.

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };

const TYPED = {
  name: 'Ayşegül',
  surname: 'Yıldırımoğlu',
  phone: '0532 765 43 21',
  email: 'sms.aysegul@ornek-posta.com',
  password: 'Gizli.Sifre9',
  loginEmail: 'giris.aysegul@ornek-posta.com',
};

// Yazılanlar + biçim değişmiş hâlleri + geliştirme platformunun gösterdiği adres ve telefon.
const SECRETS = [
  TYPED.name,
  TYPED.surname,
  TYPED.phone,
  '5327654321',
  '05327654321',
  TYPED.email,
  'ornek-posta',
  TYPED.password,
  DEV_CODE,
  'Kadıköy',
  '05321234547',
  '1234547',
  // Geliştirme adresinin butonda görünen ad soyadı ve açık adresi (sadece ekranda).
  'Deneme Kullanıcı',
  'Moda Caddesi',
];

let rendered: Rendered | null = null;
let requests: { url: string; body: string }[] = [];

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
  requests = [];
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});

  // Bizim backend'in sahtesi: her isteğin adresi ve gövdesi kaydedilir.
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      requests.push({ url: String(url), body: typeof init?.body === 'string' ? init.body : String(init?.body ?? '') });
      if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [] });
      if (String(url).endsWith('/api/widget/chat')) {
        const { message } = JSON.parse(String(init?.body)) as { message: string };
        return json({
          conversation_id: 1,
          products: [],
          platform: 'json',
          ...(message === 'siparişi tamamla'
            ? { reply: 'Siparişini birlikte hazırlayalım.', actions: [{ type: 'start_checkout' }] }
            : { reply: 'Kargo 2-3 günde gelir.', actions: [] }),
        });
      }
      throw new Error(`Beklenmeyen istek (mağazaya istek atılmamalı): ${url}`);
    }),
  );
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

// Sayfa yenilenmesi: widget kapanır, aynı oturumla yeniden açılır.
async function reload(): Promise<HTMLElement> {
  rendered?.unmount();
  rendered = await render(<WidgetChat config={CONFIG} initialSession={loadSession(CONFIG.storeKey)} />);
  return rendered.container;
}

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
}

function assertNoPersonalData() {
  const stored = JSON.stringify({ session: { ...window.sessionStorage }, local: { ...window.localStorage } });
  const sent = JSON.stringify(requests);

  for (const secret of SECRETS) {
    expect(stored, `depolamada: ${secret}`).not.toContain(secret);
    expect(sent, `backend isteğinde: ${secret}`).not.toContain(secret);
  }
}

describe('uçtan uca kişisel veri', () => {
  it('üyelik + doğrulama kodu + sipariş hazırlığı: yazılanlar hiçbir yere kaydedilmez ve backend’e gitmez', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    let container = rendered.container;
    expect(container.textContent).toContain('Merhaba! Bugün ne bakıyorsun?');

    // Üyelik formu (alanlar platform şemasından); bu sırada sohbet kutusu kapalı.
    await click(button(container, 'Üye ol'));
    expect(container.querySelector<HTMLInputElement>('.tc-input input')!.disabled).toBe(true);
    await type(field(container, 'Ad'), TYPED.name);
    await type(field(container, 'Soyad'), TYPED.surname);
    await type(field(container, 'Cep Telefonu'), TYPED.phone);
    await type(field(container, 'E-Mail'), TYPED.email);
    await type(field(container, 'Şifre'), TYPED.password);
    await click(checkbox(container, 'Eposta Bildirim'));
    await click(checkbox(container, 'Üyelik'));
    await click(checkbox(container, 'KVKK'));
    await click(button(container, 'Devam'));
    expect(container.textContent).toContain(TYPED.email); // özet ekranda (sadece widget'ta)
    await click(button(container, 'Evet, üye ol'));

    // SMS kodu (geliştirme: e-postada "sms").
    expect(container.textContent).toContain('Telefonuna gelen doğrulama kodunu yaz.');
    field(container, 'Doğrulama kodu').value = DEV_CODE;
    await click(button(container, 'Doğrula'));
    expect(navigation.reload).toHaveBeenCalledTimes(1);
    assertNoPersonalData();

    // Sayfa yenilendi: "Merhaba {Ad}!" (2026-11-24, madde 15).
    container = await reload();
    expect(container.textContent).toContain('Merhaba Deneme!');

    // Sipariş hazırlığı.
    window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: '780', variantId: null, quantity: 2 }]));
    await send(container, 'siparişi tamamla');
    expect(container.textContent).toContain('Ürün 780');

    container.querySelector<HTMLInputElement>('.tc-coupon input')!.value = 'INDIRIM10';
    await click(button(container, 'Uygula'));
    expect(container.textContent).toContain('İndirim kodu (INDIRIM10)');

    await send(container, 'kargo ne zaman gelir');
    expect(container.textContent).toContain('Siparişe devam edelim mi?');
    await click(button(container, 'Devam et'));
    await click(button(container, 'Devam et'));

    const home = [...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith('Ev'))!;
    // Butonda ad soyad ve açık adresin başı görünür (sadece ekranda; aşağıda depolama ve backend'de olmadığı doğrulanır).
    expect(home.textContent).toContain('Deneme Kullanıcı');
    expect(home.textContent).toContain('Moda Caddesi No 5 Daire 2');
    await click(home);
    expect(container.textContent).toContain('0532 *** ** 47');
    await click(button(container, 'Evet'));
    await click([...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith('Aras Kargo'))!);
    await click([...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith('Kapıda ödeme'))!);
    // Kapıda ödemenin alt seçeneği.
    await click([...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith('Nakit'))!);
    expect(container.textContent).toContain('Teslimat adresi');
    await click(button(container, 'Siparişi tamamla'));
    expect(navigation.go).toHaveBeenCalledWith('#siparis');
    expect(container.textContent).toContain('Ödeme sayfasındasın; son onayı ve sözleşmeleri buradan verebilirsin.');
    assertNoPersonalData();

    // Bir sayfa geçişi daha: oturumdan geri yüklenen sohbette de kişisel veri yok.
    await reload();
    await flush();
    assertNoPersonalData();

    // Backend'e sadece sohbet mesajları ve karşılama gitti.
    expect(requests.every((r) => r.url.startsWith(CONFIG.apiBase))).toBe(true);
    expect(requests.filter((r) => r.url.endsWith('/api/widget/chat')).map((r) => JSON.parse(r.body).message)).toEqual([
      'siparişi tamamla',
      'kargo ne zaman gelir',
    ]);
  });

  it('sohbet kutusuna yazılan e-posta, telefon, T.C. no ve kart no widget’ın kaydına maskeli yazılır', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'siparişim ayse@ornek.com adresine gelmedi, telefonum 0532 123 45 67, tc 10000000146, kart 4111 1111 1111 1111');

    const stored = window.sessionStorage.getItem('tsoftchat:session') ?? '';
    for (const secret of ['ayse@ornek.com', '0532 123 45 67', '10000000146', '4111 1111 1111 1111']) {
      expect(stored).not.toContain(secret);
    }
    expect(stored).toContain('[e-posta gizlendi]');
    expect(stored).toContain('[kart no gizlendi]');
  });

  it('giriş: e-posta ve şifre hiçbir yere kaydedilmez ve backend’e gitmez', async () => {
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    let container = rendered.container;

    await click(button(container, 'Giriş yap'));
    field(container, 'E-posta').value = TYPED.loginEmail;
    field(container, 'Şifre').value = 'yanlis';
    await click(button(container, 'Giriş yap'));
    expect(container.textContent).toContain('E-posta adresi ya da şifre hatalı.');

    field(container, 'E-posta').value = TYPED.loginEmail;
    field(container, 'Şifre').value = TYPED.password;
    await click(button(container, 'Giriş yap'));
    expect(navigation.reload).toHaveBeenCalledTimes(1);

    container = await reload();
    expect(container.textContent).toContain('Merhaba Deneme!');

    const stored = JSON.stringify({ session: { ...window.sessionStorage }, local: { ...window.localStorage } });
    const sent = JSON.stringify(requests);
    for (const secret of [TYPED.loginEmail, TYPED.password, 'yanlis']) {
      expect(stored).not.toContain(secret);
      expect(sent).not.toContain(secret);
    }
  });
});

// Widget'taki adres formuna yazılanlar (ad soyad, telefon, T.C. no, açık adres, firma, vergi no).
const ADDRESS_TYPED = {
  title: 'Yazlik',
  fullname: 'Nilüfer Karaosmanoğlu',
  phone: '0533 444 55 98',
  identity: '10000000146',
  address: 'Begonya Sokak No 42 Daire 9',
  company: 'Karaosmanoğlu Tekstil',
  taxNumber: '9876543210',
};
const ADDRESS_SECRETS = [
  'Nilüfer',
  'Karaosmanoğlu',
  ADDRESS_TYPED.phone,
  '5334445598',
  '05334445598',
  ADDRESS_TYPED.identity,
  'Begonya',
  ADDRESS_TYPED.taxNumber,
  'Tekstil',
  'Beşiktaş',
];

async function fillAddressForm(container: HTMLElement, cityCode: string, townCode: string) {
  await type(field(container, 'Adres başlığı'), ADDRESS_TYPED.title);
  await type(field(container, 'Ad Soyad'), ADDRESS_TYPED.fullname);
  await type(field(container, 'Cep Telefonu'), ADDRESS_TYPED.phone);
  await type(field(container, 'T.C. Kimlik No'), ADDRESS_TYPED.identity);
  await pick(selectField(container, 'İl'), cityCode);
  await pick(selectField(container, 'İlçe'), townCode);
  await type(textArea(container, 'Adres'), ADDRESS_TYPED.address);
  await click(checkbox(container, 'Kurumsal fatura istiyorum'));
  await type(field(container, 'Firma adı'), ADDRESS_TYPED.company);
  const office = selectField(container, 'Vergi dairesi');
  await pick(office, office.options[1].value);
  await type(field(container, 'Vergi no'), ADDRESS_TYPED.taxNumber);
}

function assertNoneOf(secrets: string[], extraSent: { url: string; body: string }[] = []) {
  const stored = JSON.stringify({ session: { ...window.sessionStorage }, local: { ...window.localStorage } });
  const sent = JSON.stringify([...requests, ...extraSent]);
  for (const secret of secrets) {
    expect(stored, `depolamada: ${secret}`).not.toContain(secret);
    expect(sent, `backend isteğinde: ${secret}`).not.toContain(secret);
  }
}

const choiceButton = (container: HTMLElement, label: string) =>
  [...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith(label))!;

describe('uçtan uca kişisel veri: adres formu ve adres listesi', () => {
  it('geliştirme: widget’ta yeni adres (bireysel + kurumsal alanlar) → seçilir → kargo → ödeme; yazılanlar hiçbir yere gitmez', async () => {
    window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
    window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: '780', variantId: null, quantity: 1 }]));
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    let container = rendered.container;
    const input = () => container.querySelector<HTMLInputElement>('.tc-input input')!;

    await send(container, 'siparişi tamamla');
    await click(button(container, 'Devam et'));
    await click(button(container, 'Yeni adres ekle'));
    // Form açıkken sohbet kutusu kapalı.
    expect(input().disabled).toBe(true);
    expect(input().placeholder).toBe('Bilgileri yukarıdaki forma yaz');

    await fillAddressForm(container, '34', '342');
    await click(button(container, 'Adresi kaydet'));

    // Yeni adres seçildi; telefon maskeli; form kapandı, sohbet kutusu açık.
    expect(container.textContent).toContain('Siparişte 0533 *** ** 98 numarası kullanılsın mı?');
    expect(input().disabled).toBe(false);
    await click(button(container, 'Evet'));
    await click(choiceButton(container, 'Aras Kargo'));
    await click(choiceButton(container, 'Havale / EFT'));
    expect(container.textContent).toContain('Teslimat adresi');
    assertNoneOf([...SECRETS, ...ADDRESS_SECRETS]);

    container = await reload();
    await flush();
    assertNoneOf([...SECRETS, ...ADDRESS_SECRETS]);
    expect(requests.every((r) => r.url.startsWith(CONFIG.apiBase))).toBe(true);
  });

  it('T-Soft: adres listesi cevabındaki kişisel alanlar ve yeni adres formu sadece mağazaya gider; LocalApi’de sadece kargo kimliği', async () => {
    const g = globalThis as unknown as Record<string, unknown>;
    g.PAGE_LINK = { CART: 'sepet', ORDER: 'order' };
    g.MEMBER_INFO = { ID: '55', FIRST_NAME: 'Deneme', MOBILE_PHONE: '5321112233' };
    // Temanın LocalApi'si gibi: localStorage'a {value, timeout}.
    g.LocalApi = { set: (key: string, value: unknown) => window.localStorage.setItem(key, JSON.stringify({ value, timeout: 0 })) };

    const K3 = (id: string, title: string, fields: Record<string, string>) => ({
      ID: id,
      TITLE: title,
      COUNTRY: 'Türkiye',
      STATUSDELIVERY: '1',
      HOME_PHONE: '2125550011',
      COORDINATE_X: '41.0422',
      COORDINATE_Y: '29.0083',
      COMPANY: '',
      TAX_NUMBER: '',
      ...fields,
    });
    const listed = K3('11', 'Ev', {
      FULLNAME: 'Ayşegül Yıldırımoğlu',
      ADDRESS: 'Lale Sokak No 7',
      CITY: 'İstanbul',
      TOWN: 'Kadıköy',
      MOBILE_PHONE: '5327654321',
      IDENTITY_NUMBER: '10000000078',
      TAX_NUMBER: '1112223334',
      COMPANY: 'Yıldırımoğlu Ltd',
    });
    let saved: Record<string, unknown> | null = null;
    const store: { url: string; body: string }[] = [];

    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string, init?: RequestInit) => {
        const u = String(url);
        if (u.startsWith(CONFIG.apiBase)) {
          requests.push({ url: u, body: typeof init?.body === 'string' ? init.body : '' });
          if (u.endsWith('/api/widget/recommendations')) return json({ platform: 'tsoft', products: [] });
          return json({ conversation_id: 1, reply: 'Siparişini birlikte hazırlayalım.', products: [], actions: [{ type: 'start_checkout' }], platform: 'tsoft' });
        }
        // Mağaza (aynı köken): müşterinin çerezleriyle doğrudan.
        store.push({ url: u, body: init?.body instanceof FormData ? JSON.stringify(Object.fromEntries(init.body.entries())) : '' });
        if (u.startsWith('/srv/service/cart/load')) return json({ PRODUCTS: [{ ID: '779', TITLE: 'Örnek Ürün', COUNT: 1, PRICE_TOTAL: 2700 }], PRICE_CART: 2700, PRICE_GENERAL: 2700 });
        if (u.startsWith('/srv/service/address/get-list/member')) return json({ ADDRESSES: saved ? [listed, saved] : [listed] });
        if (u.startsWith('/srv/service/region/get-list/S/')) return json({ data: [{ title: 'İstanbul', code: '34' }] });
        if (u.startsWith('/srv/service/region/get-list/I/')) return json({ data: [{ title: 'Beşiktaş', code: '342' }] });
        if (u.startsWith('/srv/service/region/get-list/M/')) return json({ data: [] });
        if (u.startsWith('/Diger/tax-office.txt')) return new Response('BEŞİKTAŞ VERGİ DAİRESİ\nKADIKÖY VERGİ DAİRESİ\n');
        if (u.startsWith('/srv/service/address/save/')) {
          const form = Object.fromEntries((init!.body as FormData).entries()) as Record<string, string>;
          saved = K3('77', form.title, { FULLNAME: form.fullname, ADDRESS: form.address, CITY: form.city, TOWN: form.town, MOBILE_PHONE: form.mobile_phone, IDENTITY_NUMBER: form.identity_number, TAX_NUMBER: form.tax_number, COMPANY: form.company });
          return json({ status: 1, id: 77 });
        }
        if (u.startsWith('/srv/service/order-v5/set-address/both/')) return json({ status: 1 });
        if (u.startsWith('/srv/service/order-v5/get-cargo-companies/')) return json({ CARGO_COMPANY_LIST: [{ ID: '4', TITLE: 'Aras Kargo', RAWISDEFAULT: true, RAWTOTAL: 0 }] });
        if (u.startsWith('/srv/service/order-v5/get-payment-types/')) {
          return json({
            PAYMENT_LIST: [
              { ID: '-1', NAME: 'Havale / EFT', OPTIONS: [] },
              { ID: '-3', NAME: 'Kapıda Ödeme', OPTIONS: [{ ID: '1', NAME: 'Nakit', DEFAULT_VALUE: '1' }, { ID: '2', NAME: 'Kredi Kartı' }] },
            ],
          });
        }
        if (u.startsWith('/srv/service/order-v5/setPaymentTitleFromTab/')) return json({});
        if (u.startsWith('/srv/service/order-v5/get-summary/')) {
          return json({ AMOUNTS: { TOTAL: 2700, CARGO_TOTAL: 0 }, CUSTOMER: { FULLNAME: 'Ayşegül Yıldırımoğlu', EMAIL: 'ayse@ornek-posta.com' } });
        }
        throw new Error(`Beklenmeyen istek: ${u}`);
      }),
    );

    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const container = rendered.container;
    await send(container, 'siparişi tamamla');
    await click(button(container, 'Devam et'));

    // Adres butonunda başlık, ilçe / il, ad soyad ve kısaltılmış açık adres (sadece ekranda, Gizem 2026-11-23); T.C. no,
    // vergi no, firma, ev telefonu, koordinat, e-posta ekranda bile yok.
    expect(choiceButton(container, 'Ev').textContent).toBe('EvKadıköy / İstanbulAyşegül YıldırımoğluLale Sokak No 7');
    const SHOWN = ['Ayşegül', 'Yıldırımoğlu', 'Lale Sokak'];
    const NEVER_SHOWN = ['10000000078', '1112223334', 'Ltd', '2125550011', '41.0422', '29.0083', 'ayse@ornek-posta.com'];
    const LISTED_SECRETS = [...SHOWN, ...NEVER_SHOWN];
    for (const secret of NEVER_SHOWN) expect(container.textContent).not.toContain(secret);

    await click(button(container, 'Yeni adres ekle'));
    await fillAddressForm(container, '34', '342');
    await click(button(container, 'Adresi kaydet'));
    expect(container.textContent).toContain('Siparişte 0533 *** ** 98 numarası kullanılsın mı?');
    await click(button(container, 'Evet'));
    // Tek kargo seçeneği sorulmadan seçilir ve söylenir (2026-11-24, madde 19).
    await flush();
    expect(container.textContent).toContain('Kargo: Aras Kargo (Ücretsiz).');
    await click(choiceButton(container, 'Kapıda Ödeme'));
    await click(choiceButton(container, 'Kredi Kartı'));
    expect(container.querySelector('.tc-review')!.textContent).toContain('Teslimat adresiYazlik (Beşiktaş / İstanbul)');
    expect(container.querySelector('.tc-review')!.textContent).toContain('ÖdemeKapıda Ödeme · Kredi Kartı');
    await click(button(container, 'Siparişi tamamla'));
    expect(navigation.go).toHaveBeenCalledWith('/order');
    // Ödeme sayfasına taşınan alt seçenek: sadece kimlikler.
    expect(JSON.parse(window.sessionStorage.getItem('tsoftchat:payment-option')!)).toMatchObject({ payment: '-3', option: '2' });

    await reload();
    await flush();
    assertNoneOf([...ADDRESS_SECRETS, ...LISTED_SECRETS, '5327654321']);

    // Yazılanlar sadece mağazanın adres kayıt ucuna gitti; siparişi oluşturan uç (checkout) hiç çağrılmadı.
    const withSecrets = store.filter((r) => r.body.includes(ADDRESS_TYPED.identity));
    expect(withSecrets.map((r) => r.url)).toEqual(['/srv/service/address/save/?language=tr']);
    expect(store.some((r) => r.url.includes('order-v5/checkout'))).toBe(false);
    expect(store.map((r) => r.url)).toContain('/srv/service/order-v5/set-address/both/77?language=tr');
    // localStorage'da sadece temanın kargo seçimi.
    expect(Object.keys({ ...window.localStorage })).toEqual(['selectedCargoCompanies']);
    expect(window.localStorage.getItem('selectedCargoCompanies')).toBe(JSON.stringify({ value: '4', timeout: 0 }));

    for (const name of ['PAGE_LINK', 'MEMBER_INFO', 'LocalApi']) delete g[name];
  });

  it('T-Soft: kayıtlı adresi düzenleme — mağazanın adres cevabı ve yazılanlar sadece forma ve mağazanın kayıt ucuna gider', async () => {
    const g = globalThis as unknown as Record<string, unknown>;
    g.PAGE_LINK = { CART: 'sepet', ORDER: 'order' };
    g.MEMBER_INFO = { ID: '55', FIRST_NAME: 'Deneme' };

    // address/get/11 cevabı: formun değerleri (ad soyad, telefon, T.C. no, açık adres, firma, vergi no) + kurallar.
    const current = {
      title: 'Ev', fullname: 'Ayşegül Yıldırımoğlu', mobile_phone: '(532) 765 43 21', identity_number: '10000000078', nationality: '0',
      country_code: 'TR', city: 'İstanbul', city_code: '34', town: 'Beşiktaş', town_code: '342', district: '', district_code: '',
      post_code: '34330', address: 'Lale Sokak No 7', is_company_active: '1', company: 'Yıldırımoğlu Ltd', tax_office: 'BEŞİKTAŞ VERGİ DAİRESİ',
      tax_number: '1112223334', rules: { mobile_phone: { max_char_len: 15 } }, coordinate_x: '41.0422',
    };
    const store: { url: string; body: string }[] = [];
    let listed = { ID: '11', TITLE: 'Ev', CITY: 'İstanbul', TOWN: 'Beşiktaş', FULLNAME: current.fullname, ADDRESS: current.address, MOBILE_PHONE: '5327654321', IDENTITY_NUMBER: '10000000078', STATUSDELIVERY: '1' };

    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string, init?: RequestInit) => {
        const u = String(url);
        if (u.startsWith(CONFIG.apiBase)) {
          requests.push({ url: u, body: typeof init?.body === 'string' ? init.body : '' });
          if (u.endsWith('/api/widget/recommendations')) return json({ platform: 'tsoft', products: [] });
          return json({ conversation_id: 1, reply: 'Siparişini birlikte hazırlayalım.', products: [], actions: [{ type: 'start_checkout' }], platform: 'tsoft' });
        }
        store.push({ url: u, body: init?.body instanceof FormData ? JSON.stringify(Object.fromEntries(init.body.entries())) : '' });
        if (u.startsWith('/srv/service/cart/load')) return json({ PRODUCTS: [{ ID: '779', TITLE: 'Örnek Ürün', COUNT: 1, PRICE_TOTAL: 2700 }], PRICE_CART: 2700, PRICE_GENERAL: 2700 });
        if (u.startsWith('/srv/service/address/get-list/member')) return json({ ADDRESSES: [listed] });
        if (u.startsWith('/srv/service/address/get/11')) return json(current);
        if (u.startsWith('/srv/service/region/get-list/S/')) return json({ data: [{ title: 'İstanbul', code: '34' }] });
        if (u.startsWith('/srv/service/region/get-list/I/')) return json({ data: [{ title: 'Beşiktaş', code: '342' }] });
        if (u.startsWith('/srv/service/region/get-list/M/')) return json({ data: [] });
        if (u.startsWith('/Diger/tax-office.txt')) return new Response('BEŞİKTAŞ VERGİ DAİRESİ\nKADIKÖY VERGİ DAİRESİ\n');
        if (u.startsWith('/srv/service/address/save/11')) {
          const form = Object.fromEntries((init!.body as FormData).entries()) as Record<string, string>;
          listed = { ...listed, ADDRESS: form.address };
          return json({ status: 1, id: 11 });
        }
        throw new Error(`Beklenmeyen istek: ${u}`);
      }),
    );

    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const container = rendered.container;
    await send(container, 'siparişi tamamla');
    await click(button(container, 'Devam et'));
    await click(button(container, 'Düzenle'));

    // Form mağazadaki değerlerle açıldı; form açıkken sohbet kutusu kapalı.
    expect(field(container, 'Ad Soyad').value).toBe('Ayşegül Yıldırımoğlu');
    expect(field(container, 'Cep Telefonu').value).toBe('05327654321');
    expect(field(container, 'Firma adı').value).toBe('Yıldırımoğlu Ltd');
    expect(selectField(container, 'Vergi dairesi').value).toBe('BEŞİKTAŞ VERGİ DAİRESİ');
    expect(container.querySelector<HTMLInputElement>('.tc-input input')!.disabled).toBe(true);

    await type(textArea(container, 'Adres'), 'Begonya Sokak No 42 Daire 9');
    await click(button(container, 'Adresi kaydet'));
    expect(container.textContent).toContain('Adres güncellendi.');
    expect(choiceButton(container, 'Ev').textContent).toContain('Begonya Sokak No 42 Daire 9');

    await reload();
    await flush();
    const EDIT_SECRETS = ['Ayşegül', 'Yıldırımoğlu', '5327654321', '765 43 21', '10000000078', 'Lale Sokak', 'Begonya', '1112223334', 'Ltd', '41.0422'];
    assertNoneOf(EDIT_SECRETS);

    // Mağazadan sadece GET ile okundu; yazılanlar sadece address/save/11'e gitti; sipariş oluşturan uç yok.
    expect(store.find((r) => r.url.startsWith('/srv/service/address/get/'))?.url).toBe('/srv/service/address/get/11?language=tr');
    expect(store.filter((r) => r.body.includes('Begonya')).map((r) => r.url)).toEqual(['/srv/service/address/save/11?language=tr']);
    expect(store.some((r) => r.url.includes('order-v5/checkout'))).toBe(false);
    expect(requests.every((r) => r.url.startsWith(CONFIG.apiBase))).toBe(true);

    for (const name of ['PAGE_LINK', 'MEMBER_INFO']) delete g[name];
  });
});
