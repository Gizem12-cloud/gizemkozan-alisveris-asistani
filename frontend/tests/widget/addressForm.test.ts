import { describe, expect, it } from 'vitest';
import type { AddressSchema } from '../../src/widget/checkout/types';
import { fieldForError, isVisible, validateAddress } from '../../src/widget/flows/addressForm';
import { createTsoftCheckout } from '../../src/widget/platforms/tsoft/checkout';

// Widget'taki yeni adres formunun doğrulaması (2026-11-23), T-Soft ödeme sayfasının alanlarıyla (K1).

const VALID = {
  title: 'Ev',
  fullname: 'Ayşe Yılmaz',
  mobile_phone: '0532 765 43 21',
  identity_number: '10000000146',
  nationality: '0',
  city_code: '34',
  city: 'İstanbul',
  town_code: '341',
  town: 'Kadıköy',
  district_code: '3411',
  district: 'Moda',
  address: 'Deneme Sokak No 1',
  is_company_active: '0',
};

async function schema(): Promise<AddressSchema> {
  return (await createTsoftCheckout().addressSchema())!;
}

describe('adres formu doğrulaması', () => {
  it('eksiksiz bireysel adres geçer', async () => {
    expect(validateAddress(await schema(), VALID, true)).toEqual({});
  });

  it('zorunlular: yazı alanı "gerekli", bölge "seç"; bölge koddan denetlenir', async () => {
    const errors = validateAddress(await schema(), { ...VALID, fullname: ' ', city_code: '', city: 'İstanbul' }, true);
    expect(errors).toEqual({ fullname: 'Ad Soyad gerekli.', city: 'İl seç.' });
  });

  it('mahalle listesi boşsa yazıdan; zorunlu değil', async () => {
    expect(validateAddress(await schema(), { ...VALID, district_code: '', district: 'Merkez' }, false)).toEqual({});
    expect(validateAddress(await schema(), { ...VALID, district_code: '', district: '' }, false)).toEqual({});
  });

  it('telefon ve T.C. no biçimi; yabancı uyrukta T.C. no istenmez', async () => {
    const s = await schema();
    expect(validateAddress(s, { ...VALID, mobile_phone: '0212 555 44 33', identity_number: '123' }, true)).toEqual({
      mobile_phone: 'Cep telefonunu 05XX XXX XX XX biçiminde yaz.',
      identity_number: 'T.C. kimlik numarası 11 haneli olmalı.',
    });
    expect(validateAddress(s, { ...VALID, nationality: '1', identity_number: '' }, true)).toEqual({});
  });

  it('kurumsal: firma, vergi dairesi, vergi no zorunlu; vergi no 10-11 hane', async () => {
    const s = await schema();
    expect(validateAddress(s, { ...VALID, is_company_active: '1' }, true)).toEqual({
      company: 'Firma adı gerekli.',
      tax_office: 'Vergi dairesi gerekli.',
      tax_number: 'Vergi no gerekli.',
    });
    expect(validateAddress(s, { ...VALID, is_company_active: '1', company: 'Deneme Ltd', tax_office: 'Kadıköy', tax_number: '12345' }, true)).toEqual({
      tax_number: 'Vergi numarası 10 (T.C. no ise 11) haneli olmalı.',
    });
  });

  it('alan görünürlüğü ve mağaza hata anahtarı eşlemesi', async () => {
    const s = await schema();
    const company = s.fields.find((f) => f.name === 'company')!;
    const identity = s.fields.find((f) => f.name === 'identity_number')!;
    expect(isVisible(company, { is_company_active: '0' })).toBe(false);
    expect(isVisible(company, { is_company_active: '1' })).toBe(true);
    expect(isVisible(identity, { nationality: '1' })).toBe(false);
    expect(fieldForError(s, 'city_code')).toBe('city');
    expect(fieldForError(s, 'title')).toBe('title');
    expect(fieldForError(s, 'csrf')).toBeNull();
  });
});
