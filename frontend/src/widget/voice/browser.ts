import { splitSentences } from './text';
import type { ListenHandlers, ListenOptions, Listening, SpeechToText, SpeechToTextError, TextToSpeech, VoiceEngines } from './types';

// Tarayıcı uygulaması (2026-11-23): Web Speech API — SpeechRecognition (tr-TR) ve speechSynthesis (Türkçe ses). Ses
// kaydına widget hiç dokunmaz: tarayıcı mikrofonu kendisi dinler, bize sadece yazıya çevrilmiş metni verir; bizim
// backend'e de sadece o metin (normal mesaj olarak) gider. Chrome'da yazıya çevirme tarayıcının kendi (Google) ses
// tanıma servisinde yapılır — not bu yüzden "tarayıcının ses tanıma servisi" diyor.

export const BROWSER_PRIVACY_NOTE = 'Sesin yazıya çevrilmesi için tarayıcının ses tanıma servisi kullanılır.';

// Hiç ses gelmezse dinleme en geç bu kadar sürer (tarayıcının kendi "no-speech" süresi değişken).
const MAX_WAIT_MS = 12_000;
// stop()'tan sonra tarayıcı sonucu vermezse (seyrek görülen takılma) beklenen en uzun süre.
const STOP_GRACE_MS = 2_000;

// Yankı engelleme (2026-11-23 gece): Chrome 135+ (masaüstü) SpeechRecognition.start(MediaStreamTrack) kabul ediyor. Widget
// mikrofonu getUserMedia ile yankı engellemeli (echoCancellation) açıp izini tanımaya verir; tarayıcının yankı engellemesi
// Chrome'un kendi çaldığı sesi çıkarır. Bilinen sınır: macOS'ta speechSynthesis sesi işletim sistemi üzerinden çalınıyor;
// Chrome'un yankı engellemesinin bu sesi yakalayıp yakalamadığı belirsiz (elle denenecek). Desteklenmiyorsa ya da izin
// verilmezse tanıma eskisi gibi kendi mikrofonunu açar. İz sadece tarayıcıda kalır; widget sese dokunmaz.
const TRACK_MIN_CHROME = 135;
// Dinleme bittikten bu kadar sonra mikrofon izi bırakılır (yeni dinleme gelmezse).
const TRACK_RELEASE_MS = 15_000;

// Web Speech'in kullandığımız kısmı. TypeScript'in DOM tiplerinde SpeechRecognition yok (Chrome'da önekli).
type RecognitionResult = { isFinal: boolean; length: number; [index: number]: { transcript: string } };
type RecognitionEvent = { results: { length: number; [index: number]: RecognitionResult } };
export type BrowserRecognition = {
  lang: string;
  continuous: boolean;
  interimResults: boolean;
  maxAlternatives: number;
  onresult: ((event: RecognitionEvent) => void) | null;
  onerror: ((event: { error: string }) => void) | null;
  onend: (() => void) | null;
  start(track?: MediaStreamTrack): void;
  stop(): void;
  abort(): void;
};
type RecognitionConstructor = new () => BrowserRecognition;

let trackPromise: Promise<MediaStreamTrack | null> | null = null;
let releaseTimer: ReturnType<typeof setTimeout> | null = null;

export function supportsTrackInput(): boolean {
  try {
    if (typeof navigator === 'undefined' || typeof navigator.mediaDevices?.getUserMedia !== 'function') return false;
    const agent = navigator.userAgent;
    const chrome = agent.match(/Chrome\/(\d+)/);
    return chrome !== null && Number(chrome[1]) >= TRACK_MIN_CHROME && !/Android/i.test(agent);
  } catch {
    return false;
  }
}

// Yankı engellemeli mikrofon izi (paylaşılan); alınamazsa null.
function echoCancelledTrack(): Promise<MediaStreamTrack | null> {
  if (releaseTimer) clearTimeout(releaseTimer);
  releaseTimer = null;
  trackPromise ??= navigator.mediaDevices
    .getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } })
    .then((stream) => stream.getAudioTracks()[0] ?? null)
    .catch(() => null);
  return trackPromise;
}

