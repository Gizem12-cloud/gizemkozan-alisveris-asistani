import { describe, expect, it } from 'vitest';
import { looksLikeQuestion, matchChoice, matchChoiceLoose, ordinalIn, parseCommand, phoneAnswer, restAfter } from '../../src/widget/commands';

// Widget butonlarının yazılı / sesli karşılıkları (2026-11-23 gece): komut ayrıştırma ve seçenek eşleştirme.

describe('komutlar', () => {
  it.each([
    ['Geri', 'back'],
    ['geri dön', 'back'],
    ['Vazgeç', 'cancel'],
    ['siparişi iptal et', 'cancel'],
    ['evet', 'yes'],
    ['Evet, bırak', 'yes'],
    ['hayır', 'no'],
    ['hayır devam et', 'no'],
    ['devam et', 'continue'],
    ['siparişi tamamla', 'complete'],
    ['ödemeye geç', 'complete'],
    ['geçmişi göster', 'history'],
    ['favorilerimi göster', 'favorites'],
    ['favorilerim', 'favorites'],
    ['bunu favorilere ekle', 'favoriteAdd'],
    ['ikincisini favorilerden çıkar', 'favoriteRemove'],
    ['pantolonu sepetten çıkar', 'cartRemove'],
    ['geri al', 'undoAdd'],
    ['sepete git', 'goCart'],
    ['giriş yap', 'login'],
    ['üye ol', 'register'],
    ['üye olmadan devam et', 'guest'],
    ['yeni adres ekle', 'newAddress'],
  ])('"%s" → %s', (text, type) => {
    expect(parseCommand(text)?.type).toBe(type);
  });

  it('adet komutları', () => {
    expect(parseCommand('adedini 3 yap')).toEqual({ type: 'cartQuantity', quantity: 3 });
    expect(parseCommand('iki tane olsun')).toEqual({ type: 'cartQuantity', quantity: 2 });
    expect(parseCommand('bir tane daha')).toEqual({ type: 'cartQuantity', quantity: 'up' });
    expect(parseCommand('adedini azalt')).toEqual({ type: 'cartQuantity', quantity: 'down' });
  });

  it('ürün arama, sepete ekleme, sepeti gösterme komut değil (backend)', () => {
    for (const text of ['pantolon arıyorum', 'siyah M ekle', 'sepete ekle', 'sepetimde ne var', 'sepeti göster', 'kargo ne zaman gelir', 'pembe rengi yok mu']) {
      expect(parseCommand(text), text).toBeNull();
    }
  });
});

describe('seçenek eşleştirme', () => {
  const addresses = [['Ev', 'Kadıköy / İstanbul'], ['İş', 'Çankaya / Ankara']];
  const cargo = [['Aras Kargo', 'Ücretsiz'], ['Yurtiçi Kargo', '49,90 TL']];
  const payments = [['Havale / EFT', '10,00 TL indirim'], ['Kapıda ödeme', '+19,90 TL hizmet bedeli', 'Nakit', 'Kredi kartı (kapıda)'], ['Kredi kartı', '']];

  it('sıra sözüyle ve başlıkla adres', () => {
    expect(matchChoice('birinci adres', addresses)).toBe(0);
    expect(matchChoice('ikinci adresi seç', addresses)).toBe(1);
    expect(matchChoice('ev adresi', addresses)).toBe(0);
    expect(matchChoice('iş adresine gelsin', addresses)).toBe(1);
    expect(matchChoice('kadıköy', addresses)).toBe(0);
    expect(matchChoice('sonuncusu', addresses)).toBe(1);
    expect(matchChoice('3', addresses)).toBeNull();
  });

  it('kargo ve ödeme', () => {
    expect(matchChoice('aras kargo olsun', cargo)).toBe(0);
    expect(matchChoice('yurtiçi', cargo)).toBe(1);
    expect(matchChoice('havale', payments)).toBe(0);
    expect(matchChoice('kapıda nakit', payments)).toBe(1);
    expect(matchChoice('kapıda ödeme', payments)).toBe(1);
  });

  it('belirsiz ya da seçim olmayan cümle eşleşmez', () => {
    // İki kargo da "kargo".
    expect(matchChoice('kargo', cargo)).toBeNull();
    // Bir soru: kelimelerin yarısından azı seçeneğe uyuyor.
    expect(matchChoice('aras kargo ne zaman gelir', cargo)).toBeNull();
    // "kredi kartı" iki seçenekte de geçiyor (kapıda kart ve kredi kartı).
    expect(matchChoice('kredi kartı', payments)).toBeNull();
    expect(matchChoice('kredi kartı ile kapıda', payments)).toBe(1);
  });

  it('sıra sözleri', () => {
    expect(ordinalIn('ikincisini')).toBe(1);
    expect(ordinalIn('ilkinin')).toBe(0);
    expect(ordinalIn('2')).toBe(1);
    expect(ordinalIn('2. adres')).toBe(1);
    expect(ordinalIn('sonuncusu')).toBe(-1);
    expect(ordinalIn('ilkbahar')).toBeNull();
  });
});

