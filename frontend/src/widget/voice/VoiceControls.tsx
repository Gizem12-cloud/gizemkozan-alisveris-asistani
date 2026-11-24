import { VOICE_TEXT } from './texts';
import type { Voice } from './useVoice';

// Sesli konuşmanın arayüzü: başlıktaki "Sesli konuş", durum çubuğu (Dinliyorum / Düşünüyorum / Konuşuyorum, Devam,
// Bitir), mesaj kutusunun yanındaki bas-konuş butonu ve notlar. Tarayıcı desteklemiyorsa hiçbiri görünmez.

function MicIcon() {
  return (
    <svg className="tc-mic-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false">
      <path
        fill="currentColor"
        d="M12 14a3 3 0 0 0 3-3V5a3 3 0 0 0-6 0v6a3 3 0 0 0 3 3zm5-3a5 5 0 0 1-10 0H5a7 7 0 0 0 6 6.92V21h2v-3.08A7 7 0 0 0 19 11h-2z"
      />
    </svg>
  );
}

function SpeakerIcon({ on }: { on: boolean }) {
  return (
    <svg className="tc-mic-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false">
      <path fill="currentColor" d="M3 9v6h4l5 5V4L7 9H3z" />
      {on ? (
        <path fill="currentColor" d="M16.5 12a4.5 4.5 0 0 0-2.5-4.03v8.05A4.48 4.48 0 0 0 16.5 12zM14 3.23v2.06a7 7 0 0 1 0 13.42v2.06a9 9 0 0 0 0-17.54z" />
      ) : (
        <path fill="currentColor" d="M16.6 8.2 15.2 9.6 17.6 12l-2.4 2.4 1.4 1.4 2.4-2.4 2.4 2.4 1.4-1.4L20.4 12l2.4-2.4-1.4-1.4-2.4 2.4z" />
      )}
    </svg>
  );
}

// Başlıktaki hoparlör (sesli yanıt açık / kapalı; 2026-11-23 gece). Okurken basılırsa okuma hemen durur.
export function SpeakerButton({ voice }: { voice: Voice }) {
  if (!voice.canSpeak || !voice.canDictate) return null;
  const label = voice.speakerOn ? 'Sesli yanıt açık (kapat)' : 'Sesli yanıt kapalı (aç)';

  return (
    <button type="button" className="tc-header-button tc-voice-start" onClick={voice.toggleSpeaker} aria-label={label} title={label} aria-pressed={voice.speakerOn}>
      <SpeakerIcon on={voice.speakerOn} />
    </button>
  );
}

// Başlıkta simge (380 px'lik panelde "Sesli konuş" yazısı başlığı "Alışv…" diye kesiyordu); adı ve ipucu "Sesli konuş".
export function VoiceStartButton({ voice }: { voice: Voice }) {
  if (!voice.canConverse || voice.status !== 'off') return null;

  return (
    <button type="button" className="tc-header-button tc-voice-start" onClick={voice.start} aria-label="Sesli konuş" title="Sesli konuş">
      <MicIcon />
    </button>
  );
}

function statusLabel(voice: Voice): string {
  switch (voice.status) {
    case 'listening':
      return VOICE_TEXT.listening;
    case 'thinking':
      return VOICE_TEXT.thinking;
    case 'speaking':
      return VOICE_TEXT.speaking;
    default:
      return voice.formOpen ? VOICE_TEXT.formPaused : VOICE_TEXT.paused;
  }
}

export function VoiceBar({ voice }: { voice: Voice }) {
  if (voice.status === 'off') return null;

  const paused = voice.status === 'paused';
  const label = statusLabel(voice);

  return (
    <div className="tc-voice-bar" data-status={voice.status}>
      <span className="tc-voice-dot" aria-hidden="true" />
      <div className="tc-voice-text" role="status">
        <span className="tc-voice-label">{label}</span>
        {voice.status === 'listening' && voice.heard !== '' && <span className="tc-voice-heard">“{voice.heard}”</span>}
      </div>
      {paused && (
        <button type="button" className="tc-voice-button" onClick={voice.resume} disabled={voice.formOpen}>
          Devam
        </button>
      )}
      {voice.status === 'speaking' && (
        <button type="button" className="tc-voice-button" onClick={voice.hush} title="Okumayı durdur (Esc)">
          Sustur
        </button>
      )}
      <button type="button" className="tc-voice-button tc-voice-button-end" onClick={voice.stop}>
        Bitir
      </button>
    </div>
  );
}

export function MicButton({ voice, base, disabled }: { voice: Voice; base: string; disabled: boolean }) {
  if (!voice.canDictate || voice.status !== 'off') return null;

  const label = voice.dictating ? 'Dinlemeyi bitir' : 'Sesle yaz';
  return (
    <button
      type="button"
      className={`tc-mic${voice.dictating ? ' tc-mic-active' : ''}`}
      onClick={() => voice.toggleDictation(base)}
      disabled={disabled}
      aria-label={label}
      aria-pressed={voice.dictating}
      title={label}
    >
      <MicIcon />
    </button>
  );
}

// Gizlilik notu (ilk kullanımda) ve kapanış / hata notu: mesaj kutusunun üstünde.
export function VoiceNotes({ voice }: { voice: Voice }) {
  const notice = voice.status === 'off' ? voice.notice : null;
  if (!voice.privacyNote && !notice) return null;

  return (
    <div className="tc-voice-notes">
      {voice.privacyNote && (
        <div className="tc-voice-note">
          <span>{voice.privacyNote}</span>
          <button type="button" className="tc-link-button" onClick={voice.dismissPrivacyNote}>
            Tamam
          </button>
        </div>
      )}
      {notice && (
        <div className="tc-voice-note tc-voice-notice" role="status">
          <span>{notice}</span>
          <button type="button" className="tc-link-button" onClick={voice.dismissNotice} aria-label="Notu kapat">
            ✕
          </button>
        </div>
      )}
    </div>
  );
}