export function releaseTrack(): void {
  if (releaseTimer) clearTimeout(releaseTimer);
  releaseTimer = null;
  const pending = trackPromise;
  trackPromise = null;
  void pending?.then((track) => track?.stop());
}

function scheduleRelease(): void {
  if (!trackPromise) return;
  if (releaseTimer) clearTimeout(releaseTimer);
  releaseTimer = setTimeout(releaseTrack, TRACK_RELEASE_MS);
}

export function createBrowserVoice(): VoiceEngines {
  const w = window as unknown as {
    SpeechRecognition?: RecognitionConstructor;
    webkitSpeechRecognition?: RecognitionConstructor;
    speechSynthesis?: SpeechSynthesis;
  };
  const Recognition = w.SpeechRecognition ?? w.webkitSpeechRecognition ?? null;
  const synth = w.speechSynthesis ?? null;

  return {
    stt: Recognition ? createBrowserSpeechToText(Recognition) : null,
    tts: synth && typeof SpeechSynthesisUtterance !== 'undefined' ? createBrowserTextToSpeech(synth) : null,
  };
}

function createBrowserSpeechToText(Recognition: RecognitionConstructor): SpeechToText {
  return {
    privacyNote: BROWSER_PRIVACY_NOTE,
    listen: (options, handlers) => listen(Recognition, options, handlers),
    release: releaseTrack,
  };
}

// Sürekli dinleme + kendi sessizlik sayacımız: tarayıcının kendiliğinden bitirmesi (continuous=false) cümlenin
// ortasındaki kısa duraklamada kesebiliyor; burada son duyulan sözden endOnSilenceMs sonra biter.
function listen(Recognition: RecognitionConstructor, options: ListenOptions, handlers: ListenHandlers): Listening {
  const recognition = new Recognition();
  recognition.lang = 'tr-TR';
  recognition.continuous = true;
  recognition.interimResults = true;
  recognition.maxAlternatives = 1;

  let finished = false;
  let failed: SpeechToTextError | null = null;
  let heard = '';
  let finals = 0;
  let timer: ReturnType<typeof setTimeout> | null = null;

  const setTimer = (ms: number, action: () => void) => {
    if (timer) clearTimeout(timer);
    timer = setTimeout(action, ms);
  };
  const stop = () => {
    try {
      recognition.stop();
    } catch {
      // Zaten durmuş.
    }
    setTimer(STOP_GRACE_MS, () => finish());
  };
  const finish = () => {
    if (finished) return;
    finished = true;
    if (timer) clearTimeout(timer);
    recognition.onresult = recognition.onerror = recognition.onend = null;
    try {
      recognition.abort();
    } catch {
      // Zaten durmuş.
    }
    scheduleRelease();
    if (failed) handlers.onError(failed);
    else handlers.onResult(heard);
  };

  recognition.onresult = (event) => {
    // results o dinlemenin bütün sonuçları (kesinleşenler + son ara sonuç).
    let text = '';
    let finalNow = 0;
    for (let index = 0; index < event.results.length; index++) {
      text += ` ${event.results[index][0]?.transcript ?? ''}`;
      if (event.results[index].isFinal) finalNow += 1;
    }
    heard = text.replace(/\s+/g, ' ').trim();
    if (heard === '') return;
    handlers.onPartial?.(heard);
    // Yeni kesinleşen parça: o ana kadarki bütün metin (söz kesme denetimi ara sonuçla değil bununla).
    if (finalNow > finals) {
      finals = finalNow;
      handlers.onSegment?.(heard);
    }
    setTimer(options.endOnSilenceMs, stop);
  };
  recognition.onerror = (event) => {
    // Metin duyulduysa ağ kopması gibi hatalarda bile duyulan gönderilir.
    const error = browserError(event.error);
    if (heard === '' || error === 'not-allowed') failed = error;
  };
  recognition.onend = finish;

  setTimer(MAX_WAIT_MS, stop);
  const begin = (track: MediaStreamTrack | null) => {
    if (finished) return;
    try {
      if (track) recognition.start(track);
      else recognition.start();
    } catch {
      // İzle başlatılamadıysa tarayıcının kendi mikrofonuyla bir kez daha.
      if (track) {
        try {
          recognition.start();
          return;
        } catch {
          // Aşağıda hata.
        }
      }
      failed = 'other';
      setTimeout(finish, 0);
    }
  };
  if (supportsTrackInput()) void echoCancelledTrack().then(begin);
  else begin(null);

  return {
    stop() {
      if (!finished) stop();
    },
    abort() {
      if (finished) return;
      finished = true;
      if (timer) clearTimeout(timer);
      recognition.onresult = recognition.onerror = recognition.onend = null;
      try {
        recognition.abort();
      } catch {
        // Zaten durmuş.
      }
      scheduleRelease();
    },
  };
}

