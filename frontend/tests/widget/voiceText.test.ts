import { describe, expect, it, vi } from 'vitest';
import type { CartAdapter, CartContents } from '../../src/widget/cart/types';
import type { ProductCard, WidgetMessage } from '../../src/widget/types';
import { createDictation } from '../../src/widget/voice/dictation';
import { productSummary, replySpeech, spokenReply } from '../../src/widget/voice/spokenReply';
import { cleanForSpeech, firstSentences, isEcho, speakPrice, speakPrices } from '../../src/widget/voice/text';
import { fakeEngines } from './support/voice';

// Sesli okunacak metin (2026-11-23): fiyatlar Türkçe okunur biçimde, ürün özeti, uzun cevapta ilk cümleler, sepet
// özeti, yankı denetimi; bas-konuşun mesaj kutusuna yazması.

const card = (id: number, name: string, price: number | string): ProductCard => ({ id, name, brand: null, color: null, price, stock: 1 });
const reply = (content: string, extra: Partial<WidgetMessage> = {}): WidgetMessage => ({ role: 'assistant', content, ...extra });

describe('fiyatın okunuşu', () => {
  it('lira ve kuruş; kuruşsuz; sadece kuruş; binlik ayraçsız; okunamayan boş', () => {
    expect(speakPrice(899.9)).toBe('899 lira 90 kuruş');
    expect(speakPrice('1249.50')).toBe('1249 lira 50 kuruş');
    expect(speakPrice(900)).toBe('900 lira');
    expect(speakPrice(0.5)).toBe('50 kuruş');
    expect(speakPrice('abc')).toBe('');
  });

  it('metindeki fiyatlar (Türkçe ve noktalı biçim, TL / ₺); fiyat olmayan sayılar değişmez', () => {
    expect(speakPrices('Toplam tutar: 2.700,00 TL.')).toBe('Toplam tutar: 2700 lira.');
    expect(speakPrices('Fiyatı 899,90 TL, indirimli 799.9 tl')).toBe('Fiyatı 899 lira 90 kuruş, indirimli 799 lira 90 kuruş');
    expect(speakPrices('₺1.234,5 ödersin')).toBe('1234 lira 50 kuruş ödersin');
    expect(speakPrices('1000 tl altı 3 ürün')).toBe('1000 lira altı 3 ürün');
    expect(speakPrices('42 numara, 2 adet')).toBe('42 numara, 2 adet');
  });
});

describe('cevap metni', () => {
  it('bağlantı, işaret ve emoji atılır; satır sonu cümle sonu olur', () => {
    expect(cleanForSpeech('**Kargo** ücretsiz 🎉\n- 2-3 günde gelir\nAyrıntı: https://ornek.test/kargo')).toBe(
      'Kargo ücretsiz. 2-3 günde gelir. Ayrıntı:',
    );
  });

  it('uzun cevapta ilk 3 cümle ve "Devamı ekranda."; kısa cevap olduğu gibi', () => {
    const long = 'Bir. İki! Üç? Dört. Beş.';
    expect(firstSentences(long)).toBe('Bir. İki! Üç? Devamı ekranda.');
    expect(firstSentences('Kargo 2-3 günde gelir.')).toBe('Kargo 2-3 günde gelir.');
  });

  it('yankı: duyulanın çoğu okunan metindeyse yankı, değilse kullanıcının sözü', () => {
    const spoken = '3 ürün buldum. İlki Nehir Kanvas Sırt Çantası, 899 lira 90 kuruş.';
    expect(isEcho('3 ürün buldum ilki nehir', spoken)).toBe(true);
    expect(isEcho('kanvas sırt çanta', spoken)).toBe(true);
    expect(isEcho('hayır mavi olanı göster', spoken)).toBe(false);
    expect(isEcho('dur', spoken)).toBe(false);
  });
});

