import type { AccountAdapter, RegisterSchema, Session, VerificationKind } from '../../account/types';

// Geliştirme hesabı (platform json — yerel test mağazası): hiçbir mağazaya istek atmaz. Oturum sessionStorage'da
// ('tsoftchat:devaccount'), sadece girişli mi + sabit bir ad ("Deneme"); yazılan ad/e-posta/şifre saklanmaz.
// Senaryolar (widget-dev.html'de akışı uçtan uca denemek için):
//   giriş: şifre "yanlis" → hata; e-posta/telefonda "captcha" ya da "2fa" → sitenin sayfası; diğerleri → giriş.
//   kayıt: e-postada "mevcut" → e-posta alanında hata; "sms" → SMS kodu; "eposta" → e-posta kodu; diğerleri → tamam.
//   doğrulama kodu: 123456 doğru.

const KEY = 'tsoftchat:devaccount';
export const DEV_CODE = '123456';
const DEV_NAME = 'Deneme';

const SCHEMA: RegisterSchema = {
  fields: [
    { name: 'name', label: 'Ad', type: 'text', required: true },
    { name: 'surname', label: 'Soyad', type: 'text', required: true },
    {
      name: 'mobile_phone',
      label: 'Cep Telefonu',
      type: 'tel',
      required: false,
      pattern: '^(?:90|0)?5\\d{9}$',
      patternMessage: 'Cep telefonunu 05XX XXX XX XX biçiminde yaz.',
    },
    { name: 'email', label: 'E-Mail', type: 'email', required: true },
    { name: 'password', label: 'Şifre', type: 'password', required: true },
  ],
  consents: [
    { name: 'mail_notify', label: 'Eposta Bildirim', required: false, group: 'contact', textKey: 'email' },
    { name: 'sms_notify', label: 'SMS Bildirim', required: false, group: 'contact', textKey: 'sms' },
    { name: 'phone_notify', label: 'Telefon Arama Bildirim', required: false, group: 'contact', textKey: 'phone' },
    { name: 'privacy', label: "Üyelik Sözleşmesi'ni okudum ve kabul ediyorum.", required: true, group: 'agreement', textKey: 'membership' },
    { name: 'kvkk', label: "KVKK Sözleşmesi'ni okudum ve kabul ediyorum.", required: true, group: 'agreement', textKey: 'kvkk' },
  ],
  passwordRule: {
    minLength: 8,
    lower: true,
    upper: true,
    digit: true,
    specials: '.#?!@$%^&*-',
    hint: 'Şifreniz en az 8 karakter olmalı. 1 büyük harf, 1 küçük harf, rakam ve özel karakter (.#?!@$%^&*-) içermelidir.',
  },
};

const TEXTS: Record<string, string> = {
  membership: 'Geliştirme ortamı: sahte üyelik sözleşmesi metni.',
  kvkk: 'Geliştirme ortamı: sahte KVKK aydınlatma metni.',
  email: 'Tarafınızdan gönderilecek bilgilendirme e-postalarını almak istiyorum.',
  sms: 'Tarafınızdan gönderilecek bilgilendirme SMS’lerini almak istiyorum.',
  phone: 'Tarafınızdan yapılacak bilgilendirme aramalarını almak istiyorum.',
};

export function createDevAccount(): AccountAdapter {
  let pendingKind: VerificationKind | null = null;

  return {
    session: readSession,
    loginMethods: () => ['email', 'phone'],

    async login({ identifier, password }) {
      if (/captcha|2fa/i.test(identifier)) {
        return { status: 'site', message: 'Bu adım sitenin giriş sayfasında yapılıyor.', url: '#giris' };
      }
      if (password === 'yanlis') return { status: 'error', message: 'E-posta adresi ya da şifre hatalı.' };

      writeSession({ loggedIn: true, firstName: DEV_NAME });
      return { status: 'ok' };
    },

    async registrationSchema() {
      return SCHEMA;
    },

    async register({ values }) {
      const email = values.email ?? '';
      if (/mevcut/i.test(email)) return { status: 'error', message: 'Bu e-posta adresiyle kayıtlı bir üye var.', field: 'email' };
      if (/sms/i.test(email)) {
        pendingKind = 'sms';
        return { status: 'verify', kind: 'sms', message: 'Telefonuna gelen kodu yaz (geliştirme: 123456).' };
      }
      if (/eposta/i.test(email)) {
        pendingKind = 'email';
        return { status: 'verify', kind: 'email', message: 'E-postana gelen kodu yaz (geliştirme: 123456).' };
      }

      writeSession({ loggedIn: true, firstName: DEV_NAME });
      return { status: 'ok' };
    },

    async verify(code) {
      if (pendingKind === null) return { status: 'error', message: 'Bekleyen bir üyelik yok.', field: null };
      if (code.trim() !== DEV_CODE) return { status: 'verify', kind: pendingKind, message: 'Kod doğrulanamadı.' };

      pendingKind = null;
      writeSession({ loggedIn: true, firstName: DEV_NAME });
      return { status: 'ok' };
    },

    async resendCode() {
      return pendingKind === null
        ? { status: 'error', message: 'Bekleyen bir üyelik yok.', field: null }
        : { status: 'verify', kind: pendingKind, message: 'Yeni kod gönderildi (geliştirme: 123456).' };
    },

    cancelRegistration() {
      pendingKind = null;
    },

    async agreementText(textKey) {
      return TEXTS[textKey] ?? null;
    },

    passwordResetUrl: () => '#sifremi-unuttum',
    loginPageUrl: () => '#giris',
    registerPageUrl: () => '#uye-ol',
  };
}

// Geliştirme sayfasındaki "çıkış" için.
export function devLogout(): void {
  try {
    window.sessionStorage.removeItem(KEY);
  } catch {
    // Depolama kapalı.
  }
}

function readSession(): Session {
  try {
    const data: unknown = JSON.parse(window.sessionStorage.getItem(KEY) ?? 'null');
    if (typeof data === 'object' && data !== null && (data as Record<string, unknown>).loggedIn === true) {
      return { loggedIn: true, firstName: DEV_NAME };
    }
  } catch {
    // Bozuk kayıt: girişsiz.
  }
  return { loggedIn: false, firstName: null };
}

function writeSession(session: Session): void {
  try {
    window.sessionStorage.setItem(KEY, JSON.stringify({ loggedIn: session.loggedIn }));
  } catch {
    // Depolama kapalı: geliştirme oturumu sadece bu sayfada.
  }
}
