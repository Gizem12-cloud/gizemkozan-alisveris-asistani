import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createVoiceConversation, IDLE_MS, SILENCE_MS, type VoiceSnapshot } from '../../src/widget/voice/conversation';
import { VOICE_TEXT } from '../../src/widget/voice/texts';
import { fakeEngines } from './support/voice';

// Sesli sohbet döngüsü (2026-11-23), ses uygulamasının sahtesiyle: dinle → gönder → oku → yine dinle; söz kesme ve
// yankı; "dur" / "bitir"; form duraklatması ve "Devam"; zaman aşımı, sekme gizlenmesi, mikrofon hataları.

let engines: ReturnType<typeof fakeEngines>;
let send: ReturnType<typeof vi.fn<(text: string) => Promise<string | null>>>;
let snapshots: VoiceSnapshot[];

// Her döngü kendi listesine yazar (önceki testlerden açık kalan döngüler bu testin listesine karışmasın).
function setup() {
  const own = snapshots;
  return createVoiceConversation({ stt: engines.stt, tts: engines.tts, send, onChange: (s) => own.push(s) });
}

const status = () => snapshots[snapshots.length - 1]?.status;
const settle = () => vi.advanceTimersByTimeAsync(0);

beforeEach(() => {
  vi.useFakeTimers();
  engines = fakeEngines();
  send = vi.fn(async (text: string) => `Cevap: ${text}.`);
  snapshots = [];
});

afterEach(() => {
  vi.useRealTimers();
  Object.defineProperty(document, 'visibilityState', { value: 'visible', configurable: true });
});

describe('döngü', () => {
  it('dinler → susunca gönderir → cevabı okur → okuma bitince yine dinler', async () => {
    const voice = setup();
    voice.start();

    expect(status()).toBe('listening');
    expect(engines.mic().options.endOnSilenceMs).toBe(SILENCE_MS);
    engines.mic().partial('çanta');
    expect(snapshots[snapshots.length - 1].heard).toBe('çanta');

    engines.mic().result('çanta var mı');
    expect(status()).toBe('thinking');
    expect(send).toHaveBeenCalledWith('çanta var mı');
    await settle();

    expect(status()).toBe('speaking');
    expect(engines.lastSpeech().text).toBe('Cevap: çanta var mı.');
    // Okurken de dinliyor (söz kesme için).
    const watch = engines.mic();
    expect(watch.aborted).toBe(false);

    engines.lastSpeech().onEnd();
    expect(status()).toBe('listening');
    expect(watch.aborted).toBe(true);
    expect(engines.mic()).not.toBe(watch);
  });

  it('gönderilemezse (null) okumadan yine dinler; boş dinleme yeniden açılır', async () => {
    send.mockResolvedValueOnce(null);
    const voice = setup();
    voice.start();

    engines.mic().result('merhaba');
    await settle();
    expect(engines.tts.speak).not.toHaveBeenCalled();
    expect(status()).toBe('listening');

    vi.advanceTimersByTime(2_000);
    const before = engines.sessions.length;
    engines.mic().result('');
    expect(engines.sessions.length).toBe(before + 1);
    expect(send).toHaveBeenCalledTimes(1);
  });

  it('düşünürken Bitir: gelen cevap okunmaz, mikrofon kapalı', async () => {
    let answer: (value: string) => void = () => {};
    send.mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)));
    const voice = setup();
    voice.start();
    engines.mic().result('kargo ne zaman gelir');

    voice.stop();
    answer('2-3 günde.');
    await settle();

    expect(status()).toBe('off');
    expect(engines.tts.speak).not.toHaveBeenCalled();
  });
});

