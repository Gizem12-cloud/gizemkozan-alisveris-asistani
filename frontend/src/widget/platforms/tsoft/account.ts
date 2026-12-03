import type {
  AccountAdapter,
  Consent,
  FieldType,
  LoginResult,
  PasswordRule,
  RegisterField,
  RegisterResult,
  RegisterSchema,
  Session,
  SiteStep,
  VerificationKind,
} from '../../account/types';
import {
  endpointUrl,
  extractJsonObject,
  fieldOf,
  htmlToText,
  isCaptchaField,
  isRecord,
  pageLink,
  phoneDigits,
  readGlobal,
  sameOriginPath,
  statusTextOf,
  storeRequest,
} from './common';

// T-Soft hesap adaptörü (Tur A). Uçlar ve alanlar temanın kendi JS'inden (demo mağaza, tema v4, 2026-10-21 salt
// okuma araştırması — KARARLAR.md → "Sohbetten sipariş akışı"): giriş common.js → components.login, kayıt
// block/customer-register.js, doğrulama snippets/_customer-activation-popup.js, kayıt şeması aynı snippet'in
// SNIPPET_DATA['customer-register'].CUSTOMER_FIELDS'i. Şifre ve doğrulama kodu sadece mağazanın ucuna gider.

declare const MEMBER_INFO: unknown;
declare const CSRF_TOKEN: unknown;

const LOGIN_FAILED = 'Giriş yapılamadı, birazdan tekrar dener misin?';
const REGISTER_FAILED = 'Üyelik oluşturulamadı, birazdan tekrar dener misin?';
const SITE_LOGIN = 'Bu adım sitenin giriş sayfasında yapılıyor.';
const SITE_REGISTER = 'Bu adım sitenin üyelik sayfasında yapılıyor.';
const TOO_MANY = 'Çok fazla deneme yapıldı; biraz bekleyip tekrar dene ya da sitenin giriş sayfasını kullan.';
const CODE_INVALID = 'Kod doğrulanamadı; kontrol edip tekrar dener misin?';

// Temanın şifre ölçeri (common.js → password-difficulty): en az 8 karakter, küçük harf, büyük harf, rakam, özel karakter.
const PASSWORD_SPECIALS = '.#?!@$%^&*-';

// Onay metinleri sadece temanın içerik ucundan okunur.
const AGREEMENT_PATH = '/srv/service/content/get-setting/';

type PendingRegistration = { form: FormData; kind: VerificationKind | null };

export function createTsoftAccount(): AccountAdapter {
  // Doğrulama adımı için bekleyen kayıt formu (şifre dahil): sadece hafızada; başarı, iptal ya da sayfa değişince
  // silinir. sessionStorage'a yazılmaz.
  let pending: PendingRegistration | null = null;

  async function submitRegistration(extra: Record<string, string> = {}): Promise<RegisterResult> {
    if (pending === null) return { status: 'error', message: REGISTER_FAILED, field: null };

    const form = copyForm(pending.form);
    for (const [name, value] of Object.entries(extra)) form.set(name, value);

    const response = await storeRequest('POST', endpointUrl('REGISTER', '/srv/service/customer/save/'), form);
    const result = registerResult(response, pending.kind);

    if (result.status === 'verify') pending.kind = result.kind;
    if (result.status === 'ok' || result.status === 'site') pending = null;

    return result;
  }

  return {
    session: readSession,

    loginMethods: () => ['email', 'phone'],

    async login({ method, identifier, password, remember }) {
      const value = method === 'phone' ? phoneDigits(identifier) : identifier.trim();
      const form = new FormData();
      form.append('password', password);
      // Temanın formunda "remember" önceden işaretli; widget'ta müşteri işaretlerse gönderilir.
      if (remember) form.append('remember', '1');

      // Tema: getEndpoint('LOGIN', `${type}/${encodeURI(value)}`) — e-posta / telefon adresin içinde. Widget
      // encodeURIComponent kullanır ("+", "#", "/" gibi karakterler adresi bozmasın).
      const response = await storeRequest('POST', endpointUrl('LOGIN', '/srv/customer/signin/', `${method}/${encodeURIComponent(value)}`), form);
      return loginResult(response);
    },

    async registrationSchema() {
      const response = await storeRequest(
        'GET',
        endpointUrl('SNIPPET', '/api/storefront/snippet/', '_customer-activation-popup?include=customer-register'),
      );
      return response !== null && typeof response.body === 'string' ? parseRegistrationSchema(response.body) : null;
    },

    async register({ values, consents }) {
      pending = { form: registrationForm(values, consents), kind: null };
      return submitRegistration();
    },

    async verify(code) {
      const trimmed = code.replace(/\s/g, '');
      if (pending === null || pending.kind === null) return { status: 'error', message: REGISTER_FAILED, field: null };

      switch (pending.kind) {
        case 'sms': {
          // Önce kod kontrol edilir, sonra form sms_code ile tekrar gönderilir (temanın smsCodeActivation'ı).
          const check = await storeRequest('POST', endpointUrl('CHECK_SMS_CODE', '/srv/service/customer/check-sms-code/', encodeURIComponent(trimmed)));
          if (check === null || !isRecord(check.body) || Number(check.body.status) === 0) {
            return { status: 'verify', kind: 'sms', message: statusTextOf(check?.body) ?? CODE_INVALID };
          }
          return submitRegistration({ sms_code: trimmed });
        }
        case 'otp':
          return submitRegistration({ otp: trimmed });
        case 'email':
          return submitRegistration({ 'email-verification-code': trimmed });
      }
    },

    async resendCode() {
      // Tema: kodsuz tekrar gönderim yeni kod ister.
      return submitRegistration();
    },

    cancelRegistration() {
      pending = null;
    },

    async agreementText(textKey) {
      const path = sameOriginPath(textKey);
      if (path === null || !path.startsWith(AGREEMENT_PATH)) return null;

      const response = await storeRequest('GET', path);
      if (response === null || response.httpStatus >= 400 || typeof response.body !== 'string') return null;

      const text = htmlToText(response.body);
      return text !== '' ? text : null;
    },

    passwordResetUrl: () => pageLink('CUSTOMER_PASSWORD_REMINDER'),
    loginPageUrl: () => pageLink('LOGIN'),
    knownFullName: memberFullName,
    registerPageUrl: () => pageLink('REGISTER'),
  };
}