export function browserError(error: string): SpeechToTextError {
  switch (error) {
    case 'not-allowed':
    case 'service-not-allowed':
      return 'not-allowed';
    case 'audio-capture':
      return 'no-microphone';
    case 'no-speech':
      return 'no-speech';
    case 'network':
      return 'network';
    case 'language-not-supported':
    case 'bad-grammar':
      return 'unsupported';
    default:
      return 'other';
  }
}

// Cümle cümle okunur: Chrome uzun tek okumayı (~15 sn) yarıda kesebiliyor, söz kesmede de daha çabuk durur. Okuma
// nesneleri bir dizide tutulur (Chrome'da çöpe giden okumanın onend'i hiç gelmeyebilir); yine de gelmezse metnin
// uzunluğundan tahmin edilen süre sonra okuma bitmiş sayılır.
function createBrowserTextToSpeech(synth: SpeechSynthesis): TextToSpeech {
  let token = 0;
  let utterances: SpeechSynthesisUtterance[] = [];
  let watchdog: ReturnType<typeof setTimeout> | null = null;

  const clear = () => {
    if (watchdog) clearTimeout(watchdog);
    watchdog = null;
    utterances = [];
  };

  return {
    speak(text, onEnd, onSentence) {
      const mine = ++token;
      clear();
      synth.cancel();
      const done = () => {
        if (mine !== token) return;
        token += 1;
        clear();
        onEnd();
      };

      const parts = splitSentences(text);
      if (parts.length === 0) {
        setTimeout(done, 0);
        return;
      }

      const voice = turkishVoice(synth);
      utterances = parts.map((part, index) => {
        const utterance = new SpeechSynthesisUtterance(part);
        utterance.lang = voice?.lang ?? 'tr-TR';
        if (voice) utterance.voice = voice;
        utterance.onstart = () => {
          if (mine === token) onSentence?.(index);
        };
        utterance.onend = () => {
          if (index === parts.length - 1) done();
        };
        // Okunamadı (ses yok, izin yok): sıradaki adıma geçilir. cancel()'ın "interrupted" hatası token'la elenir.
        utterance.onerror = done;
        return utterance;
      });
      watchdog = setTimeout(done, text.length * 110 + 4_000);
      try {
        synth.resume();
      } catch {
        // Bazı tarayıcılarda yok.
      }
      for (const utterance of utterances) synth.speak(utterance);
    },
    cancel() {
      token += 1;
      clear();
      synth.cancel();
    },
  };
}

// Türkçe ses: önce cihazın kendi sesi (macOS'ta Yelda), yoksa herhangi bir Türkçe ses; hiç yoksa dil etiketi tr-TR
// ile tarayıcı seçer (Türkçe ses yüklü değilse aksanlı okuyabilir — bilinen sınır).
export function turkishVoice(synth: SpeechSynthesis): SpeechSynthesisVoice | null {
  const turkish = voicesOf(synth).filter((voice) => voice.lang.toLowerCase().replace('_', '-').startsWith('tr'));

  return turkish.find((voice) => voice.localService) ?? turkish[0] ?? null;
}

function voicesOf(synth: SpeechSynthesis): SpeechSynthesisVoice[] {
  try {
    return synth.getVoices();
  } catch {
    return [];
  }
}
