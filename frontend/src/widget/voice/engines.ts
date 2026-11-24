import { createBrowserVoice } from './browser';
import type { VoiceEngines } from './types';

// Ses uygulamaları tablosu (sepet / hesap adaptörlerindeki gibi): ad → kurucu. Yeni bir uygulama (ör. "openai" ya da
// yerel "whisper-piper") için voice/<ad>.ts dosyası SpeechToText + TextToSpeech'i yazar, buraya bir satır eklenir ve
// ayar o adı verir. Sohbet döngüsü ve arayüz değişmez. Not: sunucuda çalışan bir uygulamada ses bizim backend'e (ya da
// bir servise) gider — gizlilik notunu o uygulama kendi privacyNote'unda söyler.
const ENGINES: Record<string, () => VoiceEngines> = {
  browser: createBrowserVoice,
};

// Ayar: hangi uygulama kullanılıyor. Bugün tek seçenek; mağaza ayarı (backend cevabı ya da izleme kodu özniteliği)
// geldiğinde değer oradan okunur.
export const VOICE_ENGINE = 'browser';

const NONE: VoiceEngines = { stt: null, tts: null };

export function voiceEngines(name: string = VOICE_ENGINE): VoiceEngines {
  if (!Object.hasOwn(ENGINES, name)) return NONE;

  try {
    return ENGINES[name]();
  } catch {
    // Destek denetimi hata verse bile widget çalışır; ses butonları görünmez.
    return NONE;
  }
}
