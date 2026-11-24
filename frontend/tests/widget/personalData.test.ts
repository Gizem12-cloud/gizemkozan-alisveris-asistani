import { beforeEach, describe, expect, it } from 'vitest';
import { isNationalId, maskPersonalData } from '../../src/widget/personalData';
import { loadSession, saveSession } from '../../src/widget/storage';

// Widget'ın sohbet kaydında kişisel veri maskeleme (birleştirme, 2026-11-22). Örnekler backend'deki
// tests/Unit/PersonalDataMaskerTest.php ile AYNI: iki taraftaki kurallar ayrışırsa iki test birden yakalar.

const MASKED: [string, string][] = [
  ['e-postam ayse.yilmaz+test@ornek.com.tr', 'e-postam [e-posta gizlendi]'],
  ['numaram 0532 123 45 67', 'numaram [telefon gizlendi]'],
  ['+90 (532) 123-45-67 arayın', '[telefon gizlendi] arayın'],
  ['5321234567', '[telefon gizlendi]'],
  ['iş: 0212 555 44 33', 'iş: [telefon gizlendi]'],
  ['tc 10000000146', 'tc [kimlik no gizlendi]'],
  ['kartım 4111 1111 1111 1111', 'kartım [kart no gizlendi]'],
  ['482913', '[kod gizlendi]'],
  [' 48 29 13 ', '[kod gizlendi]'],
  ['doğrulama kodum: 4829', 'doğrulama kodum: [kod gizlendi]'],
  ['şifre 123456 geldi', 'şifre [kod gizlendi] geldi'],
];

const UNTOUCHED = [
  '1000 tl altı çanta',
  '20000 TL altı telefon',
  '1.599,90 liraya kadar mont',
  '500-1500 tl arası',
  '42 numara spor ayakkabı',
  'ürün 7 yi almak istiyorum',
  'sipariş no 12345678901',
  '1234 5678 9012 3456',
  '8690123456789 barkodlu ürün',
  '2026 model',
];

describe('kişisel veri maskeleme (backend ile aynı kurallar)', () => {
  it.each(MASKED)('%s → %s', (text, expected) => {
    expect(maskPersonalData(text)).toBe(expected);
  });

  it.each(UNTOUCHED)('ürün araması dokunulmadan kalır: %s', (text) => {
    expect(maskPersonalData(text)).toBe(text);
  });

  it('T.C. kimlik no algoritması', () => {
    expect(isNationalId('10000000146')).toBe(true);
    expect(isNationalId('10000000147')).toBe(false);
    expect(isNationalId('01234567890')).toBe(false);
  });

  it('iki kez uygulanınca değişmez', () => {
    const once = maskPersonalData('ayse@ornek.com 0532 123 45 67 tc 10000000146');
    expect(maskPersonalData(once)).toBe(once);
  });
});

describe('sohbet kaydı (sessionStorage)', () => {
  beforeEach(() => window.sessionStorage.clear());

  it('müşterinin mesajı kayda maskeli yazılır; asistanın mesajı ve ürün araması değişmez', () => {
    saveSession('st_test', {
      conversationId: 1,
      open: true,
      platform: 'json',
      messages: [
        { id: 'm-1', role: 'user', content: 'siparişim ayse@ornek.com adresine gelmedi, tel 0532 123 45 67' },
        { id: 'm-2', role: 'assistant', content: 'Sipariş numaranı yazar mısın?' },
        { id: 'm-3', role: 'user', content: 'kartım 4111 1111 1111 1111, tc 10000000146' },
        { id: 'm-4', role: 'user', content: '1000 tl altı çanta' },
      ],
    });

    const raw = window.sessionStorage.getItem('tsoftchat:session') ?? '';
    for (const secret of ['ayse@ornek.com', '0532 123 45 67', '4111 1111 1111 1111', '10000000146']) {
      expect(raw).not.toContain(secret);
    }
    expect(loadSession('st_test')?.messages.map((m) => m.content)).toEqual([
      'siparişim [e-posta gizlendi] adresine gelmedi, tel [telefon gizlendi]',
      'Sipariş numaranı yazar mısın?',
      'kartım [kart no gizlendi], tc [kimlik no gizlendi]',
      '1000 tl altı çanta',
    ]);
  });
});
