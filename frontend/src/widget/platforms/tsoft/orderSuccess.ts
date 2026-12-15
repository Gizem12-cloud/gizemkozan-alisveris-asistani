import type { BankAccount, OrderSuccess } from '../../checkout/types';
import { maskKnownPersonalData } from '../../personalData';
import { isRecord, pageLink, readGlobal } from './common';
import { orderDigest } from './events';
import { isTsoftOrderSuccessPage } from './paymentOption';
import { decodeStoreHtml, htmlToText } from './placeOrder';

// T-Soft: siparişin başarı mesajı mağazanın kendi metniyle (2026-12-15, H5, Gizem).
//
// Ödeme listesi (get-payment-types → PAYMENT_LIST[]) her yöntem için sipariş sonrası metni SUCCESSDECLERATION (HTML)
// taşır; yer tutucular %AD% %SOYAD% %SIPARIS_NO% %TOPLAM_FIYAT% %EXCHANGE_BIRIM%. Widget'ın mesajı:
//   - "Sayın %AD% %SOYAD%" hitabı ve ad / soyad yer tutucuları çıkarılır (ad sohbete yazılmaz; mesaj oturum kaydına
//     girer), %SIPARIS_NO% / %TOPLAM_FIYAT% / %EXCHANGE_BIRIM% doldurulur, düz metne çevrilir.
//   - Sipariş numarası yoksa metin kullanılmaz (bugünkü mesaj); toplam bilinmiyorsa toplamın geçtiği satır atılır.
//   - Son bekçi: bilinen ad soyad / adres parçaları maskelenir ("[ad]").
// Mesaj yalnız widget'ta (sohbet geçmişi sessionStorage); backend'e ve modele gitmez.
//
// Başarı sayfası (H3'teki işaretler; ödeme sayfasından verilen sipariş): temanın sipariş uygulaması (BLOCK_JS._ORDER,
// block/_order.js → getApproveRequest) step/approve cevabını okuyup callbacks.order.approve(orderData) çağırır. Widget
// o kancaya bağlanır (ve yüklendiğinde onay zaten okunmuşsa uygulamanın durumundan okur): sipariş numarası
// orderData.transaction, metin seçili yöntemin (PAYMENT ya da paymentList[paymentId]) SUCCESSDECLERATION'ı, havalede
// hesap bankList'ten (yöntemin SELECT_OPTION'ı). Sayfa sıfırdan yüklendiyse (ör. ödeme kuruluşundan dönüş) temanın
// ödeme listesi boş olabilir — o zaman bugünkü mesaj. Mağazaya istek atılmaz.
// Aynı sipariş için bir kez: sipariş numarasının özeti sessionStorage'da işaret (order_complete'in tekrar sayılmama
// kuralıyla aynı yöntem, ayrı anahtar; numara düz yazılmaz).

declare const BLOCK_JS: unknown;
declare const callbacks: unknown;