// Girişli mi: MEMBER_INFO.ID boş değil ve 0 değil (pageContext.ts ile aynı kural). Ad sadece FIRST_NAME'den.
function readSession(): Session {
  const info = readGlobal(() => (typeof MEMBER_INFO === 'undefined' ? undefined : MEMBER_INFO));
  if (!isRecord(info)) return { loggedIn: false, firstName: null };

  const id = info.ID;
  const loggedIn =
    (typeof id === 'number' && id > 0) || (typeof id === 'string' && id.trim() !== '' && id.trim() !== '0');
  const name = typeof info.FIRST_NAME === 'string' ? info.FIRST_NAME.trim() : '';

  return { loggedIn, firstName: loggedIn && name !== '' ? name.slice(0, 60) : null };
}

// Gün işi G6: girişli üyenin adı soyadı (FIRST_NAME + LAST_NAME) — yalnız widget belleğinde, gönderilecek mesajda "[ad]" ile
// değiştirmek için; depolamaya, backend'e, olaylara gitmez.
function memberFullName(): string | null {
  const info = readGlobal(() => (typeof MEMBER_INFO === 'undefined' ? undefined : MEMBER_INFO));
  if (!isRecord(info) || !readSession().loggedIn) return null;
  const name = typeof info.FIRST_NAME === 'string' ? info.FIRST_NAME.trim() : '';
  const surname = typeof info.LAST_NAME === 'string' ? info.LAST_NAME.trim() : '';
  return name !== '' && surname !== '' ? `${name} ${surname}`.slice(0, 120) : null;
}

function siteStep(message: string, url: string | null): SiteStep {
  return { status: 'site', message, url };
}

// Temanın cevap dalları (common.js → components.login): status 1 tamam; password_change / two_factor / captcha →
// sitenin sayfası; 429 çok deneme.
export function loginResultOf(httpStatus: number, body: unknown): LoginResult {
  const loginUrl = pageLink('LOGIN');

  if (httpStatus === 429) return siteStep(TOO_MANY, loginUrl);
  if (!isRecord(body)) return { status: 'error', message: LOGIN_FAILED };
  if (body.password_change) return siteStep(SITE_LOGIN, loginUrl);
  if (body.two_factor) return siteStep(SITE_LOGIN, loginUrl);
  if (Number(body.status) === 1) return { status: 'ok' };
  if (isCaptchaField(fieldOf(body))) return siteStep(SITE_LOGIN, loginUrl);

  return { status: 'error', message: statusTextOf(body) ?? LOGIN_FAILED };
}

