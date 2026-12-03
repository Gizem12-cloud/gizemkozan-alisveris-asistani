// Platformdan bağımsız müşteri hesabı arayüzü (sohbetten sipariş akışı, Tur A). Her platformun uygulaması
// src/widget/platforms/<platform>/account.ts'te; widget'ın geri kalanı sadece bu arayüzü bilir (KARARLAR.md →
// "Sepet ve sipariş: sektörden ve altyapıdan bağımsızlık").
//
// Kişisel veri kuralı (Gizem, 2026-10-21): ad, e-posta, telefon, şifre ve doğrulama kodu sadece bu arayüzün
// uygulamasından mağazaya gider; bizim backend'e, modele, sessionStorage'a ve konsola gitmez.

export type Session = {
  loggedIn: boolean;
  // Karşılamadaki {Ad}; bilinmiyorsa null. Sadece widget'ta gösterilir.
  firstName: string | null;
};

export type LoginMethod = 'email' | 'phone';

export type LoginInput = {
  method: LoginMethod;
  identifier: string;
  password: string;
  // "Beni hatırla": sadece müşteri işaretlerse (formda önceden işaretli değil).
  remember: boolean;
};

// site: bu adım widget'ta yapılmaz (captcha, iki aşamalı giriş, şifre değişikliği, çok deneme) — sitenin sayfası.
export type SiteStep = { status: 'site'; message: string; url: string | null };

export type LoginResult = { status: 'ok' } | { status: 'error'; message: string } | SiteStep;

export type FieldType = 'text' | 'email' | 'tel' | 'password';

export type RegisterField = {
  name: string;
  label: string;
  type: FieldType;
  required: boolean;
  // Platformun biçim kuralı (ör. ülkenin cep telefonu biçimi): değerin kendisine (tel alanında sadece rakamlarına)
  // uygulanan düzenli ifade ve hata metni. Yoksa biçim denetlenmez.
  pattern?: string;
  patternMessage?: string;
};

// group: 'contact' isteğe bağlı iletişim izni (ticari ileti), 'agreement' sözleşme onayı. textKey: metni açmak için
// agreementText()'e verilen anahtar (yoksa metin yok). Hiçbiri önceden işaretli gelmez.
export type Consent = {
  name: string;
  label: string;
  required: boolean;
  group: 'contact' | 'agreement';
  textKey: string | null;
};

// Şifre kuralı mağazadan (varsa); widget sadece önceden uyarır, son kararı mağaza verir.
export type PasswordRule = {
  minLength: number;
  lower: boolean;
  upper: boolean;
  digit: boolean;
  // Özel karakterlerden en az biri; boşsa aranmaz.
  specials: string;
  hint: string | null;
};

export type RegisterSchema = {
  fields: RegisterField[];
  consents: Consent[];
  passwordRule: PasswordRule | null;
};

export type RegisterInput = {
  values: Record<string, string>;
  consents: Record<string, boolean>;
};

export type VerificationKind = 'sms' | 'otp' | 'email';

export type RegisterResult =
  | { status: 'ok' }
  | { status: 'verify'; kind: VerificationKind; message: string | null }
  | { status: 'error'; message: string; field: string | null }
  | SiteStep;

export interface AccountAdapter {
  // Sayfadaki üye bilgisinden; her çağrıda taze okunur.
  session(): Session;
  loginMethods(): LoginMethod[];
  login(input: LoginInput): Promise<LoginResult>;
  // Mağazanın kayıt formu (alanlar, zorunluluklar, onaylar); okunamazsa null → sitenin kayıt sayfası.
  registrationSchema(): Promise<RegisterSchema | null>;
  register(input: RegisterInput): Promise<RegisterResult>;
  // Doğrulama kodu; bekleyen kayıt uygulamanın hafızasında (şifre dahil) — widget tekrar göndermez.
  verify(code: string): Promise<RegisterResult>;
  resendCode(): Promise<RegisterResult>;
  // Bekleyen kaydı (hafızadaki form) siler.
  cancelRegistration(): void;
  // Onay metni (düz metin); okunamazsa null.
  agreementText(textKey: string): Promise<string | null>;
  passwordResetUrl(): string | null;
  loginPageUrl(): string | null;
  // Gün işi G6: girişli üyenin adı soyadı — yalnız widget belleğinde, gönderilecek mesajda "[ad]" ile değiştirmek için
  // (depolamaya, backend'e, olaylara gitmez). Platform bilmiyorsa yok / null.
  knownFullName?(): string | null;
  registerPageUrl(): string | null;
}
