import { describe, expect, it } from 'vitest';
import type { RegisterSchema } from '../../src/widget/account/types';
import { meetsPasswordRule, validateRegistration } from '../../src/widget/flows/registerForm';

// Üyelik form kartının doğrulaması (Tur A): kurallar mağazanın şemasından (platform adaptörü).

const SCHEMA: RegisterSchema = {
  fields: [
    { name: 'name', label: 'Ad', type: 'text', required: true },
    { name: 'mobile_phone', label: 'Cep Telefonu', type: 'tel', required: false, pattern: '^(?:90|0)?5\\d{9}$', patternMessage: 'Cep telefonu biçimi' },
    { name: 'email', label: 'E-Mail', type: 'email', required: true },
    { name: 'password', label: 'Şifre', type: 'password', required: true },
  ],
  consents: [
    { name: 'mail_notify', label: 'Eposta Bildirim', required: false, group: 'contact', textKey: null },
    { name: 'privacy', label: 'Üyelik Sözleşmesi', required: true, group: 'agreement', textKey: null },
    { name: 'kvkk', label: 'KVKK', required: true, group: 'agreement', textKey: null },
  ],
  passwordRule: { minLength: 8, lower: true, upper: true, digit: true, specials: '.#?!@$%^&*-', hint: 'Şifre kuralı' },
};

const VALID = { name: 'Ayşe', mobile_phone: '', email: 'ayse@example.com', password: 'Gizli.123' };
const AGREED = { privacy: true, kvkk: true };

describe('üyelik formu doğrulaması', () => {
  it('geçerli form hatasız (isteğe bağlı telefon ve iletişim izni boş kalabilir)', () => {
    expect(validateRegistration(SCHEMA, VALID, AGREED)).toEqual({});
  });

  it('zorunlu alanlar ve zorunlu onaylar', () => {
    const errors = validateRegistration(SCHEMA, { ...VALID, name: '  ', email: '' }, { privacy: true });
    expect(Object.keys(errors).sort()).toEqual(['email', 'kvkk', 'name']);
    expect(errors.name).toBe('Ad gerekli.');
  });

  it('e-posta biçimi', () => {
    expect(validateRegistration(SCHEMA, { ...VALID, email: 'ayse@' }, AGREED)).toHaveProperty('email');
  });

  it('telefon platformun kalıbıyla (rakamlara) denetlenir', () => {
    expect(validateRegistration(SCHEMA, { ...VALID, mobile_phone: '0532 123 45 67' }, AGREED)).toEqual({});
    expect(validateRegistration(SCHEMA, { ...VALID, mobile_phone: '+90 (532) 123-45-67' }, AGREED)).toEqual({});
    expect(validateRegistration(SCHEMA, { ...VALID, mobile_phone: '0212 123 45 67' }, AGREED)).toEqual({ mobile_phone: 'Cep telefonu biçimi' });
  });

  it('kalıp yoksa biçim denetlenmez (başka ülke / platform)', () => {
    const schema: RegisterSchema = { ...SCHEMA, fields: SCHEMA.fields.map((f) => ({ ...f, pattern: undefined })) };
    expect(validateRegistration(schema, { ...VALID, mobile_phone: '+49 151 2345678' }, AGREED)).toEqual({});
  });

  it('şifre kurala uymuyorsa kısa hata (kuralın açıklaması alanın altında)', () => {
    expect(validateRegistration(SCHEMA, { ...VALID, password: 'gizli123' }, AGREED)).toEqual({ password: 'Şifre bu kurala uymuyor.' });
  });

  it('şifre kuralı yoksa sadece zorunluluk', () => {
    expect(validateRegistration({ ...SCHEMA, passwordRule: null }, { ...VALID, password: 'a' }, AGREED)).toEqual({});
  });
});

describe('şifre kuralı', () => {
  const rule = SCHEMA.passwordRule!;

  it.each([
    ['Gizli.123', true],
    ['Kısa.1', false],
    ['gizli.123', false],
    ['GIZLI.123', false],
    ['Gizli.abc', false],
    ['Gizli1234', false],
    ['Şifreİyi.9', true],
  ])('%s → %s', (password, ok) => {
    expect(meetsPasswordRule(password, rule)).toBe(ok);
  });
});
