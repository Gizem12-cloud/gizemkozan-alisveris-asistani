import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createTsoftAccount, loginResultOf, parseRegistrationSchema, registerResultOf } from '../../src/widget/platforms/tsoft/account';

// T-Soft hesap adaptörü (Tur A). Biçimler demo mağazanın tema JS'inden (2026-10-21 salt okuma araştırması):
// giriş common.js → components.login, kayıt block/customer-register.js, doğrulama _customer-activation-popup.js.
// Hiçbir test mağazaya gitmez: fetch sahte.

const g = globalThis as unknown as Record<string, unknown>;
const PAGE_GLOBALS = ['MEMBER_INFO', 'CSRF_TOKEN', 'PAGE_LINK', 'LANGUAGE', 'getEndpoint'];

// Kayıt snippet'inin (GET /api/storefront/snippet/_customer-activation-popup?include=customer-register) kısaltılmış
// hâli: demo mağazadaki alanlar ve onay ayarları. Snippet iki dal taşıyor — include == 'cart' ? {sepet dalı} :
// (… || {kayıt dalı}); demo mağazada ikisi aynı (2026-10-21 GET ile doğrulandı).
const REGISTER_DATA = `{"CUSTOMER_FIELDS":[
    {"ID":"1","TITLE":"Ad","KEY":"name","TYPE":"INPUT","IS_REQUIRED":"1","OPTIONS":[],"CONFIG":null,"SIZE":"6","INPUT_TYPE":"text"},
    {"ID":"2","TITLE":"Soyad","KEY":"surname","TYPE":"INPUT","IS_REQUIRED":"1","OPTIONS":[],"CONFIG":null,"SIZE":"6","INPUT_TYPE":"text"},
    {"ID":"11","TITLE":"Cep Telefonu","KEY":"mobile_phone","TYPE":"","IS_REQUIRED":"0","OPTIONS":[],"CONFIG":null,"SIZE":"6","INPUT_TYPE":"tel"},
    {"ID":"13","TITLE":"E-Mail","KEY":"email","TYPE":"","IS_REQUIRED":"1","OPTIONS":[],"CONFIG":null,"SIZE":"6","INPUT_TYPE":"email"},
    {"ID":"14","TITLE":"\\u015eifre","KEY":"password","TYPE":"","IS_REQUIRED":"1","OPTIONS":[],"CONFIG":null,"SIZE":"12","INPUT_TYPE":"password"},
    {"ID":"104","TITLE":"Eposta Bildirim","KEY":"mail_notify","TYPE":"","IS_REQUIRED":"0","OPTIONS":[],"CONFIG":null,"SIZE":"4","INPUT_TYPE":"checkbox"},
    {"ID":"105","TITLE":"SMS Bildirim","KEY":"sms_notify","TYPE":"","IS_REQUIRED":"0","OPTIONS":[],"CONFIG":null,"SIZE":"4","INPUT_TYPE":"checkbox"},
    {"ID":"106","TITLE":"Telefon Arama Bildirim","KEY":"phone_notify","TYPE":"","IS_REQUIRED":"0","OPTIONS":[],"CONFIG":null,"SIZE":"4","INPUT_TYPE":"checkbox"}
  ],"FOREIGN_IDENTITY_NUMBER_VERIFICATION":0,
  "PHONE_CONTRACT_URL":"\\/srv\\/service\\/content\\/get-setting\\/TelefonTicariOnayMetni",
  "EMAIL_CONTRACT_URL":"\\/srv\\/service\\/content\\/get-setting\\/EmailTicariOnayMetni",
  "SMS_CONTRACT_URL":"\\/srv\\/service\\/content\\/get-setting\\/SmsTicariOnayMetni",
  "MEMBERSHIP_URL":"\\/srv\\/service\\/content\\/get-setting\\/UyelikSozlesmesi",
  "DISPLAY_PRIVACY":true,"DISPLAY_KVKK":true,
  "KVKK_URL":"\\/srv\\/service\\/content\\/get-setting\\/KvkkMesaj",
  "GOOGLE_RECAPTCHA_ENABLED":false}`;

function snippet(cartData: string, registerData: string): string {
  return `<div class="modal"></div><script>
  const include = 'customer-register';
  TRANSLATES[include] = TRANSLATES[include] || {"password":"\\u015eifre","password_difficulty_desc":"\\u015eifreniz <span class='text-body'>en az 8 karakter<\\/span> olmal\\u0131. <span class='text-body'>1 b\\u00fcy\\u00fck harf, 1 k\\u00fc\\u00e7\\u00fck harf, rakam<\\/span> ve <span class='text-body'>\\u00f6zel karakter (.#?!@$%^&amp;*-)<\\/span> i\\u00e7ermelidir."};
  SNIPPET_DATA[include] = include == 'cart' ? ${cartData} : (SNIPPET_DATA[include] || ${registerData});
</script>`;
}

