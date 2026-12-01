import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createVoiceConversation, type VoiceSnapshot } from '../../src/widget/voice/conversation';
import { enumeratedItems, isListEcho } from '../../src/widget/voice/text';
import { fakeEngines } from './support/voice';

// Gece işi C1 (2026-12-01): söz kesmede botun kendi sözü mesaja karışmasın. (2) söz kesmeden gelen mesajın kelimelerinin
// %75'i ya da fazlası botun son okuduğu cevabın tamamında geçiyorsa gönderilmez; (3) botun seçenek sıralayan cümlesinin
// yankısı hiçbir zaman mesaj olarak gitmez. Müşterinin tek bir seçeneği söylemesi ("aras", "kapıda ödeme nakit") gider.
// (1) ve (4) mevcut voiceBargeIn beklentileriyle çeliştiği için yapılmadı (rapor).

const PAYMENT_LIST = 'Ödeme yöntemleri: 1) Havale / EFT, 10,00 TL indirim. 2) Kapıda ödeme, +19,90 TL hizmet bedeli. 3) Kredi kartı.';
const FINAL = 'Özet: adres Test, kargo Aras Kargo, ödeme Kapıda ödeme Nakit. Genel toplam 100 lira. Son onayı sesle ya da yazıyla veremezsin. Sözleşmeleri okuyup kutuyu işaretle ve onay butonuna elle bas.';

describe('C1 — saf', () => {
  it('numaralı seçenekler; aynı cümlede de ayrılır', () => {
    expect(enumeratedItems(PAYMENT_LIST)).toEqual(['Havale / EFT, 10,00 TL indirim', 'Kapıda ödeme, +19,90 TL hizmet bedeli', 'Kredi kartı']);
    expect(enumeratedItems('Ödeme yöntemleri: 1) Havale / EFT 2) Kapıda Ödeme, 19,90 TL hizmet bedeli')).toEqual(['Havale / EFT', 'Kapıda Ödeme, 19,90 TL hizmet bedeli']);
  });

  it('liste yankısı: iki seçenek adı + çoğu okunan metinde; tek seçenek yankı değil', () => {
    expect(isListEcho('ödeme yöntemleri havale eft kapıda ödeme', PAYMENT_LIST)).toBe(true);
    expect(isListEcho('Ödeme yöntemleri: 1) Havale / EFT 2) Kapıda Ödeme, 19,90 TL hizmet bedeli', PAYMENT_LIST)).toBe(true);
    expect(isListEcho('kapıda ödeme nakit', PAYMENT_LIST)).toBe(false);
    expect(isListEcho('havale', PAYMENT_LIST)).toBe(false);
    expect(isListEcho('kredi kartı', PAYMENT_LIST)).toBe(false);
  });
});

describe('C1 — sohbet döngüsü', () => {
  let engines: ReturnType<typeof fakeEngines>;
  let send: ReturnType<typeof vi.fn<(text: string) => Promise<string | null>>>;
  let snapshots: VoiceSnapshot[];
  let reply = PAYMENT_LIST;

  beforeEach(() => {
    vi.useFakeTimers();
    engines = fakeEngines();
    send = vi.fn(async () => reply);
    snapshots = [];
    reply = PAYMENT_LIST;
  });

  afterEach(() => vi.useRealTimers());

  async function botSaid(text: string) {
    reply = text;
    const own = snapshots;
    const voice = createVoiceConversation({ stt: engines.stt, tts: engines.tts, send, onChange: (s) => own.push(s) });
    voice.start();
    engines.mic().result('devam');
    await vi.advanceTimersByTimeAsync(0);
    return voice;
  }

  it('(3) okuma bittikten sonra seçenek listesinin yankısı gönderilmez; müşterinin seçimi gider', async () => {
    await botSaid(PAYMENT_LIST);
    engines.lastSpeech().onEnd();
    engines.mic().result('ödeme yöntemleri havale eft kapıda ödeme');
    await vi.advanceTimersByTimeAsync(0);
    expect(send).toHaveBeenCalledTimes(1);

    engines.mic().result('kapıda ödeme nakit');
    await vi.advanceTimersByTimeAsync(0);
    expect(send).toHaveBeenLastCalledWith('kapıda ödeme nakit');
  });

  it('(3) okurken söz kesme sayılan liste yankısı da gönderilmez', async () => {
    await botSaid(PAYMENT_LIST);
    engines.lastSpeech().onSentence?.(2);
    engines.mic().segment('ödeme yöntemleri havale eft');
    engines.mic().result('ödeme yöntemleri havale eft kapıda ödeme');
    await vi.advanceTimersByTimeAsync(0);
    expect(send).toHaveBeenCalledTimes(1);
  });

  it('(2) söz kesmeden gelen, çoğu botun cevabında geçen mesaj gönderilmez (demo yankı cümleleri)', async () => {
    await botSaid(FINAL);
    // Bot son cümleyi okuyor; ilk cümlenin kelimeleri "yakında" değil → söz kesme sayılır, ama mesaj botun kendi sözü.
    engines.lastSpeech().onSentence?.(3);
    engines.mic().segment('özet adres test kargo aras');
    // Okunan cümlenin çevresinde olmadığı için söz kesme sayıldı (okuma durdu)…
    expect(engines.tts.cancel).toHaveBeenCalled();
    engines.mic().result('özet adres test kargo aras kargo ödeme kapıda ödeme nakit');
    await vi.advanceTimersByTimeAsync(0);
    // …ama mesaj botun kendi sözü: gönderilmez.
    expect(send).toHaveBeenCalledTimes(1);
  });

  it('(2) söz kesmeyle söylenen yeni şey gider', async () => {
    await botSaid(FINAL);
    engines.mic().segment('hayır adresi değiştir');
    engines.mic().result('hayır adresi değiştir lütfen');
    await vi.advanceTimersByTimeAsync(0);
    expect(send).toHaveBeenLastCalledWith('hayır adresi değiştir lütfen');
  });

  it('okuma bittikten sonra cevaptaki tek seçeneği söylemek ("aras") gider', async () => {
    await botSaid('Kargo seçenekleri: 1) Aras Kargo, Ücretsiz. 2) Yurtiçi Kargo, 49,90 TL.');
    engines.lastSpeech().onEnd();
    engines.mic().result('aras');
    await vi.advanceTimersByTimeAsync(0);
    expect(send).toHaveBeenLastCalledWith('aras');
  });
});
