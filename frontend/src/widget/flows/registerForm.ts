import type { PasswordRule, RegisterField, RegisterSchema } from '../account/types';

// Kayıt formu kartının doğrulaması (Tur A): alanlar ve kurallar mağazanın şemasından (platform adaptörü); son kararı
// mağaza verir, burası sadece bariz hataları gönderimden önce gösterir. Değerler hiçbir yere yazılmaz.

export type RegisterErrors = Record<string, string>;

const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

export function validateRegistration(
  schema: RegisterSchema,
  values: Record<string, string>,
  consents: Record<string, boolean>,
): RegisterErrors {
  const errors: RegisterErrors = {};

  for (const field of schema.fields) {
    const raw = values[field.name] ?? '';
    const value = raw.trim();

    if (value === '') {
      if (field.required) errors[field.name] = `${field.label} gerekli.`;
      continue;
    }

    if (field.type === 'email' && !EMAIL_PATTERN.test(value)) {
      errors[field.name] = 'Geçerli bir e-posta adresi yaz.';
    } else if (field.type === 'password' && schema.passwordRule && !meetsPasswordRule(raw, schema.passwordRule)) {
      // Kuralın açıklaması alanın altında zaten yazıyor; hata kısa.
      errors[field.name] = schema.passwordRule.hint ? 'Şifre bu kurala uymuyor.' : `Şifre en az ${schema.passwordRule.minLength} karakter olmalı.`;
    } else if (!matchesPattern(field, value)) {
      errors[field.name] = field.patternMessage ?? `${field.label} geçerli değil.`;
    }
  }

  for (const consent of schema.consents) {
    if (consent.required && consents[consent.name] !== true) {
      errors[consent.name] = 'Devam etmek için bu onay gerekli.';
    }
  }

  return errors;
}

export function meetsPasswordRule(password: string, rule: PasswordRule): boolean {
  if (password.length < rule.minLength) return false;
  if (rule.lower && !/\p{Ll}/u.test(password)) return false;
  if (rule.upper && !/\p{Lu}/u.test(password)) return false;
  if (rule.digit && !/\d/.test(password)) return false;
  if (rule.specials !== '' && ![...rule.specials].some((char) => password.includes(char))) return false;
  return true;
}

// Platformun biçim kuralı; tel alanında rakamlara uygulanır (boşluk, parantez, tire, + serbest).
function matchesPattern(field: RegisterField, value: string): boolean {
  if (!field.pattern) return true;

  try {
    return new RegExp(field.pattern).test(field.type === 'tel' ? value.replace(/\D/g, '') : value);
  } catch {
    return true;
  }
}
