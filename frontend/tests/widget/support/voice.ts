import { vi } from 'vitest';
import type { ListenHandlers, ListenOptions, SpeechToText, TextToSpeech } from '../../../src/widget/voice/types';

// Sesli konuşma testlerinin sahteleri (2026-11-23). Gerçek mikrofon / ses yok:
// - fakeEngines: ortak arayüzlerin (SpeechToText / TextToSpeech) sahtesi — sohbet döngüsü testleri için.
// - installBrowserSpeech: tarayıcının Web Speech API'sinin sahtesi (SpeechRecognition + speechSynthesis) — tarayıcı
//   uygulaması ve WidgetChat testleri için. Chrome'un davranışı: stop() / abort() sonrası onend gelir, cancel()
//   okunmakta olanlara "interrupted" hatası verir.

export type FakeListening = {
  options: ListenOptions;
  handlers: ListenHandlers;
  stopped: boolean;
  aborted: boolean;
  stop(): void;
  abort(): void;
  // Kullanıcı konuşuyor (ara sonuç) / bir parça kesinleşti / dinleme bitti (sonuç) / hata.
  partial(text: string): void;
  segment(text: string): void;
  result(text: string): void;
  error(error: Parameters<ListenHandlers['onError']>[0]): void;
};

export function fakeEngines() {
  const sessions: FakeListening[] = [];
  const speeches: { text: string; onEnd: () => void; onSentence?: (index: number) => void }[] = [];

  const stt: SpeechToText = {
    privacyNote: 'Sahte gizlilik notu.',
    listen(options, handlers) {
      const session: FakeListening = {
        options,
        handlers,
        stopped: false,
        aborted: false,
        stop() {
          session.stopped = true;
        },
        abort() {
          session.aborted = true;
        },
        partial: (text) => handlers.onPartial?.(text),
        segment: (text) => handlers.onSegment?.(text),
        result: (text) => handlers.onResult(text),
        error: (error) => handlers.onError(error),
      };
      sessions.push(session);
      return session;
    },
  };
  const tts = {
    speak: vi.fn((text: string, onEnd: () => void, onSentence?: (index: number) => void) => {
      speeches.push({ text, onEnd, onSentence });
    }),
    cancel: vi.fn(),
  } satisfies TextToSpeech;

  return {
    stt,
    tts,
    sessions,
    speeches,
    mic: () => sessions[sessions.length - 1],
    lastSpeech: () => speeches[speeches.length - 1],
  };
}

type Result = { isFinal: boolean; length: number; 0: { transcript: string } };

export class FakeRecognition {
  static instances: FakeRecognition[] = [];
  lang = '';
  continuous = false;
  interimResults = false;
  maxAlternatives = 0;
  onresult: ((event: { results: { length: number; [index: number]: Result } }) => void) | null = null;
  onerror: ((event: { error: string }) => void) | null = null;
  onend: (() => void) | null = null;
  started = false;
  stopped = false;
  aborted = false;
  private results: Result[] = [];

  constructor() {
    FakeRecognition.instances.push(this);
  }

  static last(): FakeRecognition {
    const last = FakeRecognition.instances[FakeRecognition.instances.length - 1];
    if (!last) throw new Error('Ses tanıma hiç başlatılmadı.');
    return last;
  }

  start() {
    this.started = true;
  }

  stop() {
    this.stopped = true;
    this.onend?.();
  }

  abort() {
    this.aborted = true;
    this.onerror?.({ error: 'aborted' });
    this.onend?.();
  }

  // Kullanıcının sözü: son ara sonucu değiştirir (Chrome gibi), final ise kesinleştirir.
  hear(text: string, final = false) {
    const last = this.results[this.results.length - 1];
    const result: Result = { isFinal: final, length: 1, 0: { transcript: text } };
    if (last && !last.isFinal) this.results[this.results.length - 1] = result;
    else this.results.push(result);
    const results = Object.assign({}, this.results, { length: this.results.length });
    this.onresult?.({ results });
  }

  fail(error: string) {
    this.onerror?.({ error });
    this.onend?.();
  }

  end() {
    this.onend?.();
  }
}

export class FakeUtterance {
  text: string;
  lang = '';
  voice: unknown = null;
  onend: (() => void) | null = null;
  onerror: ((event: { error: string }) => void) | null = null;
  done = false;

  constructor(text: string) {
    this.text = text;
  }
}

export type FakeVoice = { name: string; lang: string; localService: boolean };

export function installBrowserSpeech({ recognition = true, synthesis = true, voices = [] as FakeVoice[] } = {}) {
  FakeRecognition.instances = [];
  const utterances: FakeUtterance[] = [];
  const synth = {
    speak: vi.fn((utterance: FakeUtterance) => {
      utterances.push(utterance);
    }),
    cancel: vi.fn(() => {
      for (const utterance of utterances.filter((u) => !u.done)) {
        utterance.done = true;
        utterance.onerror?.({ error: 'interrupted' });
      }
    }),
    resume: vi.fn(),
    getVoices: () => voices,
  };

  if (recognition) vi.stubGlobal('webkitSpeechRecognition', FakeRecognition);
  if (synthesis) {
    vi.stubGlobal('speechSynthesis', synth);
    vi.stubGlobal('SpeechSynthesisUtterance', FakeUtterance);
  }

  const pending = () => utterances.filter((u) => !u.done);

  return {
    synth,
    utterances,
    // Okunmakta olan metin (bitmemiş cümleler).
    speaking: () =>
      pending()
        .map((u) => u.text)
        .join(' '),
    // Bütün cümleler okundu.
    finishSpeaking() {
      for (const utterance of pending()) {
        utterance.done = true;
        utterance.onend?.();
      }
    },
  };
}
