import { bargeIn, dropWords, isEcho, isListEcho, referenceAround, splitSentences, words } from './text';
import { errorText, VOICE_TEXT } from './texts';
import type { Listening, SpeechToText, SpeechToTextError, TextToSpeech } from './types';

// Sesli sohbet döngüsü (2026-11-23): dinle → kullanıcı susunca metni normal mesaj gibi gönder → cevabın özetini oku →
// okuma bitince yine dinle. Hangi ses uygulamasının çalıştığını bilmez (types.ts arayüzleri). React'ten bağımsız;
// useVoice.ts bağlar.
//
// - Söz kesme (2026-11-23 gece, yankı hatası): bot okurken mikrofon da açık. Ara sonuçla kesilmez (tek kelimelik
//   gürültü / yankı okumayı kesmesin); kesinleşen söz parçası o an okunan cümleye karşı denetlenir (text.ts → bargeIn):
//   en az 2 yeni kelime → okuma durur, söylenen (yankı kısmı atılarak) mesaj olur; durdurma kelimesi (dur, yeter, sus,
//   bekle, tamam) → okuma durur, sadece dinlenir; yankı → okuma sürer. Esc / dokunma / hoparlör düğmesi: hush().
// - Hoparlör kapalıysa (speakReplies false) cevap okunmaz, hemen yine dinlenir.
// - Form (giriş, üyelik, adres): mod duraklar, mikrofon bırakılır, "Formu doldurduktan sonra…" okunur; form kapanınca
//   "Devam" ile sürer (resume).
// - Uzun sessizlik (idleMs) ya da sekme gizlenince mod kapanır, mikrofon bırakılır.

export type VoiceStatus = 'off' | 'listening' | 'thinking' | 'speaking' | 'paused';

export type VoiceSnapshot = {
  status: VoiceStatus;
  // Dinlerken o ana kadar duyulan (ekranda).
  heard: string;
  // Mod kapanınca ya da hata olunca gösterilen not.
  notice: string | null;
  // Giriş / üyelik / adres formu açık (duraklama sebebi; "Devam" pasif).
  formOpen: boolean;
};

export type ConversationOptions = {
  stt: SpeechToText;
  tts: TextToSpeech;
  // Metni normal mesaj gibi gönderir (WidgetChat → handleSend); okunacak cevabı döner, gönderilemediyse null.
  send: (text: string) => Promise<string | null>;
  onChange: (snapshot: VoiceSnapshot) => void;
  // Sesli yanıt açık mı (başlıktaki hoparlör düğmesi); kapalıysa cevap okunmaz, dinleme sürer.
  speakReplies?: () => boolean;
  idleMs?: number;
  endOnSilenceMs?: number;
};

export type VoiceConversation = {
  start(): void;
  stop(notice?: string | null): void;
  resume(): void;
  setFormOpen(open: boolean): void;
  // Okumayı hemen kes, dinlemeye dön (Esc, dokunma, hoparlörü kapatma).
  hush(): void;
  snapshot(): VoiceSnapshot;
};

// 2,5 dakika kullanıcıdan ses gelmezse mod kapanır.
export const IDLE_MS = 150_000;
// Kullanıcı bu kadar susunca söylediği gönderilir.
export const SILENCE_MS = 1_300;
// Dinleme bundan kısa sürede boş biterse "çalışmıyor" sayılır; art arda 3 kez → mod kapanır (sonsuz döngü olmasın).
const QUICK_END_MS = 800;
const MAX_FAILURES = 3;

const END_COMMANDS = ['bitir', 'konuşmayı bitir', 'sesli konuşmayı bitir', 'sesli konuşmayı kapat', 'sesli modu kapat'];
const HUSH_COMMANDS = ['dur', 'sus', 'yeter', 'kes', 'tamam dur'];

