import type { AddressField, AddressSchema, AddressValues } from '../checkout/types';

// Widget'taki yeni adres formunun doğrulaması (sipariş akışı, 2026-11-23). Alanlar ve kurallar platformun şemasından;
// son kararı mağaza verir (cevabındaki alan hataları formda gösterilir). Değerler hiçbir yere yazılmaz.

export type AddressErrors = Record<string, string>;

const REGION_KINDS = ['city', 'town', 'district'];

// Alan görünür mü: visibleWhen kutusu işaretli olmalı, hiddenWhen kutusu işaretli olmamalı.
export function isVisible(field: AddressField, values: AddressValues): boolean {
  if (field.visibleWhen && values[field.visibleWhen] !== '1') return false;
  if (field.hiddenWhen && values[field.hiddenWhen] === '1') return false;
  return true;
}

// districtHasList: mahalle listesi doluysa koddan, boşsa yazıdan (semt) denetlenir.
export function validateAddress(schema: AddressSchema, values: AddressValues, districtHasList: boolean): AddressErrors {
  const errors: AddressErrors = {};

  for (const field of schema.fields) {
    if (!isVisible(field, values) || field.kind === 'checkbox') continue;

    const usesCode = REGION_KINDS.includes(field.kind) && (field.kind !== 'district' || districtHasList);
    const value = (usesCode ? values[`${field.name}_code`] : values[field.name])?.trim() ?? '';

    if (value === '') {
      if (field.required) errors[field.name] = REGION_KINDS.includes(field.kind) ? `${field.label} seç.` : `${field.label} gerekli.`;
      continue;
    }

    if (field.maxLength && (values[field.name] ?? '').trim().length > field.maxLength) {
      errors[field.name] = `${field.label} en fazla ${field.maxLength} karakter olabilir.`;
    } else if (field.pattern && !matches(field, values[field.name] ?? '')) {
      errors[field.name] = field.patternMessage ?? `${field.label} geçerli değil.`;
    }
  }

  return errors;
}

function matches(field: AddressField, value: string): boolean {
  try {
    return new RegExp(field.pattern!).test(field.kind === 'tel' ? value.replace(/\D/g, '') : value.trim());
  } catch {
    return true;
  }
}

// Mağazanın hata anahtarı ("city_code") formdaki alana ("city") eşlenir.
export function fieldForError(schema: AddressSchema, key: string): string | null {
  const name = key.replace(/_code$/, '');
  return schema.fields.some((field) => field.name === name) ? name : null;
}