const SNIPPET = snippet(REGISTER_DATA, REGISTER_DATA);

function response(body: unknown, status = 200, contentType = 'text/html; charset=UTF-8'): Response {
  return new Response(typeof body === 'string' ? body : JSON.stringify(body), { status, headers: { 'Content-Type': contentType } });
}

function mockFetch(...results: Response[]) {
  const fetchMock = vi.fn();
  for (const result of results) fetchMock.mockResolvedValueOnce(result);
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

function call(fetchMock: ReturnType<typeof vi.fn>, index: number): [string, RequestInit] {
  return fetchMock.mock.calls[index] as unknown as [string, RequestInit];
}

beforeEach(() => {
  g.PAGE_LINK = { LOGIN: 'uye-girisi-sayfasi', REGISTER: 'uye-kayit', CUSTOMER_PASSWORD_REMINDER: 'uye-sifre-hatirlat', ORDER: 'order' };
});

afterEach(() => {
  for (const name of PAGE_GLOBALS) delete g[name];
  vi.unstubAllGlobals();
});

describe('T-Soft hesabı — oturum', () => {
  it('girişli müşteriyi ve adını sayfadaki üye bilgisinden okur', () => {
    g.MEMBER_INFO = { ID: '1234', FIRST_NAME: ' Ayşe ', LAST_NAME: 'Yılmaz', MAIL: 'ayse@example.com' };
    expect(createTsoftAccount().session()).toEqual({ loggedIn: true, firstName: 'Ayşe' });
  });

  it('girişsizken (ID 0) ad dönmez', () => {
    g.MEMBER_INFO = { ID: 0, FIRST_NAME: '' };
    expect(createTsoftAccount().session()).toEqual({ loggedIn: false, firstName: null });
  });

  it('sayfada üye bilgisi yoksa girişsiz sayılır', () => {
    expect(createTsoftAccount().session()).toEqual({ loggedIn: false, firstName: null });
  });

  it('şifremi unuttum, giriş ve kayıt sayfaları temanın sayfa bağlantılarından', () => {
    const account = createTsoftAccount();
    expect(account.passwordResetUrl()).toBe('/uye-sifre-hatirlat');
    expect(account.loginPageUrl()).toBe('/uye-girisi-sayfasi');
    expect(account.registerPageUrl()).toBe('/uye-kayit');
  });
});

describe('T-Soft hesabı — giriş', () => {
  it('e-postayla girişi mağazanın kendi ucuna gönderir; şifre sadece form alanında; "beni hatırla" gönderilmez', async () => {
    const fetchMock = mockFetch(response({ status: 1, customer_id: 55, customer_first_name: 'Ayşe' }));

    const result = await createTsoftAccount().login({ method: 'email', identifier: ' ayse@example.com ', password: 'Gizli.123', remember: false });

    expect(result).toEqual({ status: 'ok' });
    const [url, init] = call(fetchMock, 0);
    // encodeURIComponent: "+", "#", "/" gibi karakterler adresi bozmasın (inceleme, 2026-10-21).
    expect(url).toBe('/srv/customer/signin/email/ayse%40example.com?language=tr');
    expect(init.method).toBe('POST');
    expect(init.credentials).toBe('same-origin');
    const body = init.body as FormData;
    expect(body.get('password')).toBe('Gizli.123');
    expect([...body.keys()]).toEqual(['password']);
  });

  it('müşteri "Beni hatırla"yı işaretlerse remember=1 gider', async () => {
    const fetchMock = mockFetch(response({ status: 1 }));

    await createTsoftAccount().login({ method: 'email', identifier: 'a@b.com', password: 'x', remember: true });

    expect((call(fetchMock, 0)[1].body as FormData).get('remember')).toBe('1');
  });

  it('e-postadaki "+" ve "#" adres parçası olarak kodlanır', async () => {
    const fetchMock = mockFetch(response({ status: 1 }));

    await createTsoftAccount().login({ method: 'email', identifier: 'ayse+test#1@ornek.com', password: 'x', remember: false });

    expect(call(fetchMock, 0)[0]).toBe('/srv/customer/signin/email/ayse%2Btest%231%40ornek.com?language=tr');
  });

  it('telefonla girişte sadece rakamlar (başındaki 0 atılır) adrese yazılır', async () => {
    const fetchMock = mockFetch(response({ status: 1 }));

    await createTsoftAccount().login({ method: 'phone', identifier: '0532 123 45 67', password: 'x', remember: false });

    expect(call(fetchMock, 0)[0]).toBe('/srv/customer/signin/phone/5321234567?language=tr');
  });

  it('temanın adres üreticisi varsa onu kullanır', async () => {
    g.getEndpoint = (key: string, params: string) => `/onek/${key}/${params}?language=tr`;
    const fetchMock = mockFetch(response({ status: 1 }));

    await createTsoftAccount().login({ method: 'email', identifier: 'a@b.com', password: 'x', remember: false });

    expect(call(fetchMock, 0)[0]).toBe('/onek/LOGIN/email/a%40b.com?language=tr');
  });

  it('hatalı girişte mağazanın mesajını döner', async () => {
    mockFetch(response({ status: 0, statusText: 'E-posta adresi veya şifre hatalı.', field: 'password' }));

    const result = await createTsoftAccount().login({ method: 'email', identifier: 'a@b.com', password: 'x', remember: false });

    expect(result).toEqual({ status: 'error', message: 'E-posta adresi veya şifre hatalı.' });
  });

  it('captcha, iki aşamalı giriş, şifre değişikliği ve çok deneme sitenin giriş sayfasına yönlendirir', () => {
    for (const [status, body] of [
      [200, { status: 0, field: 'security_code', statusText: 'Güvenlik kodunu giriniz' }],
      [200, { status: 0, field: 'g-recaptcha-response' }],
      [200, { two_factor: true, two_factor_sent: true }],
      [200, { password_change: true }],
      [429, { message: 'Too Many Attempts.' }],
    ] as const) {
      const result = loginResultOf(status, body);
      expect(result.status).toBe('site');
      expect(result).toMatchObject({ url: '/uye-girisi-sayfasi' });
    }
  });

  it('ağ hatasında genel hata mesajı', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('ağ yok')));

    const result = await createTsoftAccount().login({ method: 'email', identifier: 'a@b.com', password: 'x', remember: false });

    expect(result.status).toBe('error');
  });
});

