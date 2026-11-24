import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { AccountAdapter, RegisterSchema } from '../../src/widget/account/types';
import type { CheckoutAdapter, CheckoutSummary, ChoiceList } from '../../src/widget/checkout/types';
import { LoginCard, RegisterCard } from '../../src/widget/flows/AccountCards';
import { CheckoutCard } from '../../src/widget/flows/CheckoutCard';
import { navigation } from '../../src/widget/flows/navigation';
import { createDevCheckout } from '../../src/widget/platforms/dev/checkout';
import { ORDER_PAGE_TEXT } from '../../src/widget/flows/useFlows';
import { loadSession } from '../../src/widget/storage';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, buttons, checkbox, click, field, flush, hasField, json, pick, render, selectField, textArea, type, type Rendered } from './support/dom';

// Sipariş akışı kartlarının davranışı (inceleme, 2026-10-21): "Beni hatırla", formu kapatma, sohbet kutusunun
// kilitlenmesi, T-Soft'ta adres/telefon hatırlatması, boş sepet, ilk mesajda sipariş, "Siparişe devam edelim mi?",
// "sepete ekle ve ödemeye geç".

let rendered: Rendered | null = null;

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
  vi.spyOn(navigation, 'reload').mockImplementation(() => {});
  vi.spyOn(navigation, 'go').mockImplementation(() => {});
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function fakeAccount(overrides: Partial<AccountAdapter> = {}): AccountAdapter {
  return {
    session: () => ({ loggedIn: false, firstName: null }),
    loginMethods: () => ['email', 'phone'],
    login: vi.fn(async () => ({ status: 'error' as const, message: 'Hatalı şifre.' })),
    registrationSchema: vi.fn(async () => SCHEMA),
    register: vi.fn(async () => ({ status: 'ok' as const })),
    verify: vi.fn(async () => ({ status: 'ok' as const })),
    resendCode: vi.fn(async () => ({ status: 'ok' as const })),
    cancelRegistration: vi.fn(),
    agreementText: vi.fn(async () => 'Metin'),
    passwordResetUrl: () => '/uye-sifre-hatirlat',
    loginPageUrl: () => '/uye-girisi-sayfasi',
    registerPageUrl: () => '/uye-kayit',
    ...overrides,
  };
}

const SCHEMA: RegisterSchema = {
  fields: [
    { name: 'name', label: 'Ad', type: 'text', required: true },
    { name: 'email', label: 'E-Mail', type: 'email', required: true },
    { name: 'password', label: 'Şifre', type: 'password', required: true },
  ],
  consents: [
    { name: 'mail_notify', label: 'Eposta Bildirim', required: false, group: 'contact', textKey: 'email' },
    { name: 'privacy', label: "Üyelik Sözleşmesi'ni okudum ve kabul ediyorum.", required: true, group: 'agreement', textKey: 'membership' },
    { name: 'kvkk', label: "KVKK Sözleşmesi'ni okudum ve kabul ediyorum.", required: true, group: 'agreement', textKey: 'kvkk' },
  ],
  passwordRule: null,
};

const SUMMARY: CheckoutSummary = {
  lines: [{ title: 'Kaban Mont', variantName: 'Siyah M', quantity: 1, lineTotal: 799 }],
  rows: [{ kind: 'total', label: 'Genel toplam', amount: 799 }],
  couponCode: null,
  couponAvailable: false,
  minimumOrder: null,
  locked: false,
};

const ADDRESS = { id: '11', title: 'Ev', detail: 'Kadıköy / İstanbul', phone: '05321234547' };

const CARGO: ChoiceList = {
  choices: [
    { id: '4', label: 'Aras Kargo', detail: 'Ücretsiz', preselected: true },
    { id: '7', label: 'Yurtiçi Kargo', detail: '49,90 TL', preselected: false },
  ],
  message: null,
};

const PAYMENTS: ChoiceList = {
  choices: [
    { id: '-1', label: 'Havale / EFT', detail: '10,00 TL indirim', preselected: false },
    { id: '-3', label: 'Kapıda ödeme', detail: '+19,90 TL hizmet bedeli', preselected: false },
    { id: '-21', label: 'Kredi kartı', detail: null, note: 'Kart bilgilerini güvenli ödeme sayfasında gireceksin.', preselected: false },
  ],
  message: null,
};

// T-Soft'un akışı: adres bağlanır → kargo → ödeme → mağazanın özeti. Adres formu alanları ve il/ilçe listeleri
// geliştirme adaptöründen (T-Soft'la aynı alanlar).
function fakeCheckout(overrides: Partial<CheckoutAdapter> = {}, summary = SUMMARY): CheckoutAdapter {
  const dev = createDevCheckout();
  return {
    capabilities: () => ({ setAddress: true, shipping: true, payment: true, addAddress: true, editAddress: true }),
    summary: vi.fn(async () => summary),
    applyCoupon: vi.fn(async () => ({ status: 'ok' as const, message: 'Uygulandı' })),
    addresses: vi.fn(async () => [ADDRESS]),
    setAddress: vi.fn(async () => ({ ok: true as const })),
    shippingOptions: vi.fn(async () => CARGO),
    setShipping: vi.fn(async () => ({ ok: true as const })),
    paymentMethods: vi.fn(async () => PAYMENTS),
    setPayment: vi.fn(async () => ({ ok: true as const })),
    orderSummary: vi.fn(async () => ({
      ...summary,
      rows: [
        { kind: 'shipping' as const, label: 'Kargo', amount: 49.9 },
        { kind: 'total' as const, label: 'Genel toplam', amount: 848.9 },
      ],
    })),
    addressSchema: () => dev.addressSchema(),
    regions: (kind, parent) => dev.regions(kind, parent),
    listOptions: (name) => dev.listOptions(name),
    saveAddress: vi.fn(async () => ({ status: 'ok' as const, id: 'yeni' })),
    address: vi.fn(async () => null),
    orderUrl: () => '/order',
    newAddressUrl: () => '/adres',
    cartUrl: () => '/sepet',
    isOrderPage: () => false,
    ...overrides,
  };
}