function loginResult(response: Awaited<ReturnType<typeof storeRequest>>): LoginResult {
  return response === null ? { status: 'error', message: LOGIN_FAILED } : loginResultOf(response.httpStatus, response.body);
}

// Temanın cevap dalları (block/customer-register.js): 0 hata (field hangi alan; otp-invalid/-expired ve
// email-verification doğrulama adımında kalır), 1 tamam ya da doğrulama gerekiyor (email-verification / otp-sent),
// 4 SMS kodu, 5 temanın özel geri çağrısı (bilinmiyor → site), >1 kayıt tamam.
export function registerResultOf(httpStatus: number, body: unknown, currentKind: VerificationKind | null): RegisterResult {
  const registerUrl = pageLink('REGISTER');

  if (httpStatus === 429) return siteStep(TOO_MANY, registerUrl);
  if (!isRecord(body)) return { status: 'error', message: REGISTER_FAILED, field: null };

  const status = Number(body.status);
  const field = fieldOf(body);
  const message = statusTextOf(body);

  if (isCaptchaField(field)) return siteStep(SITE_REGISTER, registerUrl);

  if (status === 0) {
    if (field === 'otp-invalid' || field === 'otp-expired') {
      return { status: 'verify', kind: currentKind ?? 'otp', message: message ?? CODE_INVALID };
    }
    if (field === 'email-verification') return { status: 'verify', kind: 'email', message };
    return { status: 'error', message: message ?? REGISTER_FAILED, field: field !== '' ? field : null };
  }

  if (status === 1) {
    if (field === 'email-verification') return { status: 'verify', kind: 'email', message };
    if (field === 'otp-sent') return { status: 'verify', kind: 'otp', message };
    return { status: 'ok' };
  }

  if (status === 4) return { status: 'verify', kind: 'sms', message };
  if (status === 5) return siteStep(message ?? SITE_REGISTER, registerUrl);
  if (status > 1) return { status: 'ok' };

  return { status: 'error', message: message ?? REGISTER_FAILED, field: null };
}

function registerResult(response: Awaited<ReturnType<typeof storeRequest>>, currentKind: VerificationKind | null): RegisterResult {
  return response === null
    ? { status: 'error', message: REGISTER_FAILED, field: null }
    : registerResultOf(response.httpStatus, response.body, currentKind);
}

// Temanın gönderdiği form: alanlar, password_again (= password), işaretli onaylar (tarayıcı formu gibi sadece
// işaretliler, değer 1), csrf-token (= sayfadaki CSRF_TOKEN), telefon varsa iso_code.
export function registrationForm(values: Record<string, string>, consents: Record<string, boolean>): FormData {
  const form = new FormData();

  for (const [name, raw] of Object.entries(values)) {
    const value = name === 'mobile_phone' ? phoneDigits(raw) : raw.trim();
    if (name === 'password') {
      form.set('password', raw);
      form.set('password_again', raw);
    } else if (value !== '') {
      form.set(name, value);
    }
  }

  for (const [name, checked] of Object.entries(consents)) {
    if (checked) form.set(name, '1');
  }

  // Telefon alanının ülke kodu (temanın bayrak eklentisi; demo mağazada Türkiye).
  if (form.get('mobile_phone')) form.set('iso_code', 'tr');

  const token = readGlobal(() => (typeof CSRF_TOKEN === 'undefined' ? undefined : CSRF_TOKEN));
  if (typeof token === 'string' && token !== '') form.set('csrf-token', token);

  return form;
}

function copyForm(source: FormData): FormData {
  const form = new FormData();
  source.forEach((value, name) => form.append(name, value));
  return form;
}

const FIELD_TYPES: Record<string, FieldType> = { text: 'text', email: 'email', tel: 'tel', password: 'password' };

// Telefon alanı: temanın bayrak eklentisinin Türkiye kalıbı "(___) ___ __ __" (get-countries). Başta 0 ya da 90 olabilir.
// Başka ülke seçimi widget'ta yok (demo mağaza Türkiye); gerekirse kalıp ülke listesinden okunur.
const MOBILE_PATTERN = { pattern: '^(?:90|0)?5\\d{9}$', patternMessage: 'Cep telefonunu 05XX XXX XX XX biçiminde yaz.' };
const CONTACT_FIELDS: Record<string, string> = {
  mail_notify: 'EMAIL_CONTRACT_URL',
  sms_notify: 'SMS_CONTRACT_URL',
  phone_notify: 'PHONE_CONTRACT_URL',
};