describe('T-Soft hesabı — kayıt şeması', () => {
  it('alanları, zorunlulukları ve onayları mağazanın şemasından kurar; hiçbir onay önceden işaretli değil', () => {
    const schema = parseRegistrationSchema(SNIPPET);

    expect(schema?.fields.map((f) => [f.name, f.label, f.type, f.required])).toEqual([
      ['name', 'Ad', 'text', true],
      ['surname', 'Soyad', 'text', true],
      ['mobile_phone', 'Cep Telefonu', 'tel', false],
      ['email', 'E-Mail', 'email', true],
      ['password', 'Şifre', 'password', true],
    ]);
    expect(schema?.consents.map((c) => [c.name, c.group, c.required, c.textKey])).toEqual([
      ['mail_notify', 'contact', false, '/srv/service/content/get-setting/EmailTicariOnayMetni'],
      ['sms_notify', 'contact', false, '/srv/service/content/get-setting/SmsTicariOnayMetni'],
      ['phone_notify', 'contact', false, '/srv/service/content/get-setting/TelefonTicariOnayMetni'],
      ['privacy', 'agreement', true, '/srv/service/content/get-setting/UyelikSozlesmesi'],
      ['kvkk', 'agreement', true, '/srv/service/content/get-setting/KvkkMesaj'],
    ]);
  });

  it('şifre kuralı temanın ölçeri, açıklaması snippet’in çevirisi', () => {
    const rule = parseRegistrationSchema(SNIPPET)?.passwordRule;

    expect(rule).toMatchObject({ minLength: 8, lower: true, upper: true, digit: true, specials: '.#?!@$%^&*-' });
    expect(rule?.hint).toContain('en az 8 karakter');
    expect(rule?.hint).not.toContain('<span');
  });

  it('zorunlu bir alan desteklenmeyen türdeyse (seçim kutusu) şema kurulmaz → sitenin kayıt sayfası', () => {
    const withSelect = REGISTER_DATA.replace(
      '{"ID":"1","TITLE":"Ad"',
      '{"ID":"9","TITLE":"Cinsiyet","KEY":"gender","TYPE":"SELECT","IS_REQUIRED":"1","OPTIONS":[{"value":"1"}],"INPUT_TYPE":"select"},{"ID":"1","TITLE":"Ad"',
    );
    expect(parseRegistrationSchema(snippet(withSelect, withSelect))).toBeNull();
  });

  it('isteğe bağlı desteklenmeyen alan atlanır', () => {
    const withOptional = REGISTER_DATA.replace(
      '{"ID":"1","TITLE":"Ad"',
      '{"ID":"9","TITLE":"Doğum Tarihi","KEY":"birth_date","TYPE":"DATE","IS_REQUIRED":"0","OPTIONS":[],"INPUT_TYPE":"date"},{"ID":"1","TITLE":"Ad"',
    );
    const schema = parseRegistrationSchema(snippet(withOptional, withOptional));
    expect(schema?.fields.map((f) => f.name)).toEqual(['name', 'surname', 'mobile_phone', 'email', 'password']);
  });

  it('temanın kullandığı kayıt dalını okur (sepet dalını değil)', () => {
    // Dallar farklı olsa da include = customer-register → ikinci dal (inceleme, 2026-10-21).
    const cartData = '{"CUSTOMER_FIELDS":[{"ID":"99","TITLE":"Sepet Alanı","KEY":"cart_only","TYPE":"INPUT","IS_REQUIRED":"1","INPUT_TYPE":"text"},{"ID":"13","TITLE":"E-Posta","KEY":"email","TYPE":"","IS_REQUIRED":"1","INPUT_TYPE":"email"},{"ID":"14","TITLE":"Şifre","KEY":"password","TYPE":"","IS_REQUIRED":"1","INPUT_TYPE":"password"}],"DISPLAY_PRIVACY":true}';
    const registerData = '{"CUSTOMER_FIELDS":[{"ID":"1","TITLE":"Ad","KEY":"name","TYPE":"INPUT","IS_REQUIRED":"1","INPUT_TYPE":"text"},{"ID":"13","TITLE":"E-Posta","KEY":"email","TYPE":"","IS_REQUIRED":"1","INPUT_TYPE":"email"},{"ID":"14","TITLE":"Şifre","KEY":"password","TYPE":"","IS_REQUIRED":"1","INPUT_TYPE":"password"}],"DISPLAY_KVKK":true,"KVKK_URL":"\\/srv\\/service\\/content\\/get-setting\\/KvkkMesaj"}';

    const schema = parseRegistrationSchema(snippet(cartData, registerData));

    expect(schema?.fields.map((f) => f.name)).toEqual(['name', 'email', 'password']);
    expect(schema?.consents.map((c) => c.name)).toEqual(['kvkk']);
  });

  it('şema bulunamazsa null', () => {
    expect(parseRegistrationSchema('<html>bakım</html>')).toBeNull();
  });

  it('şemayı kayıt snippet’inden GET ile okur', async () => {
    const fetchMock = mockFetch(response(SNIPPET));

    const schema = await createTsoftAccount().registrationSchema();

    expect(schema?.fields).toHaveLength(5);
    const [url, init] = call(fetchMock, 0);
    expect(url).toBe('/api/storefront/snippet/_customer-activation-popup?include=customer-register&language=tr');
    expect(init.method).toBe('GET');
  });
});