const SHOWN_PREFIX = 'tsoftchat:order-msg:';
const PERSONAL = /%AD%|%SOYAD%/gu;
// "Sayın" + (etiketler / boşluk / tırnak) + %AD% + … + %SOYAD% + (kapanan etiket / tırnak) + noktalama. Gerçek biçim (D2):
// <p>Sayın <strong>"%AD% %SOYAD%"</strong>, siparişiniz başarıyla kaydedildi.
const GREETING = /Sayın(?:\s|&nbsp;|<[^>]*>|["“”])*%AD%(?:\s|&nbsp;|<[^>]*>|["“”])*(?:%SOYAD%)?(?:\s|&nbsp;|<\/[^>]*>|["“”])*[,!:.]?\s*/giu;
// Sohbette işlemeyen yönlendirme bağlantıları ("Alışverişe dönmek için tıklayınız"): bağlantı metni "tıkla…" ise atılır.
const CLICK_LINK = /tıkla(?:yınız|yın|yin|yiniz)?\b/iu;

export type SuccessData = { orderNumber: string | null; total: number | null; currency: string | null };

export function tsoftSuccessText(template: unknown, data: SuccessData): string | null {
  if (typeof template !== 'string' || template.trim() === '') return null;
  if (/%SIPARIS_NO%/u.test(template) && !data.orderNumber) return null;

  const filled = decodeStoreHtml(template)
    .replace(GREETING, '')
    .replace(PERSONAL, '')
    .replace(/%SIPARIS_NO%/gu, escapeHtml(data.orderNumber ?? ''))
    .replace(/%EXCHANGE_BIRIM%/gu, escapeHtml(data.currency ?? 'TL'));
  const lines = htmlToText(withoutClickLinks(filled.replace(/%TOPLAM_FIYAT%/gu, data.total === null ? '\uE000' : escapeHtml(amount(data.total)))))
    .split('\n')
    // Toplam bilinmiyorsa o satır atılır; adı boşalmış hitap ("Sayın "",") ve boş tırnaklar atılır.
    .filter((line) => !line.includes('\uE000'))
    .map((line) => line.replace(/^Sayın[\s"“”]*(?:[,!:.]\s*|$)/u, '').replace(/["“”]\s*["“”]/gu, ''))
    .map((line) => line.replace(/%[A-Z_]+%/gu, '').replace(/\s+([,.!:])/gu, '$1').replace(/^[\s,.!:]+/u, '').trim());
  const text = lines
    .filter((line, index, all) => line !== '' || (index > 0 && all[index - 1] !== ''))
    .join('\n')
    .trim();
  if (text === '') return null;
  // Hitap çıkınca cümle küçük harfle başlayabilir ("siparişiniz …").
  return maskKnownPersonalData(text.charAt(0).toLocaleUpperCase('tr') + text.slice(1));
}

function withoutClickLinks(html: string): string {
  const doc = new DOMParser().parseFromString(html, 'text/html');
  doc.querySelectorAll('a').forEach((link) => {
    if (CLICK_LINK.test(link.textContent ?? '')) link.remove();
  });
  return doc.body?.innerHTML ?? html;
}

// Aynı sipariş numarası için ilk çağrı true (işaretler); sonrakiler false. Depolama kapalıysa her zaman true.
export function markSuccessShown(orderNumber: string): boolean {
  try {
    const key = SHOWN_PREFIX + orderDigest(orderNumber);
    if (window.sessionStorage.getItem(key)) return false;
    window.sessionStorage.setItem(key, '1');
  } catch {
    // Depolama kapalı: yenilemede tekrar gösterilebilir.
  }
  return true;
}

// Başarı sayfası: temanın onay kancası + yüklenince bir kez durum. Dönüş: aboneliği bırakır.
export function watchTsoftOrderSuccess(onSuccess: (result: OrderSuccess) => void): () => void {
  let active = true;
  const deliver = (orderData?: unknown) => {
    if (!active) return;
    const result = approvedOrder(orderData);
    if (result === null || result.orderNumber === null || !markSuccessShown(result.orderNumber)) return;
    onSuccess(result);
  };

  const hooks = readGlobal(() => (typeof callbacks === 'undefined' ? undefined : callbacks));
  const list = isRecord(hooks) && isRecord(hooks.order) ? hooks.order.approve : undefined;
  // Tema kancayı onay verisini kendi durumuna yazdıktan sonra çağırır; yine de bir sonraki tura bırakılır.
  if (Array.isArray(list)) list.push((orderData: unknown) => setTimeout(() => deliver(orderData), 0));
  if (isTsoftOrderSuccessPage()) deliver();

  return () => {
    active = false;
  };
}

// Temanın onay verisi + seçili ödeme → başarı sonucu; onay okunmadıysa null.
export function approvedOrder(orderDataArg?: unknown): OrderSuccess | null {
  const app = orderApp();
  const approve = app && isRecord(app.approve) ? app.approve : null;
  let orderData: unknown = isRecord(orderDataArg) ? orderDataArg : approve?.orderData;
  if (typeof orderData === 'string') {
    try {
      orderData = JSON.parse(orderData);
    } catch {
      orderData = null;
    }
  }
  if (!isRecord(orderData)) return null;
  const orderNumber = idText(orderData.transaction ?? orderData.orderCode ?? orderData.ORDER_CODE);
  if (orderNumber === null) return null;

  const paymentList = app && Array.isArray(app.paymentList) ? app.paymentList.filter(isRecord) : [];
  const paymentId = app ? idText(app.paymentId) : null;
  // Tema setPayment'ta PAYMENT = ödeme listesindeki kayıt (block/_order.js); metni yoksa listeden aynı kimlikli kayıt.
  const selected = app && isRecord(app.PAYMENT) ? app.PAYMENT : null;
  const id = idText(selected?.ID) ?? paymentId;
  const payment = selected && 'SUCCESSDECLERATION' in selected ? selected : paymentList.find((item) => idText(item.ID) === id) ?? selected;
  const bank = payment !== null && idText(payment.ID) === '-1' ? selectedBank(app, payment) : null;
  const total = orderTotal(orderData);
  const message = payment !== null ? tsoftSuccessText(payment.SUCCESSDECLERATION, { orderNumber, total, currency: bank?.currency ?? null }) : null;
  return { orderNumber, message, bank, ordersUrl: pageLink('CUSTOMER_ORDER_LIST') };
}

// Havalede temanın seçili hesabı (yöntemin SELECT_OPTION'ı) — mağazanın bilgisi.
function selectedBank(app: Record<string, unknown> | null, payment: Record<string, unknown>): BankAccount | null {
  const banks = app && Array.isArray(app.bankList) ? app.bankList.filter(isRecord) : [];
  const id = idText(payment.SELECT_OPTION);
  const item = banks.find((bank) => idText(bank.ID) === id) ?? banks.find((bank) => String(bank.SELECTED ?? '') === '1') ?? (banks.length === 1 ? banks[0] : undefined);
  return item ? bankAccountOf(item) : null;
}

export function bankAccountOf(item: Record<string, unknown>): BankAccount {
  const value = (raw: unknown) => (typeof raw === 'string' && raw.trim() !== '' ? raw.trim().slice(0, 80) : typeof raw === 'number' ? String(raw) : null);
  return {
    bank: value(item.NAME ?? item.BANK_NAME ?? item.TITLE) ?? 'Banka hesabı',
    branch: value(item.BRANCH),
    owner: value(item.ACCOUNT_OWNER),
    iban: typeof item.IBAN === 'string' && item.IBAN.trim() !== '' ? item.IBAN.replace(/\s+/g, ' ').trim().slice(0, 42) : null,
    accountNumber: value(item.ACCOUNT_NUMBER),
    currency: value(item.CURRENCY),
  };
}

// Onay verisinde toplam (alan adı temada sabit değil; bilinen adlar denenir). Bulunamazsa null.
function orderTotal(orderData: Record<string, unknown>): number | null {
  for (const key of ['total', 'totalPrice', 'total_price', 'TOTAL', 'TOTAL_PRICE', 'orderTotal', 'value', 'revenue']) {
    const raw = orderData[key];
    const number = typeof raw === 'number' ? raw : typeof raw === 'string' && raw.trim() !== '' ? Number(raw.replace(',', '.')) : NaN;
    if (Number.isFinite(number) && number > 0) return Math.round(number * 100) / 100;
  }
  return null;
}

function orderApp(): Record<string, unknown> | null {
  const blocks = readGlobal(() => (typeof BLOCK_JS === 'undefined' ? undefined : BLOCK_JS));
  const app = isRecord(blocks) ? blocks._ORDER : undefined;
  return isRecord(app) ? app : null;
}

function idText(value: unknown): string | null {
  if (typeof value === 'number' && Number.isFinite(value)) return String(value);
  return typeof value === 'string' && value.trim() !== '' ? value.trim().slice(0, 40) : null;
}

function amount(value: number): string {
  return value.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function escapeHtml(text: string): string {
  return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}