// 2026-11-24: selamlaşma, "adreslerim", ödeme sayfasına geçme; ileri sarmanın yardımcıları (madde 15, 18, 19).
describe('selamlaşma, adreslerim, ödeme sayfası', () => {
  it.each([
    ['merhaba', 'Merhaba'],
    ['Merhabalar', 'Merhaba'],
    ['selam', 'Selam'],
    ['iyi akşamlar', 'İyi akşamlar'],
    ['günaydın', 'Günaydın'],
    ['iyi günler', 'İyi günler'],
  ])('"%s" → selamlaşma (%s)', (text, salute) => {
    expect(parseCommand(text)).toEqual({ type: 'greeting', salute });
  });

  it('selamlaşmayla başlayan istek selamlaşma değil (backend)', () => {
    expect(parseCommand('merhaba pantolon arıyorum')).toBeNull();
    expect(parseCommand('selam sepetimde ne var')).toBeNull();
  });

  it.each(['adreslerim', 'adreslerimi göster', 'kayıtlı adreslerim'])('"%s" → adresler', (text) => {
    expect(parseCommand(text)?.type).toBe('addresses');
  });

  it('"ödeme sayfasına geç" siparişi tamamlamadan ayrı; "siparişi onayla" tamamla komutu (son onay değil)', () => {
    expect(parseCommand('ödeme sayfasına geç')?.type).toBe('goOrderPage');
    expect(parseCommand('siparişi onayla')?.type).toBe('complete');
  });
});

describe('ileri sarma yardımcıları', () => {
  const CARGO = [['Aras Kargo', 'Ücretsiz'], ['Yurtiçi Kargo', '49,90 TL']];
  const PAYMENT = [['Havale / EFT'], ['Kapıda ödeme', 'Nakit', 'Kredi kartı (kapıda)'], ['Kredi kartı']];

  it('matchChoiceLoose: sıra sözü yok, çoğunluk şartı yok; eşitlikte null', () => {
    expect(matchChoiceLoose('siparişi tamamla birinci adres evet aras kargo kapıda nakit', CARGO)).toBe(0);
    expect(matchChoiceLoose('yurtiçi olsun', CARGO)).toBe(1);
    expect(matchChoiceLoose('kargo', CARGO)).toBeNull();
    expect(matchChoiceLoose('ikinci', CARGO)).toBeNull();
    expect(matchChoiceLoose('kapıda kredi kartı', PAYMENT)).toBe(1);
    expect(matchChoiceLoose('kapıda nakit', PAYMENT)).toBe(1);
  });

  it('restAfter: adımın sözleri, sıra ve dolgu sözleri düşer; telefon cevabı kalır', () => {
    expect(restAfter('siparişi tamamla birinci adres evet aras kargo kapıda nakit', ['Ev', 'Kadıköy / İstanbul'])).toBe('evet aras kargo kapida nakit');
    expect(restAfter('aras kargo', ['Aras Kargo', 'kargo'])).toBeNull();
  });

  it('phoneAnswer', () => {
    expect(phoneAnswer('evet kapıda nakit')).toBe(true);
    expect(phoneAnswer('aynı numara olsun')).toBe(true);
    expect(phoneAnswer('başka numara')).toBe(false);
    expect(phoneAnswer('numarayı değiştir')).toBe(false);
    expect(phoneAnswer('kapıda nakit')).toBeNull();
  });

  it('looksLikeQuestion', () => {
    expect(looksLikeQuestion('aras kargo ne zaman gelir')).toBe(true);
    expect(looksLikeQuestion('kapıda ödeme var mı')).toBe(true);
    expect(looksLikeQuestion('aras kargo olsun')).toBe(false);
  });
});