describe('T-Soft hesabı — kayıt ve doğrulama', () => {
  const VALUES = { name: 'Ayşe', surname: 'Yılmaz', mobile_phone: '0532 123 45 67', email: 'ayse@example.com', password: 'Gizli.123' };

  it('temanın alanlarını gönderir: password_again, sadece işaretli onaylar, csrf-token, telefon rakamları', async () => {
    g.CSRF_TOKEN = 'sayfa-csrf';
    const fetchMock = mockFetch(response({ status: 2, statusText: 'Üyeliğiniz oluşturuldu' }));

    const result = await createTsoftAccount().register({
      values: VALUES,
      consents: { privacy: true, kvkk: true, mail_notify: true, sms_notify: false },
    });

    expect(result).toEqual({ status: 'ok' });
    const [url, init] = call(fetchMock, 0);
    expect(url).toBe('/srv/service/customer/save/?language=tr');
    expect(init.method).toBe('POST');
    expect(init.credentials).toBe('same-origin');
    const body = init.body as FormData;
    expect(Object.fromEntries(body.entries())).toEqual({
      name: 'Ayşe',
      surname: 'Yılmaz',
      mobile_phone: '5321234567',
      email: 'ayse@example.com',
      password: 'Gizli.123',
      password_again: 'Gizli.123',
      privacy: '1',
      kvkk: '1',
      mail_notify: '1',
      iso_code: 'tr',
      'csrf-token': 'sayfa-csrf',
    });
  });

  it('SMS kodu istenirse önce kodu kontrol eder, sonra formu sms_code ile tekrar gönderir', async () => {
    const fetchMock = mockFetch(
      response({ status: 4, statusText: 'Telefonunuza gönderilen kodu giriniz' }),
      response({ status: 1 }),
      response({ status: 2 }),
    );
    const account = createTsoftAccount();

    const first = await account.register({ values: VALUES, consents: { privacy: true, kvkk: true } });
    expect(first).toEqual({ status: 'verify', kind: 'sms', message: 'Telefonunuza gönderilen kodu giriniz' });

    const second = await account.verify(' 123 456 ');
    expect(second).toEqual({ status: 'ok' });

    expect(call(fetchMock, 1)[0]).toBe('/srv/service/customer/check-sms-code/123456?language=tr');
    const resent = call(fetchMock, 2)[1].body as FormData;
    expect(resent.get('sms_code')).toBe('123456');
    expect(resent.get('email')).toBe('ayse@example.com');
    expect(resent.get('password')).toBe('Gizli.123');
  });

  it('yanlış SMS kodunda doğrulama adımında kalır, form tekrar gönderilmez', async () => {
    const fetchMock = mockFetch(response({ status: 4 }), response({ status: 0, statusText: 'Kod hatalı' }));
    const account = createTsoftAccount();

    await account.register({ values: VALUES, consents: { privacy: true, kvkk: true } });
    const result = await account.verify('000000');

    expect(result).toEqual({ status: 'verify', kind: 'sms', message: 'Kod hatalı' });
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it('tek kullanımlık kod (otp-sent) ve e-posta doğrulaması aynı formu kodla tekrar gönderir', async () => {
    const fetchMock = mockFetch(
      response({ status: 1, field: 'otp-sent' }),
      response({ status: 2 }),
      response({ status: 1, field: 'email-verification' }),
      response({ status: 2 }),
    );

    const otp = createTsoftAccount();
    expect(await otp.register({ values: VALUES, consents: { privacy: true, kvkk: true } })).toMatchObject({ status: 'verify', kind: 'otp' });
    expect(await otp.verify('4321')).toEqual({ status: 'ok' });
    expect((call(fetchMock, 1)[1].body as FormData).get('otp')).toBe('4321');

    const email = createTsoftAccount();
    expect(await email.register({ values: VALUES, consents: { privacy: true, kvkk: true } })).toMatchObject({ status: 'verify', kind: 'email' });
    expect(await email.verify('9999')).toEqual({ status: 'ok' });
    expect((call(fetchMock, 3)[1].body as FormData).get('email-verification-code')).toBe('9999');
  });

  it('başarı ya da iptalden sonra bekleyen kayıt hafızada kalmaz', async () => {
    mockFetch(response({ status: 4 }));
    const account = createTsoftAccount();

    await account.register({ values: VALUES, consents: { privacy: true, kvkk: true } });
    account.cancelRegistration();

    expect(await account.verify('123456')).toMatchObject({ status: 'error' });
  });

  it('cevap dalları: alan hatası, captcha, kod süresi doldu', () => {
    expect(registerResultOf(200, { status: 0, field: 'email', statusText: 'Bu e-posta kayıtlı' }, null)).toEqual({
      status: 'error',
      message: 'Bu e-posta kayıtlı',
      field: 'email',
    });
    expect(registerResultOf(200, { status: 0, field: 'security_code' }, null)).toMatchObject({ status: 'site', url: '/uye-kayit' });
    expect(registerResultOf(200, { status: 0, field: 'otp-expired', statusText: 'Süre doldu' }, 'otp')).toEqual({
      status: 'verify',
      kind: 'otp',
      message: 'Süre doldu',
    });
    expect(registerResultOf(429, null, null)).toMatchObject({ status: 'site' });
  });
});

describe('T-Soft hesabı — onay metinleri', () => {
  it('metni temanın içerik ucundan okur, HTML’i düz metne çevirir', async () => {
    mockFetch(response('<p><strong>Üyelik Hakkında</strong><br>Mağazamıza üye olmak için…</p><p>İkinci paragraf.</p>'));

    const text = await createTsoftAccount().agreementText('/srv/service/content/get-setting/UyelikSozlesmesi');

    expect(text).toBe('Üyelik Hakkında\nMağazamıza üye olmak için…\nİkinci paragraf.');
  });

  it('içerik ucu dışındaki ya da başka siteye giden adresi okumaz', async () => {
    const fetchMock = mockFetch();
    const account = createTsoftAccount();

    expect(await account.agreementText('https://kotu.example/metin')).toBeNull();
    expect(await account.agreementText('/srv/service/cart/load')).toBeNull();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('boş metin null (sitede boş bırakılmış sözleşme)', async () => {
    mockFetch(response(''));
    expect(await createTsoftAccount().agreementText('/srv/service/content/get-setting/SatisSozlesmesi')).toBeNull();
  });
});
