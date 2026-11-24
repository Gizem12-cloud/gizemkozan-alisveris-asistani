import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { BROWSER_PRIVACY_NOTE } from '../../src/widget/voice/browser';
import { voiceEngines } from '../../src/widget/voice/engines';
import { FakeRecognition, installBrowserSpeech } from './support/voice';

// Tarayıcı uygulaması (Web Speech API'nin sahtesiyle, 2026-11-23): destek denetimi ve uygulama tablosu, tr-TR sürekli
// dinleme + kendi sessizlik sayacı, hata eşlemesi, Türkçe ses seçimi, cümle cümle okuma, kesme.

beforeEach(() => {
  vi.useFakeTimers();
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

const handlers = () => ({ onPartial: vi.fn(), onResult: vi.fn(), onError: vi.fn() });

describe('destek ve uygulama tablosu', () => {
  it('Web Speech yoksa iki taraf da yok; tanınmayan uygulama adı da yok', () => {
    expect(voiceEngines()).toEqual({ stt: null, tts: null });

    installBrowserSpeech();
    expect(voiceEngines('whisper')).toEqual({ stt: null, tts: null });
  });

  it('sadece ses tanıma varsa sesli okuma yok (bas-konuş çalışır, sohbet modu çalışmaz)', () => {
    installBrowserSpeech({ synthesis: false });
    const engines = voiceEngines();

    expect(engines.stt?.privacyNote).toBe(BROWSER_PRIVACY_NOTE);
    expect(engines.tts).toBeNull();
  });
});

describe('ses tanıma', () => {
  it('Türkçe, sürekli, ara sonuçlu; kullanıcı susunca biter ve söylenenin tamamını verir', () => {
    installBrowserSpeech();
    const h = handlers();
    voiceEngines().stt!.listen({ endOnSilenceMs: 1_300 }, h);
    const recognition = FakeRecognition.last();

    expect(recognition).toMatchObject({ lang: 'tr-TR', continuous: true, interimResults: true, started: true });
    recognition.hear('kırmızı');
    recognition.hear('kırmızı çanta', true);
    expect(h.onPartial).toHaveBeenLastCalledWith('kırmızı çanta');

    // Cümlenin ortasındaki kısa duraklama kesmez.
    vi.advanceTimersByTime(1_000);
    recognition.hear('var mı');
    vi.advanceTimersByTime(1_000);
    expect(recognition.stopped).toBe(false);

    vi.advanceTimersByTime(300);
    expect(recognition.stopped).toBe(true);
    expect(h.onResult).toHaveBeenCalledWith('kırmızı çanta var mı');
    expect(h.onError).not.toHaveBeenCalled();
  });

  it('hatalar ortak türlere çevrilir; metin duyulduysa ağ hatasında bile duyulan verilir', () => {
    installBrowserSpeech();
    const stt = voiceEngines().stt!;

    const denied = handlers();
    stt.listen({ endOnSilenceMs: 1_300 }, denied);
    FakeRecognition.last().fail('not-allowed');
    expect(denied.onError).toHaveBeenCalledWith('not-allowed');

    const silent = handlers();
    stt.listen({ endOnSilenceMs: 1_300 }, silent);
    FakeRecognition.last().fail('no-speech');
    expect(silent.onError).toHaveBeenCalledWith('no-speech');

    const cut = handlers();
    stt.listen({ endOnSilenceMs: 1_300 }, cut);
    FakeRecognition.last().hear('sepete ekle');
    FakeRecognition.last().fail('network');
    expect(cut.onResult).toHaveBeenCalledWith('sepete ekle');
    expect(cut.onError).not.toHaveBeenCalled();
  });

  it('abort: mikrofon bırakılır, hiçbir işleyici çağrılmaz', () => {
    installBrowserSpeech();
    const h = handlers();
    const listening = voiceEngines().stt!.listen({ endOnSilenceMs: 1_300 }, h);
    FakeRecognition.last().hear('çanta');

    listening.abort();
    vi.advanceTimersByTime(20_000);

    expect(FakeRecognition.last().aborted).toBe(true);
    expect(h.onResult).not.toHaveBeenCalled();
    expect(h.onError).not.toHaveBeenCalled();
  });
});

describe('sesli okuma', () => {
  const VOICES = [
    { name: 'Samantha', lang: 'en-US', localService: true },
    { name: 'Uzak Türkçe', lang: 'tr-TR', localService: false },
    { name: 'Yelda', lang: 'tr_TR', localService: true },
  ];

  it('cihazın Türkçe sesiyle cümle cümle okur; son cümle bitince onEnd', () => {
    const speech = installBrowserSpeech({ voices: VOICES });
    const onEnd = vi.fn();
    voiceEngines().tts!.speak('3 ürün buldum. İlki Nehir Kanvas Sırt Çantası, 899 lira 90 kuruş.', onEnd);

    expect(speech.utterances.map((u) => u.text)).toEqual(['3 ürün buldum.', 'İlki Nehir Kanvas Sırt Çantası, 899 lira 90 kuruş.']);
    expect(speech.utterances.every((u) => (u.voice as { name: string }).name === 'Yelda')).toBe(true);

    speech.utterances[0].onend?.();
    expect(onEnd).not.toHaveBeenCalled();
    speech.finishSpeaking();
    expect(onEnd).toHaveBeenCalledTimes(1);
  });

  it('Türkçe ses yoksa tr-TR etiketiyle okur', () => {
    const speech = installBrowserSpeech({ voices: [VOICES[0]] });
    voiceEngines().tts!.speak('Merhaba.', vi.fn());

    expect(speech.utterances[0]).toMatchObject({ lang: 'tr-TR', voice: null });
  });

  it('cancel: okuma durur, onEnd çağrılmaz ("interrupted" hatası da sayılmaz)', () => {
    const speech = installBrowserSpeech({ voices: VOICES });
    const onEnd = vi.fn();
    const tts = voiceEngines().tts!;
    tts.speak('Bir. İki.', onEnd);

    tts.cancel();
    vi.advanceTimersByTime(60_000);

    expect(speech.synth.cancel).toHaveBeenCalled();
    expect(onEnd).not.toHaveBeenCalled();
  });

  it('tarayıcı onend vermezse (takılma) metnin süresinden sonra okuma bitmiş sayılır', () => {
    installBrowserSpeech({ voices: VOICES });
    const onEnd = vi.fn();
    voiceEngines().tts!.speak('Kargo 2-3 günde gelir.', onEnd);

    vi.advanceTimersByTime(3_000);
    expect(onEnd).not.toHaveBeenCalled();
    vi.advanceTimersByTime(10_000);
    expect(onEnd).toHaveBeenCalledTimes(1);
  });
});
