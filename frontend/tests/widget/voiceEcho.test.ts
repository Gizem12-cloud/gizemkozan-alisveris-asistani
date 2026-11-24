import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createBrowserVoice, releaseTrack, supportsTrackInput } from '../../src/widget/voice/browser';
import { FakeRecognition, FakeUtterance, installBrowserSpeech } from './support/voice';

// Tarayıcı uygulamasının yankı hatası için eklenenleri (2026-11-23 gece): kesinleşen söz parçası bildirimi (bot
// konuşurken ara sonuçla değil bununla kesilir), okunan cümlenin sırası (onstart) ve Chrome 135+ masaüstünde yankı
// engellemeli mikrofon izi (getUserMedia → recognition.start(track)).

const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';

beforeEach(() => {
  vi.useFakeTimers();
});

afterEach(() => {
  releaseTrack();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('söz parçası ve okunan cümle', () => {
  it('kesinleşen her parça onSegment ile (o ana kadarki metin); ara sonuç sadece onPartial', () => {
    installBrowserSpeech();
    const { stt } = createBrowserVoice();
    const onSegment = vi.fn();
    const onPartial = vi.fn();
    stt!.listen({ endOnSilenceMs: 1300 }, { onPartial, onSegment, onResult: vi.fn(), onError: vi.fn() });

    FakeRecognition.last().hear('hayır');
    expect(onSegment).not.toHaveBeenCalled();
    FakeRecognition.last().hear('hayır mavisini', true);
    expect(onSegment).toHaveBeenLastCalledWith('hayır mavisini');
    FakeRecognition.last().hear('göster');
    FakeRecognition.last().hear('göster', true);
    expect(onSegment).toHaveBeenLastCalledWith('hayır mavisini göster');
    expect(onSegment).toHaveBeenCalledTimes(2);
  });

  it('okuma başlayan her cümlenin sırasını bildirir', () => {
    const speech = installBrowserSpeech();
    const { tts } = createBrowserVoice();
    const onSentence = vi.fn();
    tts!.speak('Bir. İki. Üç.', () => {}, onSentence);

    const utterances = speech.utterances as (FakeUtterance & { onstart?: () => void })[];
    utterances[1].onstart?.();
    expect(onSentence).toHaveBeenLastCalledWith(1);
  });
});

describe('yankı engellemeli mikrofon izi', () => {
  function stubMedia(agent: string) {
    const track = { stop: vi.fn(), kind: 'audio' };
    const getUserMedia = vi.fn(async () => ({ getAudioTracks: () => [track] }));
    vi.stubGlobal('navigator', { ...navigator, userAgent: agent, mediaDevices: { getUserMedia } });
    return { track, getUserMedia };
  }

  it('Chrome 135+ masaüstünde getUserMedia (echoCancellation) izi tanımaya verilir; iz bir süre sonra bırakılır', async () => {
    installBrowserSpeech();
    const { track, getUserMedia } = stubMedia(CHROME);
    const start = vi.spyOn(FakeRecognition.prototype, 'start');
    const { stt } = createBrowserVoice();

    const listening = stt!.listen({ endOnSilenceMs: 1300 }, { onResult: vi.fn(), onError: vi.fn() });
    await vi.advanceTimersByTimeAsync(0);
    expect(getUserMedia).toHaveBeenCalledWith({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } });
    expect(start).toHaveBeenCalledWith(track);

    listening.abort();
    await vi.advanceTimersByTimeAsync(16_000);
    expect(track.stop).toHaveBeenCalled();
  });

  it('Android ya da eski Chrome: tanıma kendi mikrofonunu açar (getUserMedia çağrılmaz)', () => {
    installBrowserSpeech();
    const { getUserMedia } = stubMedia(CHROME.replace('Macintosh; Intel Mac OS X 10_15_7', 'Linux; Android 14'));
    expect(supportsTrackInput()).toBe(false);
    stubMedia(CHROME.replace('Chrome/141', 'Chrome/120'));
    expect(supportsTrackInput()).toBe(false);

    const start = vi.spyOn(FakeRecognition.prototype, 'start');
    createBrowserVoice().stt!.listen({ endOnSilenceMs: 1300 }, { onResult: vi.fn(), onError: vi.fn() });
    expect(start).toHaveBeenCalledWith();
    expect(getUserMedia).not.toHaveBeenCalled();
  });

  it('izin verilmezse tanıma kendi mikrofonuyla başlar', async () => {
    installBrowserSpeech();
    vi.stubGlobal('navigator', { ...navigator, userAgent: CHROME, mediaDevices: { getUserMedia: vi.fn(async () => Promise.reject(new Error('denied'))) } });
    const start = vi.spyOn(FakeRecognition.prototype, 'start');

    createBrowserVoice().stt!.listen({ endOnSilenceMs: 1300 }, { onResult: vi.fn(), onError: vi.fn() });
    await vi.advanceTimersByTimeAsync(0);
    expect(start).toHaveBeenCalledWith();
  });
});
