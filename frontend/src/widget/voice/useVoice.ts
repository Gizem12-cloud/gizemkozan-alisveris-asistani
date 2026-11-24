import { useEffect, useMemo, useRef, useState } from 'react';
import { createVoiceConversation, type VoiceConversation, type VoiceSnapshot, type VoiceStatus } from './conversation';
import { createDictation, type Dictation } from './dictation';
import { voiceEngines } from './engines';

// Sesli konuşmanın WidgetChat'e bağlandığı kanca: ses uygulamasını seçer (engines.ts), sohbet döngüsünü ve bas-konuşu
// kurar, panel kapanınca / form açılınca / sayfa gizlenince mikrofonu bırakır. Mesaj gönderme ve okunacak metin
// WidgetChat'ten gelir (send); kanca hangi uygulamanın çalıştığını da bilmez.

const NOTE_KEY = 'tsoftchat:voice-note';
// Sesli yanıt tercihi (başlıktaki hoparlör düğmesi; 2026-11-23 gece). '0' = kapalı; yoksa açık (varsayılan).
const SPEAKER_KEY = 'tsoftchat:voice-reply';

export type Voice = {
  // Tarayıcı destekliyor mu: sohbet modu ses tanıma + sesli okuma ister, bas-konuş sadece ses tanıma.
  canConverse: boolean;
  canDictate: boolean;
  status: VoiceStatus;
  heard: string;
  formOpen: boolean;
  notice: string | null;
  // İlk kullanımda gösterilen gizlilik notu (gösterilmeyecekse null).
  privacyNote: string | null;
  dictating: boolean;
  // Sesli yanıt (hoparlör): tarayıcı sesli okuyabiliyor mu, açık mı; şu an bir şey okunuyor mu.
  canSpeak: boolean;
  speakerOn: boolean;
  speaking: boolean;
  toggleSpeaker(): void;
  // Sohbet modu dışında tek seferlik sesli yanıt (bas-konuşla gönderilen mesajın cevabı); hoparlör kapalıysa okunmaz.
  announce(text: string): void;
  // Okumayı hemen kes (Esc, dokunma); sohbet modundaysa dinlemeye döner.
  hush(): void;
  start(): void;
  stop(): void;
  resume(): void;
  toggleDictation(base: string): void;
  dismissNotice(): void;
  dismissPrivacyNote(): void;
};

type Deps = {
  open: boolean;
  // Giriş / üyelik / adres formu açık (sohbet kutusu kilidi).
  formOpen: boolean;
  // Metni normal mesaj gibi gönderir; okunacak cevabı döner (gönderilemediyse null).
  send: (text: string) => Promise<string | null>;
  // Bas-konuşta duyulan, mesaj kutusuna.
  onDictation: (text: string) => void;
};

const OFF: VoiceSnapshot = { status: 'off', heard: '', notice: null, formOpen: false };