// Snippet'teki SNIPPET_DATA['customer-register'] (CUSTOMER_FIELDS + onay ayarları). Zorunlu bir alan desteklenmeyen
// türdeyse (seçim kutusu, tarih…) widget formu kurulmaz → null (sitenin kayıt sayfası).
export function parseRegistrationSchema(html: string): RegisterSchema | null {
  const data = registrationData(html);
  if (!isRecord(data) || !Array.isArray(data.CUSTOMER_FIELDS)) return null;

  const fields: RegisterField[] = [];
  const consents: Consent[] = [];

  for (const raw of data.CUSTOMER_FIELDS) {
    if (!isRecord(raw) || typeof raw.KEY !== 'string' || raw.KEY.trim() === '') continue;

    const name = raw.KEY.trim();
    const label = typeof raw.TITLE === 'string' && raw.TITLE.trim() !== '' ? raw.TITLE.trim() : name;
    const required = String(raw.IS_REQUIRED) === '1';
    const inputType = typeof raw.INPUT_TYPE === 'string' ? raw.INPUT_TYPE.toLowerCase() : '';

    if (inputType === 'checkbox') {
      const urlKey = CONTACT_FIELDS[name];
      consents.push({ name, label, required, group: 'contact', textKey: urlKey ? agreementKey(data[urlKey]) : null });
      continue;
    }

    const type = FIELD_TYPES[inputType];
    if (type === undefined || (typeof raw.TYPE === 'string' && raw.TYPE !== '' && raw.TYPE !== 'INPUT')) {
      if (required) return null;
      continue;
    }

    fields.push(type === 'tel' ? { name, label, type, required, ...MOBILE_PATTERN } : { name, label, type, required });
  }

  if (!fields.some((field) => field.name === 'email') || !fields.some((field) => field.type === 'password')) return null;

  if (data.DISPLAY_PRIVACY === true || data.DISPLAY_PRIVACY === 1) {
    consents.push({
      name: 'privacy',
      label: "Üyelik Sözleşmesi'ni okudum ve kabul ediyorum.",
      required: true,
      group: 'agreement',
      textKey: agreementKey(data.MEMBERSHIP_URL),
    });
  }

  if (data.DISPLAY_KVKK === true || data.DISPLAY_KVKK === 1) {
    consents.push({
      name: 'kvkk',
      label: "KVKK Sözleşmesi'ni okudum ve kabul ediyorum.",
      required: true,
      group: 'agreement',
      textKey: agreementKey(data.KVKK_URL),
    });
  }

  return { fields, consents, passwordRule: passwordRule(html) };
}

// Snippet iki dal taşıyor: SNIPPET_DATA[include] = include == 'cart' ? {sepet dalı} : (SNIPPET_DATA[include] ||
// {kayıt dalı}). İstediğimiz include 'customer-register' → temanın kullandığı ikinci dal (2026-10-21 incelemesi; demo
// mağazada iki dal aynıydı). Biçim farklıysa CUSTOMER_FIELDS'i taşıyan ilk nesne.
function registrationData(html: string): unknown {
  const ternary = html.match(/SNIPPET_DATA\[include\]\s*=\s*include\s*==\s*'([\w-]+)'\s*\?\s*/);
  const include = html.match(/const\s+include\s*=\s*'([\w-]+)'/)?.[1] ?? 'customer-register';

  if (ternary?.index !== undefined) {
    const first = extractJsonObject(html, html.indexOf('{', ternary.index + ternary[0].length));
    if (first !== null) {
      if (include === ternary[1]) return first.value;
      const or = html.indexOf('||', first.end);
      const second = or >= 0 ? extractJsonObject(html, html.indexOf('{', or)) : null;
      if (second !== null) return second.value;
    }
  }

  const at = html.indexOf('"CUSTOMER_FIELDS"');
  return at < 0 ? null : (extractJsonObject(html, html.lastIndexOf('{', at))?.value ?? null);
}

function agreementKey(value: unknown): string | null {
  const path = sameOriginPath(value);
  return path !== null && path.startsWith(AGREEMENT_PATH) ? path : null;
}

// Kural temanın ölçerinden; açıklama snippet'in çevirisinden (password_difficulty_desc).
function passwordRule(html: string): PasswordRule {
  const match = html.match(/"password_difficulty_desc":"((?:[^"\\]|\\.)*)"/);
  let hint: string | null = null;
  if (match) {
    try {
      hint = htmlToText(JSON.parse(`"${match[1]}"`));
    } catch {
      hint = null;
    }
  }

  return { minLength: 8, lower: true, upper: true, digit: true, specials: PASSWORD_SPECIALS, hint: hint || null };
}
