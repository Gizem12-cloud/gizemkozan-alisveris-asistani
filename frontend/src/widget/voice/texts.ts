import type { SpeechToTextError } from './types';

// Sesli konuşmanın ekranda (ve gerekirse seste) görünen metinleri.
export const VOICE_TEXT = {
  listening: 'Dinliyorum...',
  thinking: 'Düşünüyorum...',
  speaking: 'Konuşuyorum...',
  paused: 'Sesli konuşma duraklatıldı.',
  // Kişisel veri formları (giriş şifresi, üyelik, adres, T.C., kart) sesle doldurulmaz: tarayıcının ses tanıması sesi
  // kendi servisine (Chrome'da Google) gönderir (KARARLAR → yazılı / sesli komutlar).
  formPaused: 'Güvenliğin için bu bilgileri elle yaz. Formu bitirince "Devam"a basabilirsin.',
  idle: 'Uzun süre ses gelmediği için sesli konuşma kapandı.',
  hidden: 'Sayfadan ayrıldığın için sesli konuşma kapandı.',
  failed: 'Ses tanıma çalışmadı; yazarak devam edebilirsin.',
} as const;

// Dinleme hatasının notu; "ses gelmedi" not değil (sessizce biter ya da yeniden dinlenir).
export function errorText(error: SpeechToTextError): string | null {
  switch (error) {
    case 'not-allowed':
      return 'Mikrofon izni verilmedi; tarayıcının adres çubuğundaki mikrofon simgesinden izin verebilirsin.';
    case 'no-microphone':
      return 'Mikrofon bulunamadı.';
    case 'network':
      return 'Ses tanıma servisine ulaşılamadı; yazarak devam edebilirsin.';
    case 'unsupported':
      return 'Bu tarayıcı Türkçe ses tanımayı desteklemiyor.';
    case 'no-speech':
      return null;
    default:
      return VOICE_TEXT.failed;
  }
}
