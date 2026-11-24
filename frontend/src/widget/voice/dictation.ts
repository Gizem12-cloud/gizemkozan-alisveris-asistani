import { errorText } from './texts';
import type { Listening, SpeechToText } from './types';

// Bas-konuş (2026-11-23): mikrofon butonuna basınca dinler, söylenen mesaj kutusuna yazılır (kutuda yazı varsa
// sonuna eklenir); kullanıcı Gönder'e kendisi basar. Kullanıcı susunca ya da butona tekrar basınca biter.

// Dikte sohbet döngüsünden biraz daha sabırlı (düşünerek konuşan kullanıcı kesilmesin).
export const DICTATION_SILENCE_MS = 2_000;
const MAX_LENGTH = 2000;

export type DictationOptions = {
  stt: SpeechToText;
  onText: (text: string) => void;
  onActive: (active: boolean) => void;
  onNotice: (notice: string) => void;
};

export type Dictation = {
  // Butona basış: dinlemiyorsa başlatır, dinliyorsa bitirir (duyulan kutuya yazılır).
  toggle(base: string): void;
  // Mikrofonu hemen bırakır (panel kapandı, form açıldı, sekme gizlendi); o ana kadar yazılan kutuda kalır.
  cancel(): void;
};

export function createDictation({ stt, onText, onActive, onNotice }: DictationOptions): Dictation {
  let session: Listening | null = null;
  let token = 0;

  const finish = (mine: number) => {
    if (mine !== token) return;
    session = null;
    onActive(false);
  };

  return {
    toggle(base) {
      if (session) {
        session.stop();
        return;
      }

      const mine = ++token;
      const prefix = base.trim() === '' ? '' : `${base.trimEnd()} `;
      const write = (text: string) => {
        if (mine === token && text.trim() !== '') onText(`${prefix}${text.trim()}`.slice(0, MAX_LENGTH));
      };
      let ended = false;
      onActive(true);
      const listening = stt.listen(
        { endOnSilenceMs: DICTATION_SILENCE_MS },
        {
          onPartial: write,
          onResult: (text) => {
            ended = true;
            write(text);
            finish(mine);
          },
          onError: (error) => {
            ended = true;
            const notice = mine === token ? errorText(error) : null;
            if (notice) onNotice(notice);
            finish(mine);
          },
        },
      );
      if (!ended && mine === token) session = listening;
    },
    cancel() {
      if (!session) return;
      const current = session;
      token += 1;
      session = null;
      current.abort();
      onActive(false);
    },
  };
}