describe('söz kesme', () => {
  async function speaking() {
    const voice = setup();
    voice.start();
    send.mockResolvedValueOnce('3 ürün buldum. İlki Nehir Kanvas Sırt Çantası, 899 lira 90 kuruş.');
    engines.mic().result('çanta');
    await settle();
    expect(status()).toBe('speaking');
    engines.tts.cancel.mockClear();
    return voice;
  }

  it('bot okurken kullanıcı konuşursa: ara sonuç kesmez, kesinleşen söz (2+ yeni kelime) keser ve gönderilir', async () => {
    await speaking();

    // 2026-11-23 gece: ara sonuçla kesilmez (tek kelimelik gürültü / yankı okumayı kesmesin).
    engines.mic().partial('hayır mavi olanı');
    expect(engines.tts.cancel).not.toHaveBeenCalled();
    expect(status()).toBe('speaking');

    engines.mic().result('hayır mavi olanı göster');
    expect(engines.tts.cancel).toHaveBeenCalledTimes(1);
    expect(send).toHaveBeenLastCalledWith('hayır mavi olanı göster');
  });

  it('botun kendi sesi (yankı) okumayı kesmez; söz kesince yankı kısmı gönderilmez', async () => {
    await speaking();

    engines.mic().partial('3 ürün buldum ilki nehir');
    engines.mic().partial('3 ürün buldum ilki nehir ikincisini sepete ekle');
    expect(engines.tts.cancel).not.toHaveBeenCalled();
    expect(status()).toBe('speaking');

    engines.mic().result('3 ürün buldum ilki nehir ikincisini sepete ekle');
    expect(engines.tts.cancel).toHaveBeenCalledTimes(1);
    expect(send).toHaveBeenLastCalledWith('ikincisini sepete ekle');
  });

  it('yankıyla biten dinleme okuma sürerken yeniden açılır', async () => {
    await speaking();
    const before = engines.sessions.length;

    engines.mic().result('kanvas sırt çantası');
    expect(status()).toBe('speaking');
    expect(engines.sessions.length).toBe(before + 1);
    expect(send).toHaveBeenCalledTimes(1);
  });

  it('söz kesip sadece "dur" denirse mesaj gitmez, dinlemeye dönülür; "bitir" modu kapatır', async () => {
    const voice = await speaking();

    engines.mic().partial('dur');
    engines.mic().result('dur');
    expect(send).toHaveBeenCalledTimes(1);
    expect(status()).toBe('listening');

    engines.mic().result('Sesli konuşmayı bitir');
    expect(status()).toBe('off');
    expect(send).toHaveBeenCalledTimes(1);
    expect(voice.snapshot().notice).toBeNull();
  });
});

describe('form duraklatması', () => {
  it('form açılınca mikrofon bırakılır ve not okunur; form açıkken Devam çalışmaz; kapanınca Devam ile sürer', () => {
    const voice = setup();
    voice.start();
    const mic = engines.mic();

    voice.setFormOpen(true);
    expect(status()).toBe('paused');
    expect(mic.aborted).toBe(true);
    expect(engines.lastSpeech().text).toBe(VOICE_TEXT.formPaused);
    const sessions = engines.sessions.length;

    voice.resume();
    expect(status()).toBe('paused');
    expect(engines.sessions.length).toBe(sessions);

    voice.setFormOpen(false);
    expect(status()).toBe('paused');
    voice.resume();
    expect(status()).toBe('listening');
    expect(engines.sessions.length).toBe(sessions + 1);
  });

  it('cevap beklenirken form açılırsa cevap okunmaz; duraklamada zaman aşımı işlemez', async () => {
    const voice = setup();
    voice.start();
    engines.mic().result('siparişi tamamla');
    voice.setFormOpen(true);
    await settle();

    expect(engines.tts.speak).toHaveBeenCalledTimes(1);
    expect(engines.lastSpeech().text).toBe(VOICE_TEXT.formPaused);

    vi.advanceTimersByTime(IDLE_MS * 2);
    expect(status()).toBe('paused');
  });

  it('form açıkken başlatılırsa doğrudan duraklar', () => {
    const voice = setup();
    voice.setFormOpen(true);
    voice.start();

    expect(status()).toBe('paused');
    expect(engines.sessions).toHaveLength(0);
  });
});

describe('kendiliğinden kapanma', () => {
  it('2,5 dakika ses gelmezse kapanır, mikrofon bırakılır; konuşma sayacı sıfırlar', () => {
    const voice = setup();
    voice.start();

    vi.advanceTimersByTime(IDLE_MS - 1_000);
    engines.mic().partial('şey');
    vi.advanceTimersByTime(IDLE_MS - 1_000);
    expect(status()).toBe('listening');

    const mic = engines.mic();
    vi.advanceTimersByTime(1_000);
    expect(status()).toBe('off');
    expect(mic.aborted).toBe(true);
    expect(voice.snapshot().notice).toBe(VOICE_TEXT.idle);
  });

  it('sekme gizlenince kapanır, okuma kesilir', async () => {
    const voice = setup();
    voice.start();
    engines.mic().result('çanta');
    await settle();
    engines.tts.cancel.mockClear();

    Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true });
    document.dispatchEvent(new Event('visibilitychange'));

    expect(status()).toBe('off');
    expect(engines.tts.cancel).toHaveBeenCalled();
    expect(engines.mic().aborted).toBe(true);
    expect(voice.snapshot().notice).toBe(VOICE_TEXT.hidden);
  });

  it('mikrofon izni yoksa kapanır ve söyler', () => {
    const voice = setup();
    voice.start();
    engines.mic().error('not-allowed');

    expect(status()).toBe('off');
    expect(voice.snapshot().notice).toContain('Mikrofon izni verilmedi');
  });

  it('dinleme hemen boş bitip duruyorsa (3 kez) sonsuz döngüye girmez, kapanır', () => {
    const voice = setup();
    voice.start();

    engines.mic().result('');
    engines.mic().result('');
    engines.mic().result('');

    expect(status()).toBe('off');
    expect(voice.snapshot().notice).toBe(VOICE_TEXT.failed);
    expect(engines.sessions).toHaveLength(3);
  });
});