export function useVoice({ open, formOpen, send, onDictation }: Deps): Voice {
  const engines = useMemo(() => voiceEngines(), []);
  // Her çizimde yeni kapanış gelir (WidgetChat'in durumu); döngü hep en yenisini çağırsın.
  const sendRef = useRef(send);
  const dictationTextRef = useRef(onDictation);
  const conversationRef = useRef<VoiceConversation | null>(null);
  const dictationRef = useRef<Dictation | null>(null);

  const [snapshot, setSnapshot] = useState<VoiceSnapshot>(OFF);
  const [dictating, setDictating] = useState(false);
  const [dictationNotice, setDictationNotice] = useState<string | null>(null);
  const [showNote, setShowNote] = useState(false);
  const [speakerOn, setSpeakerOn] = useState(readSpeaker);
  const speakerRef = useRef(speakerOn);
  const [announcing, setAnnouncing] = useState(false);

  useEffect(() => {
    sendRef.current = send;
    dictationTextRef.current = onDictation;
    speakerRef.current = speakerOn;
  });

  // Döngü ve bas-konuş bir kez kurulur (aşağıdaki efektlerden önce); widget kapanınca mikrofon bırakılır.
  useEffect(() => {
    const { stt, tts } = engines;
    const conversation =
      stt && tts
        ? createVoiceConversation({
            stt,
            tts,
            send: (text) => sendRef.current(text),
            onChange: setSnapshot,
            speakReplies: () => speakerRef.current,
          })
        : null;
    const dictation = stt
      ? createDictation({
          stt,
          onText: (text) => dictationTextRef.current(text),
          onActive: setDictating,
          onNotice: setDictationNotice,
        })
      : null;
    conversationRef.current = conversation;
    dictationRef.current = dictation;

    return () => {
      conversation?.stop();
      dictation?.cancel();
      conversationRef.current = null;
      dictationRef.current = null;
    };
  }, [engines]);

  // Form açılınca mod duraklar, bas-konuş biter (kutu kapalı).
  useEffect(() => {
    conversationRef.current?.setFormOpen(formOpen);
    if (formOpen) dictationRef.current?.cancel();
  }, [formOpen]);

  // Panel kapanınca mikrofon bırakılır.
  useEffect(() => {
    if (open) return;
    conversationRef.current?.stop();
    dictationRef.current?.cancel();
  }, [open]);

  // Bas-konuş sürerken sekme gizlenirse mikrofon bırakılır (sohbet modu bunu kendisi yapar).
  useEffect(() => {
    if (!dictating) return;
    const onVisibility = () => {
      if (document.visibilityState === 'hidden') dictationRef.current?.cancel();
    };
    document.addEventListener('visibilitychange', onVisibility);
    return () => document.removeEventListener('visibilitychange', onVisibility);
  }, [dictating]);

  const speakingNow = snapshot.status === 'speaking' || announcing;

  function hush() {
    conversationRef.current?.hush();
    if (announcing) {
      engines.tts?.cancel();
      setAnnouncing(false);
    }
  }

  // Esc okumayı durdurur (masaüstü; mobilde durum çubuğundaki "Sustur" / hoparlör düğmesi).
  useEffect(() => {
    if (!speakingNow) return;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') hush();
    };
    window.addEventListener('keydown', onKey, true);
    return () => window.removeEventListener('keydown', onKey, true);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [speakingNow]);

  function notePrivacy() {
    if (noteSeen()) return;
    markNoteSeen();
    setShowNote(true);
  }

  return {
    canConverse: engines.stt !== null && engines.tts !== null,
    canDictate: engines.stt !== null,
    status: snapshot.status,
    heard: snapshot.heard,
    formOpen: snapshot.formOpen,
    notice: snapshot.notice ?? dictationNotice,
    privacyNote: showNote ? (engines.stt?.privacyNote ?? null) : null,
    dictating,
    canSpeak: engines.tts !== null,
    speakerOn,
    speaking: speakingNow,
    toggleSpeaker() {
      const next = !speakerOn;
      setSpeakerOn(next);
      speakerRef.current = next;
      writeSpeaker(next);
      if (!next) hush();
    },
    announce(text) {
      const tts = engines.tts;
      if (!tts || !speakerRef.current || snapshot.status !== 'off' || text.trim() === '') return;
      setAnnouncing(true);
      tts.speak(text, () => setAnnouncing(false));
    },
    hush,
    start() {
      const conversation = conversationRef.current;
      if (!conversation) return;
      dictationRef.current?.cancel();
      setDictationNotice(null);
      notePrivacy();
      conversation.start();
    },
    stop: () => conversationRef.current?.stop(),
    resume: () => conversationRef.current?.resume(),
    toggleDictation(base) {
      const dictation = dictationRef.current;
      if (!dictation) return;
      setDictationNotice(null);
      conversationRef.current?.stop();
      notePrivacy();
      dictation.toggle(base);
    },
    dismissNotice() {
      setDictationNotice(null);
      // Not sadece mod kapalıyken görünür; açık modu kapatmasın.
      if (snapshot.status === 'off') conversationRef.current?.stop(null);
    },
    dismissPrivacyNote: () => setShowNote(false),
  };
}

function readSpeaker(): boolean {
  try {
    return window.localStorage.getItem(SPEAKER_KEY) !== '0';
  } catch {
    return true;
  }
}

function writeSpeaker(on: boolean) {
  try {
    window.localStorage.setItem(SPEAKER_KEY, on ? '1' : '0');
  } catch {
    // Depolama kapalı: tercih bu sayfada kalır.
  }
}

// Not bir kez gösterilir (bu tarayıcıda). Depolama kapalıysa her ilk kullanımda yeniden görünür.
function noteSeen(): boolean {
  try {
    return window.localStorage.getItem(NOTE_KEY) === '1';
  } catch {
    return false;
  }
}

function markNoteSeen() {
  try {
    window.localStorage.setItem(NOTE_KEY, '1');
  } catch {
    // Depolama kapalı.
  }
}