const noop = () => {};

describe('giriş kartı', () => {
  it('"Beni hatırla" önceden işaretli değil; işaretlenmezse remember false gider', async () => {
    const account = fakeAccount();
    rendered = await render(<LoginCard account={account} onSuccess={noop} onRegister={noop} onClose={noop} />);
    const { container } = rendered;

    expect(checkbox(container, 'Beni hatırla').checked).toBe(false);
    field(container, 'E-posta').value = 'a@b.com';
    field(container, 'Şifre').value = 'Gizli.123';
    await click(button(container, 'Giriş yap'));

    expect(account.login).toHaveBeenCalledWith({ method: 'email', identifier: 'a@b.com', password: 'Gizli.123', remember: false });
    // Hatalı girişte mesaj + "Şifremi unuttum"; şifre alanı temizlenir.
    expect(container.textContent).toContain('Hatalı şifre.');
    expect(container.textContent).toContain('Şifremi unuttum');
    expect(field(container, 'Şifre').value).toBe('');
  });

  it('müşteri işaretlerse remember true', async () => {
    const account = fakeAccount();
    rendered = await render(<LoginCard account={account} onSuccess={noop} onRegister={noop} onClose={noop} />);
    const { container } = rendered;

    await click(checkbox(container, 'Beni hatırla'));
    field(container, 'E-posta').value = 'a@b.com';
    field(container, 'Şifre').value = 'x';
    await click(button(container, 'Giriş yap'));

    expect(account.login).toHaveBeenCalledWith(expect.objectContaining({ remember: true }));
  });

  it('Vazgeç formu kapatır; sitenin sayfasına yönlendirilen durumda "Sohbete dön"', async () => {
    const onClose = vi.fn();
    const account = fakeAccount({ login: vi.fn(async () => ({ status: 'site' as const, message: 'Bu adım sitenin giriş sayfasında yapılıyor.', url: '/uye-girisi-sayfasi' })) });
    rendered = await render(<LoginCard account={account} onSuccess={noop} onRegister={noop} onClose={onClose} />);
    const { container } = rendered;

    field(container, 'E-posta').value = 'a@b.com';
    field(container, 'Şifre').value = 'x';
    await click(button(container, 'Giriş yap'));
    expect(container.textContent).toContain('Bu adım sitenin giriş sayfasında yapılıyor.');

    await click(button(container, 'Sohbete dön'));
    expect(onClose).toHaveBeenCalledTimes(1);
  });
});

