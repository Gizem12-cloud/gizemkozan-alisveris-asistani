// Sesli konuşmanın iki ortak arayüzü (2026-11-23): ses tanıma (konuşma → yazı) ve sesli okuma (yazı → ses). Sohbet
// döngüsü (conversation.ts), bas-konuş (dictation.ts) ve arayüz sadece bunları bilir; hangi uygulamanın çalıştığını
// bilmez. Bugünkü tek uygulama tarayıcı (browser.ts, Web Speech API). Yeni bir uygulama (OpenAI, yerel Whisper /
// Piper) = yeni bir dosya + engines.ts'teki tabloya bir satır.

// Uygulamadan bağımsız hata türleri; arayüz metni bunlara göre seçilir.
export type SpeechToTextError =
  | 'not-allowed' // mikrofon izni verilmedi (ya da sayfanın izin politikası kapatıyor)
  | 'no-microphone'
  | 'no-speech' // dinleme süresince ses gelmedi
  | 'network' // tanıma servisine ulaşılamadı
  | 'unsupported' // dil ya da özellik desteklenmiyor
  | 'other';

export type ListenOptions = {
  // Kullanıcı bu kadar milisaniye susunca dinleme kendiliğinden biter ve söylenen metin verilir.
  endOnSilenceMs: number;
};

export type ListenHandlers = {
  // Ara sonuç (o ana kadar söylenen, henüz kesinleşmemiş metin); ekranda gösterilir, söz kesmeye de bakılır.
  onPartial?: (text: string) => void;
  // Dinleme bitti: söylenen metnin tamamı (hiç konuşulmadıysa boş). Bir dinlemede bir kez, hatayla birlikte değil.
  onResult: (text: string) => void;
  onError: (error: SpeechToTextError) => void;
  // Kesinleşen bir söz parçası (o ana kadarki bütün metin). Bot konuşurken söz kesme ara sonuçla değil bununla
  // denetlenir (tek kelimelik gürültü okumayı kesmesin). Uygulama vermiyorsa onResult kullanılır.
  onSegment?: (text: string) => void;
};

export interface Listening {
  // Dinlemeyi bitir; o ana kadar söylenen onResult ile gelir.
  stop(): void;
  // Sonuçsuz bırak (mikrofon hemen bırakılır, hiçbir işleyici çağrılmaz).
  abort(): void;
}

export interface SpeechToText {
  // İlk kullanımda gösterilen not: ses nereye gidiyor (her uygulama kendi notunu verir).
  readonly privacyNote: string;
  listen(options: ListenOptions, handlers: ListenHandlers): Listening;
  // Varsa mikrofon izini (yankı engellemeli) bırakır: sesli mod kapanınca.
  release?(): void;
}

export interface TextToSpeech {
  // Metni okur; okuma bitince (ya da okunamazsa) onEnd. cancel() ile kesilen okumada onEnd çağrılmaz. onSentence: okunmaya
  // başlanan cümlenin sırası (splitSentences sırası) — söz kesme denetimi okunan cümleye karşı yapılır.
  speak(text: string, onEnd: () => void, onSentence?: (index: number) => void): void;
  cancel(): void;
}

// Bir uygulamanın verdiği ikili; tarayıcı desteklemiyorsa ilgili taraf null (o buton görünmez).
export type VoiceEngines = {
  stt: SpeechToText | null;
  tts: TextToSpeech | null;
};