describe('sesli özet', () => {
  it('ürün kartları: kaç ürün + ilk 3 ürünün adı ve fiyatı', () => {
    const products = [card(1, 'Nehir Kanvas Sırt Çantası', 899.9), card(2, 'Deri Omuz Çantası', '1250.00'), card(3, 'Hasır Şapka', 349)];

    expect(productSummary(products)).toBe(
      '3 ürün buldum. İlki Nehir Kanvas Sırt Çantası, 899 lira 90 kuruş. İkincisi Deri Omuz Çantası, 1250 lira. Üçüncüsü Hasır Şapka, 349 lira.',
    );
    expect(productSummary([products[0]])).toBe('1 ürün buldum: Nehir Kanvas Sırt Çantası, 899 lira 90 kuruş.');
    expect(productSummary([...products, card(4, 'Kemer', 199), card(5, 'Cüzdan', 299)])).toBe(
      '5 ürün buldum. İlki Nehir Kanvas Sırt Çantası, 899 lira 90 kuruş. İkincisi Deri Omuz Çantası, 1250 lira. Üçüncüsü Hasır Şapka, 349 lira. Diğerleri ekranda.',
    );
  });

  it('kartlı cevapta ürün özeti; sepete ekleme cevabında ve hatada cevabın kendisi', () => {
    const products = [card(1, 'Nehir Kanvas Sırt Çantası', 899.9)];

    expect(replySpeech(reply('Şu ürünleri buldum (Aktif filtreler: Çanta).', { products }))).toBe(
      '1 ürün buldum: Nehir Kanvas Sırt Çantası, 899 lira 90 kuruş.',
    );
    expect(replySpeech(reply('Hangi bedeni istersin?', { products, cartRequests: [{ product_id: 1, quantity: 1 }] }))).toBe(
      'Hangi bedeni istersin?',
    );
    expect(replySpeech(reply('Asistana şu an ulaşılamıyor, birazdan tekrar dener misin?', { error: true }))).toBe(
      'Asistana şu an ulaşılamıyor, birazdan tekrar dener misin?',
    );
  });

  it('sepet sorusu: listeyle aynı sepetten özet ("Sepetin:" okunmaz); sepet okunamazsa cevap', async () => {
    const contents: CartContents = {
      lines: [
        { productId: '776', variantId: null, title: 'A', variantName: '', quantity: 1, lineTotal: 1200, imageUrl: null, url: null, min: 1, max: null, step: 1, role: 'item' },
        { productId: '779', variantId: null, title: 'B', variantName: '', quantity: 1, lineTotal: 1500, imageUrl: null, url: null, min: 1, max: null, step: 1, role: 'item' },
      ],
      count: 2,
      total: 2700,
    };
    const cart = { getContents: vi.fn(async () => contents) } as unknown as CartAdapter;

    expect(await spokenReply(reply('Sepetin:', { cartLink: true }), cart)).toBe('Sepetinde 2 ürün var. Toplam tutar: 2700 lira.');

    const broken = { getContents: vi.fn(async () => null) } as unknown as CartAdapter;
    expect(await spokenReply(reply('Sepetin:', { cartLink: true }), broken)).toBe('Sepetin:');
  });
});

describe('bas-konuş', () => {
  it('duyulan kutudaki yazının sonuna eklenir; butona tekrar basınca dinleme biter; mesaj gönderilmez', () => {
    const engines = fakeEngines();
    const onText = vi.fn();
    const onActive = vi.fn();
    const dictation = createDictation({ stt: engines.stt, onText, onActive, onNotice: vi.fn() });

    dictation.toggle('kırmızı');
    expect(onActive).toHaveBeenLastCalledWith(true);
    engines.mic().partial('çanta var');
    expect(onText).toHaveBeenLastCalledWith('kırmızı çanta var');

    dictation.toggle('kırmızı çanta var');
    expect(engines.mic().stopped).toBe(true);
    engines.mic().result('çanta var mı');
    expect(onText).toHaveBeenLastCalledWith('kırmızı çanta var mı');
    expect(onActive).toHaveBeenLastCalledWith(false);
  });

  it('ses gelmezse not yok; mikrofon izni yoksa not', () => {
    const engines = fakeEngines();
    const onNotice = vi.fn();
    const dictation = createDictation({ stt: engines.stt, onText: vi.fn(), onActive: vi.fn(), onNotice });

    dictation.toggle('');
    engines.mic().error('no-speech');
    expect(onNotice).not.toHaveBeenCalled();

    dictation.toggle('');
    engines.mic().error('not-allowed');
    expect(onNotice).toHaveBeenCalledWith(expect.stringContaining('Mikrofon izni verilmedi'));
  });
});