describe('üyelik kartı', () => {
  it('hiçbir onay önceden işaretli değil; zorunlular eksikse devam etmez; Vazgeç kapatır', async () => {
    const onClose = vi.fn();
    const account = fakeAccount();
    rendered = await render(<RegisterCard account={account} onSuccess={noop} onClose={onClose} />);
    const { container } = rendered;

    for (const box of container.querySelectorAll<HTMLInputElement>('input[type="checkbox"]')) expect(box.checked).toBe(false);

    await click(button(container, 'Devam'));
    expect(container.textContent).toContain('Ad gerekli.');
    expect(container.textContent).toContain('Devam etmek için bu onay gerekli.');
    expect(account.register).not.toHaveBeenCalled();

    await click(button(container, 'Vazgeç'));
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('özet → Evet: sadece onayladığı izinler gider; şifre kartın hafızasında kalmaz', async () => {
    const account = fakeAccount({ register: vi.fn(async () => ({ status: 'verify' as const, kind: 'sms' as const, message: null })) });
    rendered = await render(<RegisterCard account={account} onSuccess={noop} onClose={noop} />);
    const { container } = rendered;

    await type(field(container, 'Ad'), 'Ayşe');
    await type(field(container, 'E-Mail'), 'ayse@ornek.com');
    await type(field(container, 'Şifre'), 'Gizli.123');
    await click(checkbox(container, 'Üyelik'));
    await click(checkbox(container, 'KVKK'));
    await click(button(container, 'Devam'));
    expect(container.textContent).toContain('Bilgilerin doğru mu?');

    await click(button(container, 'Evet, üye ol'));

    expect(account.register).toHaveBeenCalledWith({
      values: { name: 'Ayşe', email: 'ayse@ornek.com', password: 'Gizli.123' },
      consents: { privacy: true, kvkk: true },
    });
    expect(container.textContent).toContain('Telefonuna gelen doğrulama kodunu yaz.');
  });

  it('şema okunamazsa sitenin kayıt sayfası + "Sohbete dön"', async () => {
    const onClose = vi.fn();
    rendered = await render(<RegisterCard account={fakeAccount({ registrationSchema: vi.fn(async () => null) })} onSuccess={noop} onClose={onClose} />);

    expect(rendered.container.textContent).toContain('Üyeliği sitenin kayıt sayfasında tamamlayabilirsin.');
    await click(button(rendered.container, 'Sohbete dön'));
    expect(onClose).toHaveBeenCalled();
  });
});

describe('sipariş kartı', () => {
  const loggedIn = () => fakeAccount({ session: () => ({ loggedIn: true, firstName: 'Ayşe' }) });
  const card = (checkout: CheckoutAdapter, startStep: 'summary' | 'address' = 'address', onFormOpen: (open: boolean) => void = noop) => (
    <CheckoutCard
      checkout={checkout}
      account={loggedIn()}
      startStep={startStep}
      onStep={noop}
      onLogin={noop}
      onRegister={noop}
      onCancel={noop}
      onCartChanged={noop}
      onFormOpen={onFormOpen}
    />
  );
  const choice = (container: HTMLElement, label: string) => {
    const found = [...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith(label));
    if (!found) throw new Error(`"${label}" seçeneği yok. Ekran: ${container.textContent}`);
    return found;
  };

  it('adres bağlanır → maskeli telefon → kargo → ödeme (kart notu) → mağazanın özeti → ödeme sayfası', async () => {
    const checkout = fakeCheckout();
    rendered = await render(card(checkout, 'summary'));
    const { container } = rendered;

    await click(button(container, 'Devam et'));
    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');
    // Butonda sadece başlık ve ilçe / il.
    expect(choice(container, 'Ev').textContent).toBe('EvKadıköy / İstanbul');

    await click(choice(container, 'Ev'));
    expect(checkout.setAddress).toHaveBeenCalledWith('11');
    expect(container.textContent).toContain('Siparişte 0532 *** ** 47 numarası kullanılsın mı?');
    expect(container.textContent).not.toContain('05321234547');

    await click(button(container, 'Evet'));
    expect(container.textContent).toContain('Kargo seçeneğini seç:');
    expect(choice(container, 'Aras Kargo').className).toContain('tc-choice-selected');
    await click(choice(container, 'Yurtiçi Kargo'));
    expect(checkout.setShipping).toHaveBeenCalledWith('7');

    expect(container.textContent).toContain('Ödeme yöntemini seç:');
    expect(container.textContent).toContain('+19,90 TL hizmet bedeli');
    await click(choice(container, 'Kredi kartı'));
    expect(checkout.setPayment).toHaveBeenCalledWith('-21');

    const review = container.querySelector('.tc-review')!.textContent;
    expect(review).toContain('Teslimat adresiEv (Kadıköy / İstanbul)');
    expect(review).toContain('Telefon0532 *** ** 47');
    expect(review).toContain('KargoYurtiçi Kargo');
    expect(review).toContain('ÖdemeKredi kartı');
    expect(container.textContent).toContain('Kart bilgilerini güvenli ödeme sayfasında gireceksin.');
    const order = container.querySelector('[aria-label="Sipariş özeti"]')!.textContent;
    expect(order).toContain('Kargo49,90 TL');
    expect(order).toContain('Genel toplam848,90 TL');
    // Adres bağlandığı için hatırlatma yok.
    expect(container.textContent).not.toContain('Ödeme sayfasında şu adresi seç');

    await click(button(container, 'Siparişi tamamla'));
    expect(navigation.go).toHaveBeenCalledWith('/order');
  });

  it('Havale ve Kapıda ödeme sohbette seçilir (not yok)', async () => {
    const checkout = fakeCheckout({ addresses: vi.fn(async () => [{ ...ADDRESS, phone: null }]) });
    rendered = await render(card(checkout));
    const { container } = rendered;

    await click(choice(container, 'Ev'));
    await click(choice(container, 'Aras Kargo'));
    await click(choice(container, 'Kapıda ödeme'));

    expect(container.querySelector('.tc-review')!.textContent).toContain('ÖdemeKapıda ödeme');
    expect(container.textContent).not.toContain('güvenli ödeme sayfasında gireceksin');
  });

  it('adres siparişe bağlanamazsa: kargo / ödeme atlanır, ödeme sayfası için hatırlatma', async () => {
    const checkout = fakeCheckout({ setAddress: vi.fn(async () => ({ ok: false as const, message: 'Adres bulunamadı' })) });
    rendered = await render(card(checkout));
    const { container } = rendered;

    await click(choice(container, 'Ev'));
    expect(container.textContent).toContain('Bu adreste kayıtlı numara: 0532 *** ** 47. Ödeme sayfasında bu numarayı mı kullanacaksın?');

    await click(button(container, 'Evet'));
    expect(container.textContent).toContain('Ödeme sayfasında şu adresi seç: „Ev” (Kadıköy / İstanbul) ve 0532 *** ** 47 numarasını seç.');
    expect(container.textContent).not.toContain('Teslimat adresi');
    expect(checkout.shippingOptions).not.toHaveBeenCalled();
    expect(checkout.paymentMethods).not.toHaveBeenCalled();
    expect(checkout.orderSummary).not.toHaveBeenCalled();
  });

  it('kayıtlı adres yoksa form kendiliğinden açılır; kaydedilen adres seçilip siparişe bağlanır', async () => {
    const created = { id: 'yeni', title: 'Yazlık', detail: 'Beşiktaş / İstanbul', phone: '05327654321' };
    const addresses = vi.fn().mockResolvedValueOnce([]).mockResolvedValue([created]);
    const checkout = fakeCheckout({ addresses });
    const onFormOpen = vi.fn();
    rendered = await render(card(checkout, 'address', onFormOpen));
    const { container } = rendered;

    expect(container.textContent).toContain('Yeni teslimat adresin');
    expect(onFormOpen).toHaveBeenLastCalledWith(true);

    await type(field(container, 'Adres başlığı'), 'Yazlık');
    await type(field(container, 'Ad Soyad'), 'Ayşe Yılmaz');
    await type(field(container, 'Cep Telefonu'), '0532 765 43 21');
    await type(field(container, 'T.C. Kimlik No'), '10000000146');
    await pick(selectField(container, 'İl'), '34');
    await pick(selectField(container, 'İlçe'), '342');
    await pick(selectField(container, 'Mahalle / Semt'), '3421');
    await type(textArea(container, 'Adres'), 'Deneme Sokak No 1');
    await click(button(container, 'Adresi kaydet'));

    expect(checkout.saveAddress).toHaveBeenCalledWith(
      expect.objectContaining({
        title: 'Yazlık',
        fullname: 'Ayşe Yılmaz',
        mobile_phone: '0532 765 43 21',
        identity_number: '10000000146',
        city_code: '34',
        city: 'İstanbul',
        town_code: '342',
        town: 'Beşiktaş',
        district_code: '3421',
        district: 'Levent',
        address: 'Deneme Sokak No 1',
      }),
    );
    // Liste yenilendi, yeni adres seçildi ve siparişe bağlandı; form kapandı, sohbet kutusu açıldı.
    expect(checkout.setAddress).toHaveBeenCalledWith('yeni');
    expect(onFormOpen).toHaveBeenLastCalledWith(false);
    expect(container.textContent).toContain('Siparişte 0532 *** ** 21 numarası kullanılsın mı?');
  });

  it('[Yeni adres ekle] formu açar, Vazgeç listeye döner; "Adreslerim" mağazanın adres sayfası', async () => {
    const onFormOpen = vi.fn();
    rendered = await render(card(fakeCheckout(), 'address', onFormOpen));
    const { container } = rendered;

    expect(container.querySelector<HTMLAnchorElement>('a.tc-cart-link')?.getAttribute('href')).toBe('/adres');
    await click(button(container, 'Yeni adres ekle'));
    expect(onFormOpen).toHaveBeenLastCalledWith(true);

    await click(button(container, 'Vazgeç'));
    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');
    expect(onFormOpen).toHaveBeenLastCalledWith(false);
  });

  it('form: zorunlular eksikse kaydedilmez; kurumsal → firma, vergi dairesi, vergi no; yabancı uyruk → T.C. no yok', async () => {
    const checkout = fakeCheckout({ addresses: vi.fn(async () => []) });
    rendered = await render(card(checkout));
    const { container } = rendered;

    await click(button(container, 'Adresi kaydet'));
    expect(checkout.saveAddress).not.toHaveBeenCalled();
    expect(container.textContent).toContain('Ad Soyad gerekli.');
    expect(container.textContent).toContain('İl seç.');

    expect(hasField(container, 'Firma adı')).toBe(false);
    await click(checkbox(container, 'Kurumsal fatura istiyorum'));
    expect(hasField(container, 'Firma adı')).toBe(true);
    expect([...selectField(container, 'Vergi dairesi').options].map((o) => o.textContent)).toContain('Kadıköy Vergi Dairesi');
    expect(hasField(container, 'Vergi no')).toBe(true);

    expect(hasField(container, 'T.C. Kimlik No')).toBe(true);
    await click(checkbox(container, 'T.C. uyruklu değilim'));
    expect(hasField(container, 'T.C. Kimlik No')).toBe(false);

    await type(field(container, 'Cep Telefonu'), '123');
    await click(button(container, 'Adresi kaydet'));
    expect(container.textContent).toContain('Cep telefonunu 05XX XXX XX XX biçiminde yaz.');
  });

  it('mağazanın alan hataları formda gösterilir (city_code → İl)', async () => {
    const checkout = fakeCheckout({
      addresses: vi.fn(async () => []),
      saveAddress: vi.fn(async () => ({ status: 'error' as const, message: null, errors: { city_code: 'Bu ile gönderim yok' } })),
    });
    rendered = await render(card(checkout));
    const { container } = rendered;

    await type(field(container, 'Adres başlığı'), 'Ev');
    await type(field(container, 'Ad Soyad'), 'Ayşe Yılmaz');
    await type(field(container, 'Cep Telefonu'), '05327654321');
    await click(checkbox(container, 'T.C. uyruklu değilim'));
    await pick(selectField(container, 'İl'), '6');
    await pick(selectField(container, 'İlçe'), '62');
    // Akyurt'ta mahalle listesi yok: alan yazı kutusu olur.
    await type(field(container, 'Mahalle / Semt'), 'Merkez');
    await type(textArea(container, 'Adres'), 'Deneme Sokak No 1');
    await click(button(container, 'Adresi kaydet'));

    expect(checkout.saveAddress).toHaveBeenCalledWith(expect.objectContaining({ district: 'Merkez', nationality: '1' }));
    expect(container.textContent).toContain('Bu ile gönderim yok');
    expect(checkout.setAddress).not.toHaveBeenCalled();
  });

  it('boş sepette Vazgeç önce sorar; "Evet, bırak" akışı kapatır', async () => {
    const onCancel = vi.fn();
    rendered = await render(
      <CheckoutCard
        checkout={fakeCheckout({}, { ...SUMMARY, lines: [] })}
        account={loggedIn()}
        startStep="summary"
        onStep={noop}
        onLogin={noop}
        onRegister={noop}
        onCancel={onCancel}
        onCartChanged={noop}
      />,
    );

    expect(rendered.container.textContent).toContain('Sepetin boş.');
    await click(button(rendered.container, 'Vazgeç'));
    expect(rendered.container.textContent).toContain('Sipariş hazırlığını bırakmak istediğine emin misin?');
    expect(onCancel).not.toHaveBeenCalled();
    await click(button(rendered.container, 'Evet, bırak'));
    expect(onCancel).toHaveBeenCalled();
  });

  it('her adımda "Geri" bir önceki adıma döner (ödeme → kargo → telefon → adres → özet)', async () => {
    const checkout = fakeCheckout();
    const steps: string[] = [];
    rendered = await render(
      <CheckoutCard checkout={checkout} account={loggedIn()} startStep="summary" onStep={(step) => steps.push(step)} onLogin={noop} onRegister={noop} onCancel={noop} onCartChanged={noop} />,
    );
    const { container } = rendered;

    // Özette Geri yok (ilk adım).
    expect(buttons(container, 'Geri')).toHaveLength(0);
    await click(button(container, 'Devam et'));
    await click(choice(container, 'Ev'));
    await click(button(container, 'Evet'));
    await click(choice(container, 'Aras Kargo'));
    await click(choice(container, 'Havale / EFT'));
    expect(container.textContent).toContain('Siparişi tamamla');

    await click(button(container, 'Geri'));
    expect(container.textContent).toContain('Ödeme yöntemini seç:');
    await click(button(container, 'Geri'));
    expect(container.textContent).toContain('Kargo seçeneğini seç:');
    await click(button(container, 'Geri'));
    expect(container.textContent).toContain('Siparişte 0532 *** ** 47 numarası kullanılsın mı?');
    await click(button(container, 'Geri'));
    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');
    await click(button(container, 'Geri'));
    expect(container.textContent).toContain('Kaban Mont');
    expect(steps.slice(-5)).toEqual(['payment', 'shipping', 'phone', 'address', 'summary']);

    // Geri dönülen adımdan yeniden ileri: farklı kargo seçilir, ödeme yeniden sorulur.
    await click(button(container, 'Devam et'));
    await click(choice(container, 'Ev'));
    await click(button(container, 'Evet'));
    await click(choice(container, 'Yurtiçi Kargo'));
    expect(checkout.setShipping).toHaveBeenLastCalledWith('7');
    expect(container.textContent).toContain('Ödeme yöntemini seç:');
  });

  it('telefonsuz adreste "Geri" kargodan adrese döner; adres bağlanamadıysa son adımdan adrese', async () => {
    const checkout = fakeCheckout({ addresses: vi.fn(async () => [{ ...ADDRESS, phone: null }]) });
    rendered = await render(card(checkout));
    const { container } = rendered;

    await click(choice(container, 'Ev'));
    expect(container.textContent).toContain('Kargo seçeneğini seç:');
    await click(button(container, 'Geri'));
    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');

    rendered.unmount();
    const unbound = fakeCheckout({ setAddress: vi.fn(async () => ({ ok: false as const, message: 'Hata' })), addresses: vi.fn(async () => [{ ...ADDRESS, phone: null }]) });
    rendered = await render(card(unbound));
    await click(choice(rendered.container, 'Ev'));
    expect(rendered.container.textContent).toContain('Ödeme sayfasında şu adresi seç');
    await click(button(rendered.container, 'Geri'));
    expect(rendered.container.textContent).toContain('Siparişin hangi adrese gelsin?');
  });

  it('kartta tek "Vazgeç" (altta); önce sorar, "Hayır, devam et" adımda bırakır; adres formunda formun Vazgeç’i listeye döner', async () => {
    const onCancel = vi.fn();
    rendered = await render(
      <CheckoutCard checkout={fakeCheckout()} account={loggedIn()} startStep="address" onStep={noop} onLogin={noop} onRegister={noop} onCancel={onCancel} onCartChanged={noop} />,
    );
    const { container } = rendered;

    await click(choice(container, 'Ev'));
    expect(buttons(container, 'Vazgeç')).toHaveLength(1);
    // Vazgeç adımın butonları arasında değil, kartın altında.
    expect(button(container, 'Vazgeç').closest('.tc-checkout-footer')).not.toBeNull();

    await click(button(container, 'Vazgeç'));
    expect(container.textContent).toContain('Sipariş hazırlığını bırakmak istediğine emin misin?');
    await click(button(container, 'Hayır, devam et'));
    expect(onCancel).not.toHaveBeenCalled();
    expect(container.textContent).toContain('Siparişte 0532 *** ** 47 numarası kullanılsın mı?');
    expect(container.textContent).not.toContain('emin misin');

    // Adres formu açıkken tek Vazgeç formunki: adres listesine döner, sipariş hazırlığı sürer.
    await click(button(container, 'Geri'));
    await click(button(container, 'Yeni adres ekle'));
    expect(buttons(container, 'Vazgeç')).toHaveLength(1);
    await click(button(container, 'Vazgeç'));
    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');
    expect(onCancel).not.toHaveBeenCalled();

    await click(button(container, 'Vazgeç'));
    await click(button(container, 'Evet, bırak'));
    expect(onCancel).toHaveBeenCalledTimes(1);
  });

  it('ödeme yönteminin alt seçenekleri (kapıda: nakit / kart) sorulur; seçilen ödeme sayfasına gider; Geri listeye döner', async () => {
    const payments: ChoiceList = {
      choices: [
        { id: '-1', label: 'Havale / EFT', detail: null },
        {
          id: '-3',
          label: 'Kapıda ödeme',
          detail: '+19,90 TL hizmet bedeli',
          options: [
            { id: '1', label: 'Nakit', preselected: true },
            { id: '2', label: 'Kredi kartı' },
          ],
        },
      ],
      message: null,
    };
    const checkout = fakeCheckout({ paymentMethods: vi.fn(async () => payments), addresses: vi.fn(async () => [{ ...ADDRESS, phone: null }]) });
    rendered = await render(card(checkout));
    const { container } = rendered;

    await click(choice(container, 'Ev'));
    await click(choice(container, 'Aras Kargo'));
    // Listede alt seçenekler görünür; basınca önce alt seçenek sorulur, yöntem henüz seçilmez.
    expect(choice(container, 'Kapıda ödeme').textContent).toContain('Nakit / Kredi kartı');
    await click(choice(container, 'Kapıda ödeme'));
    expect(container.textContent).toContain('Kapıda ödeme: nasıl ödeyeceksin?');
    expect(choice(container, 'Nakit').className).toContain('tc-choice-selected');
    expect(checkout.setPayment).not.toHaveBeenCalled();

    await click(button(container, 'Geri'));
    expect(container.textContent).toContain('Ödeme yöntemini seç:');
    await click(choice(container, 'Kapıda ödeme'));
    await click(choice(container, 'Kredi kartı'));

    expect(checkout.setPayment).toHaveBeenCalledWith('-3', '2');
    expect(container.querySelector('.tc-review')!.textContent).toContain('ÖdemeKapıda ödeme · Kredi kartı');

    // Alt seçeneksiz yöntem eskisi gibi tek adımda.
    await click(button(container, 'Geri'));
    await click(choice(container, 'Havale / EFT'));
    expect(checkout.setPayment).toHaveBeenLastCalledWith('-1');
    expect(container.querySelector('.tc-review')!.textContent).toContain('ÖdemeHavale / EFT');
    expect(container.querySelector('.tc-review')!.textContent).not.toContain('Kredi kartı');
  });

  it('adres butonunda ad soyad ve kısaltılmış açık adres; "Düzenle" formu mevcut değerlerle açar, address/save/{id} ile kaydeder', async () => {
    const listed = { ...ADDRESS, name: 'Ayşe Yılmaz', line: 'Moda Caddesi No 5…' };
    const current = {
      title: 'Ev', fullname: 'Ayşe Yılmaz', mobile_phone: '05321234547', identity_number: '10000000146', nationality: '0',
      city_code: '34', city: 'İstanbul', town_code: '341', town: 'Kadıköy', district_code: '3411', district: 'Moda',
      post_code: '34710', address: 'Moda Caddesi No 5 Daire 2', is_company_active: '0', country_code: 'TR',
    };
    const address = vi.fn(async () => current);
    const saveAddress = vi.fn(async () => ({ status: 'ok' as const, id: '11' }));
    const addresses = vi.fn().mockResolvedValueOnce([listed]).mockResolvedValue([{ ...listed, line: 'Moda Caddesi No 7' }]);
    const onFormOpen = vi.fn();
    const checkout = fakeCheckout({ address, saveAddress, addresses });
    rendered = await render(card(checkout, 'address', onFormOpen));
    const { container } = rendered;

    expect(choice(container, 'Ev').textContent).toBe('EvKadıköy / İstanbulAyşe YılmazModa Caddesi No 5…');
    await click(button(container, 'Düzenle'));
    expect(address).toHaveBeenCalledWith('11');
    expect(onFormOpen).toHaveBeenLastCalledWith(true);
    expect(container.textContent).toContain('Adresini düzenle');
    expect(field(container, 'Ad Soyad').value).toBe('Ayşe Yılmaz');
    expect(selectField(container, 'İl').value).toBe('34');
    expect(selectField(container, 'İlçe').value).toBe('341');
    expect(selectField(container, 'Mahalle / Semt').value).toBe('3411');
    expect(textArea(container, 'Adres').value).toBe('Moda Caddesi No 5 Daire 2');

    await type(textArea(container, 'Adres'), 'Moda Caddesi No 7');
    await click(button(container, 'Adresi kaydet'));

    expect(saveAddress).toHaveBeenCalledWith(expect.objectContaining({ fullname: 'Ayşe Yılmaz', address: 'Moda Caddesi No 7', city_code: '34', town_code: '341' }), '11');
    // Liste yenilendi; düzenlemeden sonra adres kendiliğinden seçilmez, müşteri seçer.
    expect(container.textContent).toContain('Adres güncellendi.');
    expect(choice(container, 'Ev').textContent).toContain('Moda Caddesi No 7');
    expect(checkout.setAddress).not.toHaveBeenCalled();
    expect(onFormOpen).toHaveBeenLastCalledWith(false);
  });

  it('düzenlenecek adres okunamazsa form açılmaz; "Geri dön" listeye', async () => {
    rendered = await render(card(fakeCheckout({ address: vi.fn(async () => null) })));
    const { container } = rendered;

    await click(button(container, 'Düzenle'));
    expect(container.textContent).toContain('Adresin bilgileri şu an okunamadı.');
    await click(button(container, 'Geri dön'));
    expect(container.textContent).toContain('Siparişin hangi adrese gelsin?');
  });

  it('girişsiz müşteriye giriş / üye ol; misafir ödeme sitede', async () => {
    const onLogin = vi.fn();
    rendered = await render(
      <CheckoutCard checkout={fakeCheckout()} account={fakeAccount()} startStep="summary" onStep={noop} onLogin={onLogin} onRegister={noop} onCancel={noop} onCartChanged={noop} />,
    );

    expect(rendered.container.textContent).toContain('Siparişi tamamlamak için giriş yapmalısın.');
    expect(rendered.container.textContent).toContain('Ödeme sayfasına git');
    await click(button(rendered.container, 'Giriş yap'));
    expect(onLogin).toHaveBeenCalled();
  });
});

// --- Sohbetin içinde (useFlows + WidgetChat), geliştirme platformu (sahte uçlar) ---

const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
type ChatReply = Record<string, unknown>;

function stubBackend(chat: (message: string) => ChatReply, welcome: unknown = { platform: 'json', products: [] }) {
  const calls: { url: string; body: string }[] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      calls.push({ url: String(url), body: typeof init?.body === 'string' ? init.body : '' });
      if (String(url).endsWith('/api/widget/recommendations')) return welcome === null ? json({}, 503) : json(welcome);
      if (String(url).endsWith('/api/widget/chat')) {
        const { message } = JSON.parse(String(init?.body)) as { message: string };
        return json({ conversation_id: 1, reply: 'Tamam.', products: [], actions: [], platform: 'json', ...chat(message) });
      }
      throw new Error(`Beklenmeyen istek: ${url}`);
    }),
  );
  return calls;
}

