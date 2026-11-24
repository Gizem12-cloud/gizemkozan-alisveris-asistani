import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createVoiceConversation, type VoiceSnapshot } from '../../src/widget/voice/conversation';
import { bargeIn, dropWords, referenceAround } from '../../src/widget/voice/text';
import { fakeEngines } from './support/voice';

// Yankı hatası (2026-11-23 gece): bot konuşurken duyulan, o an okunan cümleye karşı denetlenir. Okunan cümlede olmayan
// en az 2 yeni kelime → gerçek söz kesme; durdurma kelimesi → sadece dur; yankı / tek kelimelik gürültü → okuma sürer.

const SPOKEN = '3 ürün buldum. İlki Rota Erkek Kumaş Klasik Pantolon, 1099 lira 90 kuruş. İkincisi Mavera Erkek Kargo Pantolon.';

describe('söz kesme sınıflandırması (saf)', () => {
  it('okunan cümlenin yankısı atılır', () => {
    expect(bargeIn('ilki rota erkek kumaş klasik pantolon', SPOKEN)).toEqual({ kind: 'echo', start: 6 });
    // Ses tanıma ekleri kırpabilir: kök yeter.
    expect(bargeIn('rota erkeğe kumaşlı pantolonu', SPOKEN).kind).toBe('echo');
  });

  it('"dur" keser (sadece dur ve dinle)', () => {
    expect(bargeIn('dur', SPOKEN)).toEqual({ kind: 'stop', start: 0 });
    expect(bargeIn('bir saniye bekle', SPOKEN).kind).toBe('stop');
    expect(bargeIn('tamam yeter artık', SPOKEN).kind).toBe('stop');
  });

  it('"hayır mavisini göster" keser ve gönderilecek metin oradan başlar', () => {
    expect(bargeIn('hayır mavisini göster', SPOKEN)).toEqual({ kind: 'interrupt', start: 0 });
    // Yankının ardından gelen istek: başındaki yankı kelimeleri atılır.
    const heard = 'ilki rota erkek sonuncusunu sepete ekle';
    const result = bargeIn(heard, SPOKEN);
    expect(result).toEqual({ kind: 'interrupt', start: 3 });
    expect(dropWords(heard, result.start)).toBe('sonuncusunu sepete ekle');
  });

  it('tek kelimelik gürültü kesmez', () => {
    expect(bargeIn('evet', SPOKEN).kind).toBe('echo');
    expect(bargeIn('hmm', SPOKEN).kind).toBe('echo');
    expect(bargeIn('', SPOKEN).kind).toBe('echo');
  });

  it('durdurma kelimesi botun kendi cümlesinde geçiyorsa yankı sayılır', () => {
    expect(bargeIn('tamam', 'Tamam, sepetine ekliyorum.').kind).toBe('echo');
  });

  it('karşılaştırma okunan cümle ve iki yanıyla (bilinmiyorsa bütün metin)', () => {
    const sentences = ['Bir.', 'İki.', 'Üç.', 'Dört.'];
    expect(referenceAround(sentences, 2)).toBe('İki. Üç. Dört.');
    expect(referenceAround(sentences, 0)).toBe('Bir. İki.');
    expect(referenceAround(sentences, -1)).toBe('Bir. İki. Üç. Dört.');
  });
});

describe('sohbet döngüsünde söz kesme', () => {
  let engines: ReturnType<typeof fakeEngines>;
  let send: ReturnType<typeof vi.fn<(text: string) => Promise<string | null>>>;
  let snapshots: VoiceSnapshot[];
  let speakReplies = true;
  const status = () => snapshots[snapshots.length - 1]?.status;

  beforeEach(() => {
    vi.useFakeTimers();
    engines = fakeEngines();
    send = vi.fn(async () => SPOKEN);
    snapshots = [];
    speakReplies = true;
  });

  afterEach(() => vi.useRealTimers());

  async function speaking() {
    const own = snapshots;
    const voice = createVoiceConversation({ stt: engines.stt, tts: engines.tts, send, onChange: (s) => own.push(s), speakReplies: () => speakReplies });
    voice.start();
    engines.mic().result('pantolon göster');
    await vi.advanceTimersByTimeAsync(0);
    engines.tts.cancel.mockClear();
    return voice;
  }

  it('kesinleşen parça (2+ yeni kelime) okumayı hemen keser; aynı dinleme sürer, söz bitince yankısız gönderilir', async () => {
    await speaking();
    expect(status()).toBe('speaking');

    engines.mic().segment('ilki rota erkek hayır mavisini göster');
    expect(engines.tts.cancel).toHaveBeenCalledTimes(1);
    expect(status()).toBe('listening');

    engines.mic().result('ilki rota erkek hayır mavisini göster lütfen');
    expect(send).toHaveBeenLastCalledWith('hayır mavisini göster lütfen');
  });

  it('tek kelimelik parça ve yankı parçası okumayı kesmez', async () => {
    await speaking();

    engines.mic().segment('evet');
    engines.mic().segment('evet ilki rota erkek kumaş');
    expect(engines.tts.cancel).not.toHaveBeenCalled();
    expect(status()).toBe('speaking');
  });

  it('"dur" parçası okumayı keser, yeni dinleme açılır, hiçbir şey gönderilmez', async () => {
    await speaking();
    const before = engines.sessions.length;

    engines.mic().segment('dur');
    expect(engines.tts.cancel).toHaveBeenCalledTimes(1);
    expect(status()).toBe('listening');
    expect(engines.sessions.length).toBe(before + 1);

    engines.mic().result('');
    expect(send).toHaveBeenCalledTimes(1);
  });

  it('karşılaştırma o an okunan cümleye göre (onSentence)', async () => {
    await speaking();
    // Bot üçüncü cümleyi okuyor; ilk cümlenin kelimeleri artık "yakında" değil.
    engines.lastSpeech().onSentence?.(2);

    engines.mic().segment('mavera erkek kargo');
    expect(engines.tts.cancel).not.toHaveBeenCalled();

    engines.mic().segment('mavera erkek kargo üç ürün buldum');
    expect(engines.tts.cancel).toHaveBeenCalledTimes(1);
  });

  it('hush (Esc / dokunma / hoparlörü kapatma): okuma hemen durur, dinlemeye döner', async () => {
    const voice = await speaking();

    voice.hush();
    expect(engines.tts.cancel).toHaveBeenCalledTimes(1);
    expect(status()).toBe('listening');
  });

  it('hoparlör kapalıysa cevap okunmaz, hemen yine dinlenir', async () => {
    speakReplies = false;
    const own = snapshots;
    const voice = createVoiceConversation({ stt: engines.stt, tts: engines.tts, send, onChange: (s) => own.push(s), speakReplies: () => speakReplies });
    voice.start();

    engines.mic().result('pantolon göster');
    await vi.advanceTimersByTimeAsync(0);

    expect(engines.tts.speak).not.toHaveBeenCalled();
    expect(status()).toBe('listening');
  });
});
