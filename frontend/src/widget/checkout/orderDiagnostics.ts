import { maskKnownPersonalData, maskPersonalData } from '../personalData';

// Sipariş akışının teşhis kaydı (2026-12-15, Gizem): sipariş akışında bir adım başarısız olursa konsola SAYFA BAŞINA BİR
// KEZ, kopyalanabilir tek satır — bayrağa bağlı değil, her zaman:
//   [tsoftchat] sipariş hatası | adım: <ad> | HTTP <kod> | status <değer> | mesaj: <mağazanın mesajı> | önceki adım: <ad> |
//   bu sohbette kaçıncı sipariş: <n>
// Kişisel veri yazılmaz: mağazanın mesajı widget'ın maskeleyicisinden geçer (e-posta, telefon, T.C. no, kart, adres
// kalıpları; bilinen ad soyad / kayıtlı adres parçaları), tek satıra indirilir ve kısaltılır. Adım adları sabit (uç adı),
// kimlik / token / sipariş numarası içermez. Platformdan bağımsız: adaptör adım adını ve mağazanın cevabından okunanları verir.
//
// Gün işi G7b'nin satırı ("[tsoftchat] sipariş adımı başarısız: …", console.warn) olduğu gibi kalır; bu satır ayrı
// (console.error) yazılır.
//
// 2026-12-15 (H7, Gizem: "her başarısız yol yazar"): "bir kez" artık SİPARİŞ DENEMESİ başına — her sipariş kartı
// açılınca (startOrderAttempt) yeniden yazılabilir; aynı denemede ilk başarısızlık yazılır (sonrakiler çoğu zaman onun
// sonucu). Kartın kendi "tamamlanamadı / ödeme sayfasında devam et" sonları da (adaptör yazmadıysa) satır yazar
// (reportOrderFailure, adım "kart: …"); kartın beklenmeyen hatası adım "kart: sipariş onayı", mesaj "istisna: <tür>".

export type OrderFailure = { httpStatus: number | null; status: string | null; message: string | null };

const MAX_MESSAGE = 160;

let logged = false;
let previousStep: string | null = null;
let ordinal = 1;

// Sipariş kartı açıldı: yeni deneme (bu denemenin ilk başarısızlığı yazılır).
export function startOrderAttempt(): void {
  logged = false;
}

// Kart açılınca: bu sohbette kaçıncı sipariş hazırlığı (tamamlanmış kartlar + 1).
export function setOrderOrdinal(value: number): void {
  if (Number.isInteger(value) && value > 0) ordinal = value;
}

// Başarılı adım (bir sonraki hatanın "önceki adım"ı).
export function noteOrderStep(step: string): void {
  previousStep = cleanStep(step);
}

export function reportOrderFailure(step: string, failure: OrderFailure): void {
  const name = cleanStep(step);
  if (!logged) {
    logged = true;
    console.error(orderFailureLine(name, failure));
  }
  previousStep = name;
}

export function orderFailureLine(step: string, failure: OrderFailure): string {
  const http = failure.httpStatus === null ? 'yok' : String(failure.httpStatus);
  const status = failure.status !== null && /^-?[\w.]{1,12}$/.test(failure.status) ? failure.status : 'yok';
  const message = failure.message === null ? '' : safeMessage(failure.message);
  return [
    '[tsoftchat] sipariş hatası',
    `adım: ${cleanStep(step)}`,
    `HTTP ${http}`,
    `status ${status}`,
    `mesaj: ${message === '' ? 'yok' : message}`,
    `önceki adım: ${previousStep ?? 'yok'}`,
    `bu sohbette kaçıncı sipariş: ${ordinal}`,
  ].join(' | ');
}

function safeMessage(text: string): string {
  const flat = text.replace(/<[^>]*>/g, ' ').replace(/[|\s]+/g, ' ').trim();
  const masked = maskKnownPersonalData(maskPersonalData(flat));
  return masked.length > MAX_MESSAGE ? `${masked.slice(0, MAX_MESSAGE - 1)}…` : masked;
}

function cleanStep(step: string): string {
  return step.replace(/[|\s]+/g, ' ').trim().slice(0, 40) || 'yok';
}

// Testler için.
export function resetOrderDiagnosticsForTest(): void {
  logged = false;
  previousStep = null;
  ordinal = 1;
}