async function send(container: HTMLElement, message: string) {
  await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
  await click(button(container, 'Gönder'));
}

const EMPTY = { conversationId: null, messages: [], open: true, platform: null };

describe('sohbetin içinde akış', () => {
  it('girişli müşteriye karşılamada öneri servisinin 3 ürünü ve sebep etiketi', async () => {
    window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
    const card = (id: number, name: string) => ({ id, name, brand: 'Nehir', color: null, price: 899.9, stock: 1 });
    stubBackend(() => ({}), {
      source: 'profile',
      platform: 'json',
      products: [card(1, 'Kanvas Sırt Çantası'), card(2, 'Deri Omuz Çantası'), card(3, 'Hasır Şapka')],
      reasons: { 1: 'Sepetine eklemiştin', 2: 'İlgilendiğin kategoriden', 3: 'Mağazada çok bakılanlardan' },
    });
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    // 2026-11-24 (madde 15): açılış kısa ve sıcak, "sen" diliyle.
    expect(container.textContent).toContain('Merhaba Deneme! Bugün ne bakıyorsun? İlgini çekebilecek birkaç ürün:');
    expect([...container.querySelectorAll('.tc-card-reason')].map((e) => e.textContent)).toEqual([
      'Sepetine eklemiştin',
      'İlgilendiğin kategoriden',
      'Mağazada çok bakılanlardan',
    ]);
  });

  it('giriş formu açıkken sohbet kutusu kapalı; Vazgeç ile açılır', async () => {
    stubBackend(() => ({}));
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    const input = () => container.querySelector<HTMLInputElement>('.tc-input input')!;

    await click(button(container, 'Giriş yap'));
    expect(input().disabled).toBe(true);
    expect(input().placeholder).toBe('Bilgileri yukarıdaki forma yaz');
    expect(container.textContent).toContain('bu sırada sohbet kutusu kapalı');

    await click(button(container, 'Vazgeç'));
    expect(input().disabled).toBe(false);
    expect(container.textContent).toContain('Bu form kapandı.');
  });

  it('platform henüz bilinmiyorken (karşılama ulaşamadı) ilk mesaj "siparişi tamamla" sipariş kartını açar', async () => {
    window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
    stubBackend(
      (message) => (message === 'siparişi tamamla' ? { reply: 'Siparişini birlikte hazırlayalım.', actions: [{ type: 'start_checkout' }] } : {}),
      null,
    );
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'siparişi tamamla');

    expect(container.textContent).not.toContain('kullanılamıyor');
    expect(container.textContent).toContain('Sepetin boş.');
  });

  it('sipariş kartı açıkken serbest soru → "Siparişe devam edelim mi?"; Vazgeç kartı kapatır', async () => {
    window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
    window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: '780', variantId: null, quantity: 1 }]));
    stubBackend((message) => (message === 'siparişi tamamla' ? { reply: 'Siparişini birlikte hazırlayalım.', actions: [{ type: 'start_checkout' }] } : { reply: 'Kargo 2-3 günde gelir.' }));
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'siparişi tamamla');
    expect(container.textContent).toContain('Ürün 780');

    await send(container, 'kargo ne zaman gelir');
    expect(container.textContent).toContain('Kargo 2-3 günde gelir.');
    expect(container.textContent).toContain('Siparişe devam edelim mi?');
    expect(container.textContent).toContain('Bu adım kapandı.');

    await click(button(container, 'Vazgeç'));
    expect(container.textContent).toContain('sipariş hazırlığını bıraktım');
    expect(buttons(container, 'Devam et')).toHaveLength(0);
  });

  it('"bunu sepete ekle ve ödemeye geç": önce sepete eklenir, sonra sipariş kartı (ürün özette)', async () => {
    window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
    const card = { id: 5, name: 'Kaban Mont', brand: null, color: null, price: 799, stock: 1, external_id: '780', variants: [] };
    stubBackend(() => ({
      reply: 'Kaban Mont sepetine ekleniyor.',
      products: [card],
      actions: [
        { type: 'cart_add', product_id: 5, variant_id: null, quantity: 1 },
        { type: 'start_checkout' },
      ],
    }));
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'bunu sepete ekle ve ödemeye geç');
    await flush();

    // 2026-11-23 gece: ürün ve seçeneklerle, ardından mağazanın güncel sepeti.
    expect(container.textContent).toContain('Sepete eklendi: Kaban Mont ×1');
    expect(container.textContent).toContain('Sepetinde 1 ürün var.');
    expect(container.textContent).toContain('Siparişini birlikte hazırlayalım.');
    expect(container.textContent).toContain('Ürün 780');
  });
});