export function createVoiceConversation(options: ConversationOptions): VoiceConversation {
  const { stt, tts, send, onChange } = options;
  const idleMs = options.idleMs ?? IDLE_MS;
  const endOnSilenceMs = options.endOnSilenceMs ?? SILENCE_MS;

  let state: VoiceSnapshot = { status: 'off', heard: '', notice: null, formOpen: false };
  let mic: Listening | null = null;
  // Her dinleme / okuma / gönderimin numarası: eski oturumun geç gelen sonucu yok sayılır.
  let micToken = 0;
  let speakToken = 0;
  let turn = 0;
  let micOpenedAt = 0;
  let failures = 0;
  let spokenSentences: string[] = [];
  // Gece işi C1: botun son okuduğu cevabın tamamı (okuma bitse de bir sonraki cevaba kadar tutulur).
  let lastSpoken = '';
  // Okunmakta olan cümlenin sırası (TTS onSentence); bilinmiyorsa -1 (bütün metne bakılır).
  let currentSentence = -1;
  // Söz kesildiyse bu dinlemenin başındaki yankı kelimeleri (gönderilecek metinden atılır).
  let dropCount = 0;
  let interrupted = false;
  let idleTimer: ReturnType<typeof setTimeout> | null = null;

  const set = (patch: Partial<VoiceSnapshot>) => {
    state = { ...state, ...patch };
    onChange(state);
  };

  function resetIdle() {
    clearIdle();
    idleTimer = setTimeout(() => stop(VOICE_TEXT.idle), idleMs);
  }

  function clearIdle() {
    if (idleTimer) clearTimeout(idleTimer);
    idleTimer = null;
  }

  function openMic() {
    closeMic();
    const mine = ++micToken;
    let ended = false;
    micOpenedAt = Date.now();
    const session = stt.listen(
      { endOnSilenceMs },
      {
        onPartial: (text) => {
          if (mine === micToken) heard(text, false);
        },
        onResult: (text) => {
          ended = true;
          if (mine !== micToken) return;
          mic = null;
          heard(text, true);
        },
        onError: (error) => {
          ended = true;
          if (mine !== micToken) return;
          mic = null;
          micFailed(error);
        },
      },
    );
    if (!ended && mine === micToken) mic = session;
  }

  function closeMic() {
    micToken += 1;
    const session = mic;
    mic = null;
    session?.abort();
  }

  function stopSpeaking() {
    speakToken += 1;
    tts.cancel();
  }

  function listenFresh() {
    interrupted = false;
    dropCount = 0;
    set({ status: 'listening', heard: '' });
    openMic();
  }

  function heard(raw: string, final: boolean) {
    let text = raw.trim();

    if (state.status === 'speaking') {
      // Ara sonuç okumayı kesmez; dinleme bitti (final) ise söz parçası gibi denetlenir.
      if (!final) return;
      const kind = text === '' ? 'echo' : checkBargeIn(text);
      if (kind === 'echo') {
        // Yankı ya da sessizlik: okuma sürer, dinleme yeniden açılır.
        openMicWhileSpeaking();
        return;
      }
      if (kind === 'stop') return;
    }
    if (state.status !== 'listening') return;

    if (interrupted && dropCount > 0) text = dropWords(text, dropCount);

    if (!final) {
      if (text !== '') {
        failures = 0;
        resetIdle();
      }
      set({ heard: text });
      return;
    }

    if (text === '') {
      if (interrupted) {
        listenFresh();
        return;
      }
      reopenAfterEmpty();
      return;
    }

    failures = 0;
    resetIdle();
    const command = words(text).join(' ');
    if (END_COMMANDS.includes(command)) {
      stop(null);
      return;
    }
    if (interrupted && HUSH_COMMANDS.includes(command)) {
      listenFresh();
      return;
    }
    // C1 (2): söz kesmeden gelen mesajın kelimelerinin %75'i ya da fazlası botun son okuduğu cevabın tamamında geçiyorsa
    // bu botun kendi sesidir — gönderilmez. (3): botun seçenek sıralayan cümlesinin yankısı (iki ya da daha çok seçenek
    // adı, çoğu okunan metinde) hiçbir zaman mesaj olarak gitmez.
    if ((interrupted && isEcho(text, lastSpoken)) || isListEcho(text, lastSpoken)) {
      listenFresh();
      return;
    }
    void submit(text);
  }

  // Bot konuşurken kesinleşen söz: okunan cümleye karşı. echo: okuma sürer; stop: okuma durdu, yeni dinleme (söylenen
  // gönderilmez); interrupt: okuma durdu, aynı dinleme sürer, yankı kısmı (dropCount kelime) gönderilmez.
  function checkBargeIn(text: string): 'echo' | 'stop' | 'interrupt' {
    const result = bargeIn(text, referenceAround(spokenSentences, currentSentence));
    if (result.kind === 'echo') return 'echo';

    stopSpeaking();
    resetIdle();
    if (result.kind === 'stop') {
      listenFresh();
      return 'stop';
    }
    interrupted = true;
    dropCount = result.start;
    set({ status: 'listening', heard: dropWords(text, dropCount) });
    return 'interrupt';
  }

  // Boş biten dinleme (kullanıcı konuşmadı): yeniden dinlenir; çok çabuk bitiyorsa birkaç denemede vazgeçilir.
  function reopenAfterEmpty() {
    if (Date.now() - micOpenedAt < QUICK_END_MS) failures += 1;
    if (failures >= MAX_FAILURES) {
      stop(VOICE_TEXT.failed);
      return;
    }
    set({ heard: '' });
    if (state.status === 'speaking') openMicWhileSpeaking();
    else openMic();
  }

  function micFailed(error: SpeechToTextError) {
    if (state.status !== 'listening' && state.status !== 'speaking') return;

    if (error === 'no-speech') {
      reopenAfterEmpty();
      return;
    }
    if (error === 'other') {
      failures += 1;
      if (failures < MAX_FAILURES) {
        if (state.status === 'speaking') openMicWhileSpeaking();
        else openMic();
        return;
      }
    }
    stop(errorText(error) ?? VOICE_TEXT.failed);
  }

  async function submit(text: string) {
    closeMic();
    const mine = ++turn;
    set({ status: 'thinking', heard: '' });

    let reply: string | null;
    try {
      reply = await send(text);
    } catch {
      reply = null;
    }
    // Bu arada mod kapandı, duraklatıldı ya da yeni bir gönderim oldu.
    if (mine !== turn || state.status !== 'thinking') return;

    if (reply && reply.trim() !== '' && (options.speakReplies?.() ?? true)) speakThenListen(reply);
    else listenFresh();
  }

  function speakThenListen(text: string) {
    const mine = ++speakToken;
    spokenSentences = splitSentences(text);
    lastSpoken = text;
    currentSentence = -1;
    dropCount = 0;
    interrupted = false;
    set({ status: 'speaking', heard: '' });
    // Söz kesme için mikrofon okuma sırasında da açık.
    openMicWhileSpeaking();
    tts.speak(
      text,
      () => {
        if (mine !== speakToken || state.status !== 'speaking') return;
        resetIdle();
        listenFresh();
      },
      (index) => {
        if (mine === speakToken) currentSentence = index;
      },
    );
  }

  // Okurken açık mikrofon: kesinleşen her söz parçası (onSegment) hemen denetlenir; uygulama parça vermiyorsa dinleme
  // sonu (onResult) denetlenir.
  function openMicWhileSpeaking() {
    closeMic();
    const mine = ++micToken;
    let ended = false;
    micOpenedAt = Date.now();
    const session = stt.listen(
      { endOnSilenceMs },
      {
        onPartial: (text) => {
          if (mine === micToken) heard(text, false);
        },
        onSegment: (text) => {
          if (mine !== micToken || state.status !== 'speaking') return;
          checkBargeIn(text);
        },
        onResult: (text) => {
          ended = true;
          if (mine !== micToken) return;
          mic = null;
          heard(text, true);
        },
        onError: (error) => {
          ended = true;
          if (mine !== micToken) return;
          mic = null;
          micFailed(error);
        },
      },
    );
    if (!ended && mine === micToken) mic = session;
  }

  function pause() {
    turn += 1;
    closeMic();
    stopSpeaking();
    clearIdle();
    set({ status: 'paused', heard: '' });
    // Duraklamada mikrofon kapalı; not okunur, bitince bir şey yapılmaz.
    tts.speak(VOICE_TEXT.formPaused, () => {});
  }

  function onVisibility() {
    if (document.visibilityState === 'hidden') stop(VOICE_TEXT.hidden);
  }

  function start() {
    if (state.status !== 'off') return;
    failures = 0;
    document.addEventListener('visibilitychange', onVisibility);
    set({ notice: null });
    if (state.formOpen) {
      pause();
      return;
    }
    resetIdle();
    listenFresh();
  }

  function stop(notice: string | null = null) {
    if (state.status === 'off') {
      if (notice !== state.notice) set({ notice });
      return;
    }
    turn += 1;
    closeMic();
    stopSpeaking();
    clearIdle();
    stt.release?.();
    document.removeEventListener('visibilitychange', onVisibility);
    set({ status: 'off', heard: '', notice });
  }

  return {
    start,
    stop,
    resume() {
      if (state.status !== 'paused' || state.formOpen) return;
      stopSpeaking();
      resetIdle();
      listenFresh();
    },
    hush() {
      if (state.status !== 'speaking') return;
      stopSpeaking();
      resetIdle();
      listenFresh();
    },
    setFormOpen(open) {
      if (open === state.formOpen) return;
      set({ formOpen: open });
      if (open && state.status !== 'off' && state.status !== 'paused') pause();
    },
    snapshot: () => state,
  };
}