// --- Sipariş hazırlığının sonu (2026-11-23): [Siparişi tamamla] → ödeme sayfası; akış tamamlandı, kart açılmaz ---

describe('sipariş hazırlığının tamamlanması', () => {
  const count = (container: HTMLElement, text: string) => [...container.querySelectorAll('.tc-message')].filter((m) => m.textContent === text).length;

  async function reloadChat(): Promise<HTMLElement> {
    rendered?.unmount();
    rendered = await render(<WidgetChat config={CONFIG} initialSession={loadSession(CONFIG.storeKey)} />);
    await flush();
    return rendered.container;
  }

  afterEach(() => {
    window.location.hash = '';
  });

  it('[Siparişi tamamla]: kart kapanır, tek mesaj; ödeme sayfasında (sayfa değişince) kart yeniden açılmaz, mesajlar çoğalmaz', async () => {
    window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
    window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: '780', variantId: null, quantity: 1 }]));
    stubBackend((message) => (message === 'siparişi tamamla' ? { reply: 'Siparişini birlikte hazırlayalım.', actions: [{ type: 'start_checkout' }] } : {}));
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    let container = rendered.container;
    const choiceButton = (label: string) => [...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith(label))!;

    await send(container, 'siparişi tamamla');
    await click(button(container, 'Devam et'));
    await click(choiceButton('Ev'));
    await click(button(container, 'Evet'));
    await click(choiceButton('Aras Kargo'));
    await click(choiceButton('Havale / EFT'));
    await click(button(container, 'Siparişi tamamla'));

    expect(navigation.go).toHaveBeenCalledWith('#siparis');
    expect(count(container, ORDER_PAGE_TEXT)).toBe(1);
    expect(buttons(container, 'Siparişi tamamla')).toHaveLength(0);
    expect(container.querySelector('.tc-choice')).toBeNull();
    expect(container.textContent).not.toContain('Bu adım kapandı.');
    // Oturumda kart "tamamlandı" olarak kalır.
    const stored = loadSession(CONFIG.storeKey)!;
    expect(stored.messages.find((m) => m.flow?.type === 'checkout')?.flow).toMatchObject({ type: 'checkout', done: true, completed: true });
    const before = stored.messages.length;

    // Ödeme sayfası açıldı (geliştirmede #siparis): aynı sohbet, kart yok, mesajlar bir kez.
    window.location.hash = '#siparis';
    container = await reloadChat();
    expect(count(container, ORDER_PAGE_TEXT)).toBe(1);
    expect(count(container, 'Siparişini birlikte hazırlayalım.')).toBe(1);
    expect(container.querySelector('.tc-choice')).toBeNull();
    expect(container.querySelectorAll('.tc-message')).toHaveLength(before);

    // Bir sayfa geçişi daha: yine çoğalmaz.
    container = await reloadChat();
    expect(container.querySelectorAll('.tc-message')).toHaveLength(before);
  });

  it('müşteri ödeme sayfasına sitenin bağlantısıyla geçti: açık kart tamamlanmış sayılır, tek mesaj, kart açılmaz', async () => {
    window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
    stubBackend(() => ({}));
    window.location.hash = '#siparis';
    const session = {
      conversationId: 1,
      open: true,
      platform: 'json',
      messages: [
        { id: 'm-a', role: 'user' as const, content: 'siparişi tamamla' },
        { id: 'm-b', role: 'assistant' as const, content: 'Siparişini birlikte hazırlayalım.', flow: { type: 'checkout' as const, step: 'payment' as const } },
      ],
    };
    rendered = await render(<WidgetChat config={CONFIG} initialSession={session} />);
    let container = rendered.container;

    expect(count(container, ORDER_PAGE_TEXT)).toBe(1);
    expect(container.querySelector('.tc-choice')).toBeNull();
    expect(container.textContent).not.toContain('Siparişin hangi adrese gelsin?');

    container = await reloadChat();
    expect(count(container, ORDER_PAGE_TEXT)).toBe(1);
    expect(container.querySelectorAll('.tc-message')).toHaveLength(3);
  });

  it('ödeme sayfası dışında oturumdan gelen açık kart eskisi gibi sürer (adresten)', async () => {
    window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
    stubBackend(() => ({}));
    const session = {
      conversationId: 1,
      open: true,
      platform: 'json',
      messages: [{ id: 'm-b', role: 'assistant' as const, content: 'Siparişini birlikte hazırlayalım.', flow: { type: 'checkout' as const, step: 'payment' as const } }],
    };
    rendered = await render(<WidgetChat config={CONFIG} initialSession={session} />);

    expect(rendered.container.textContent).toContain('Siparişin hangi adrese gelsin?');
    expect(count(rendered.container, ORDER_PAGE_TEXT)).toBe(0);
  });

  it('sepet listesinden sipariş kartı açılınca liste canlı kalmaz: ürünler iki kez görünmez, ikinci kart açılmaz', async () => {
    window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
    window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: '780', variantId: null, quantity: 1 }]));
    stubBackend(() => ({ reply: 'Sepetin:', actions: [{ type: 'get_cart' }] }));
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;

    await send(container, 'sepetimde ne var');
    expect(container.querySelectorAll('.tc-cart-list')).toHaveLength(1);
    await click(button(container, 'Siparişi tamamla'));

    expect(container.textContent).toContain('Siparişini birlikte hazırlayalım.');
    expect(container.querySelectorAll('.tc-cart-list')).toHaveLength(0);
    expect(buttons(container, 'Siparişi tamamla')).toHaveLength(0);
    expect(count(container, 'Siparişini birlikte hazırlayalım.')).toBe(1);
  });
});

