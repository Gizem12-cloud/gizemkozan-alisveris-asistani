import type { Agreement, OrderLine, PlaceOrderResult } from '../../checkout/types';
import { flushEventsNow, trackWidgetEvent } from '../../events';
import { endpointUrl, isRecord, pageLink, statusTextOf, storeRequest } from './common';
import { trackChatOrder } from './events';
import { noteTsoftStep, reportTsoftFailure } from './orderDiagnostics';
import { markOrderSessionStale } from './orderSession';
import { syncThemeCart } from './themeCart';

// T-Soft: sohbet içi son onay (2026-11-24; bayrak arkasında, varsayılan KAPALI — WIDGET_IN_CHAT_ORDER). Sıra, temanın
// ödeme sayfasının kendi sırası (block/_order.js, GET ile okundu: orderComplete → checkoutRequest → checkoutPayment →
// getApproveRequest):
//   1. GET order-v5/next-order/payment → {status: 1}
//   2. GET order-v5/next-order/approve → {status: 1}
//   3. POST order-v5/checkout (FormData: paymentId, serviceDate '', serviceId '', ts, csrf, paymentSubId — alt seçenek /
//      banka hesabı) → kart dışı yöntemlerde {status: 1} başarı; 0 / 2 (gizli form) / 3 (SMS onayı) / 4 (onay türü) /
//      -2 / state 95 → ödeme sayfası
//   4. GET order-v5/step/approve → {status, orderData: '{"transaction": "<sipariş no>", …}'}
// csrf: ödeme sayfasındaki gizli alan (#checkoutCSRFToken); widget başka sayfadaysa ödeme sayfasının HTML'i GET ile
// okunur. Değer sadece bu isteğe gider — hiçbir yere yazılmaz, bizim backend'e gitmez.
// Sadece havale / EFT (-1) ve kapıda ödeme (-3): kartla / ödeme kuruluşuyla ödenenler (kart bilgisi, 3D Secure,
// PCI-DSS) HER ZAMAN mağazanın ödeme sayfasında.
// Sözleşmeler: temanın açılır pencereleri (data-url) — order-v5/get-preliminary-information-form,
// get-distance-agreement, get-clarification-text (sonuncusu mağazada açıksa: get-summary → PERMISSIONS).

export const IN_CHAT_PAYMENTS = ['-1', '-3'];

const PLACE_FAILED = 'Sipariş burada tamamlanamadı; ödeme sayfasında devam edebilirsin.';
const BANK_NEEDED = 'Havale için banka hesabını ödeme sayfasında seçmelisin.';

const AGREEMENTS: { title: string; path: string; permission: string; always: boolean }[] = [
  { title: 'Ön Bilgilendirme Formu', path: '/srv/service/order-v5/get-preliminary-information-form', permission: 'ISACTIVEPRELIMINARYINFORMATIONFORM', always: true },
  { title: 'Mesafeli Satış Sözleşmesi', path: '/srv/service/order-v5/get-distance-agreement', permission: 'ISACTIVEDISTANCEAGREEMENT', always: true },
  { title: 'Aydınlatma Metni', path: '/srv/service/order-v5/get-clarification-text', permission: 'ISACTIVECLARIFICATIONTEXT', always: false },
];

// Ön bilgilendirme ve mesafeli satış her zaman (mağaza kapatmış olsa da müşteri metni görmeden onaylamaz); aydınlatma
// metni mağazada açıksa. Biri okunamazsa / boşsa null: son onay ödeme sayfasında.
export async function tsoftAgreements(): Promise<Agreement[] | null> {
  const summary = await storeRequest('GET', endpointUrl('ORDER_GET_SUMMARY', '/srv/service/order-v5/get-summary/'));
  const permissions = isRecord(summary?.body) && isRecord(summary.body.PERMISSIONS) ? summary.body.PERMISSIONS : {};
  const wanted = AGREEMENTS.filter((item) => item.always || String(permissions[item.permission] ?? '') === '1');

  const texts = await Promise.all(
    wanted.map(async (item) => {
      const response = await storeRequest('GET', item.path);
      if (response === null || response.httpStatus >= 400) return null;
      const text = agreementText(response.body);
      return text === null ? null : { title: item.title, text };
    }),
  );
  return texts.every((item): item is Agreement => item !== null) ? texts : null;
}

// Açılır pencerenin içeriği HTML (ya da HTML taşıyan JSON); düz yazıya çevrilir. Çok kısa metin sözleşme sayılmaz.
export function agreementText(body: unknown): string | null {
  let html: unknown = body;
  if (isRecord(body)) {
    if (body.status !== undefined && Number(body.status) === 0) return null;
    html = [body.html, body.content, body.data, body.text, body.statusText].find((value) => typeof value === 'string' && value.trim() !== '');
  }
  if (typeof html !== 'string') return null;
  const text = htmlToText(html);
  return text.length >= 40 ? text : null;
}

export function htmlToText(html: string): string {
  const doc = new DOMParser().parseFromString(html, 'text/html');
  doc.querySelectorAll('script, style, noscript, iframe').forEach((element) => element.remove());
  doc.querySelectorAll('br').forEach((element) => element.replaceWith('\n'));
  doc.querySelectorAll('p, div, li, tr, h1, h2, h3, h4, h5, h6, table, ul, ol').forEach((element) => element.append('\n'));
  doc.querySelectorAll('td, th').forEach((element) => element.append(' '));
  const text = doc.body?.textContent ?? '';
  return text
    .split('\n')
    .map((line) => line.replace(/[ \t\u00a0]+/g, ' ').trim())
    .filter((line, index, lines) => line !== '' || (index > 0 && lines[index - 1] !== ''))
    .join('\n')
    .trim();
}

// paymentTypes: seçilen kargonun get-payment-types cevabı (adaptörün hafızasında). Temanın kuralı (_order.js →
// getPayment): alt seçeneği olan yöntemde müşterinin seçimi, yoksa mağazanın varsayılanı (DEFAULT_VALUE == '1') ya da tek
// seçenek; alt seçeneksiz havalede banka hesabı BANK_LIST'ten (SELECTED == '1' ya da tek hesap). Bulunamazsa ödeme sayfası.
export async function tsoftPlaceOrder(input: { paymentId: string; optionId: string | null; lines?: OrderLine[] }, paymentTypes: unknown): Promise<PlaceOrderResult> {
  const site = (message: string = PLACE_FAILED): PlaceOrderResult => ({ status: 'site', message, url: pageLink('ORDER') });
  if (!IN_CHAT_PAYMENTS.includes(input.paymentId)) return site();

  const subId = paymentSubId(paymentTypes, input.paymentId, input.optionId);
  if (subId === null) return site(input.paymentId === '-1' ? BANK_NEEDED : PLACE_FAILED);

  const csrf = await checkoutToken();
  if (csrf === null) {
    logOrderStepFailure('checkout CSRF', null);
    return site();
  }

  for (const step of ['payment', 'approve']) {
    const response = await storeRequest('GET', endpointUrl('ORDER_NEXT_ORDER', '/srv/service/order-v5/next-order/', step));
    if (response === null || response.httpStatus >= 400 || !isRecord(response.body) || Number(response.body.status) !== 1) {
      logOrderStepFailure(`next-order/${step}`, response);
      return site(failureText(response?.body));
    }
    noteTsoftStep(`next-order/${step}`);
  }

  const form = new FormData();
  form.set('paymentId', input.paymentId);
  form.set('serviceDate', '');
  form.set('serviceId', '');
  form.set('ts', String(Date.now()));
  form.set('csrf', csrf);
  if (subId !== '') form.set('paymentSubId', subId);

  const result = await storeRequest('POST', endpointUrl('ORDER_CHECKOUT', '/srv/service/order-v5/checkout'), form);
  if (result === null || result.httpStatus >= 400 || !isRecord(result.body) || Number(result.body.status) !== 1 || Number(result.body.state) === 95) {
    logOrderStepFailure('checkout', result);
    return site(failureText(result?.body));
  }
  noteTsoftStep('checkout');
  // Sipariş oluştu: mağazanın sipariş süreci bitti; sonraki sipariş kartı adres bağlamadan önce tazeler (orderSession.ts).
  markOrderSessionStale();

  // Sipariş oluştu: numara onay sayfasının verisinden (okunamazsa numarasız başarı — sipariş yine de oluştu).
  const approve = await storeRequest('GET', endpointUrl('ORDER_STEP_APPROVE', '/srv/service/order-v5/step/approve'));
  if (approve === null || approve.httpStatus >= 400 || !isRecord(approve.body) || !approve.body.status) logOrderStepFailure('step/approve', approve);
  const orderNumber = orderNumberOf(approve?.body);

  // G7b: sipariş öncesi sepetteki her satır için order_complete (aynı sipariş numarası iki kez sayılmaz; izin kuralı
  // toplayıcıda); olaylar temanın sayacından ve sayfa yenilemesinden ÖNCE gönderilir (keepalive / beacon).
  trackChatOrder(orderNumber, input.lines ?? [], trackWidgetEvent);
  flushEventsNow();
  // Temanın sipariş sonrası yaptığı gibi (_order.js → getApproveRequest): sayaç sıfır, sepet göstergeleri yenilenir.
  syncThemeCart({ count: '0', total: '0,00' });

  return { status: 'ok', orderNumber, ordersUrl: pageLink('CUSTOMER_ORDER_LIST') };
}

// G7b: başarısız adım konsola sayfa başına bir kez (kişisel veri, CSRF, sipariş numarası yazılmaz; yalnız adım adı ve
// mağazanın durum kodu / HTTP durumu).
let failureLogged = false;

export function logOrderStepFailure(step: string, response: { httpStatus: number; body: unknown } | null): void {
  // 2026-12-15: ayrıca teşhis kaydının tek satırı (orderDiagnostics; kendi sayfa başına bir kez kuralıyla, console.error).
  reportTsoftFailure(step, response);
  if (failureLogged) return;
  failureLogged = true;
  const raw = response === null ? 'yok' : isRecord(response.body) && response.body.status !== undefined ? String(response.body.status) : String(response.httpStatus);
  const status = /^-?[\w.]{1,12}$/.test(raw) ? raw : 'yok';
  console.warn(`[tsoftchat] sipariş adımı başarısız: ${step}, status ${status}`);
}

// Testler için.
export function resetOrderFailureLogForTest(): void {
  failureLogged = false;
}

// '' : alt seçenek yok (gönderilmez); null: gerekli ama bilinmiyor.
export function paymentSubId(paymentTypes: unknown, paymentId: string, optionId: string | null): string | null {
  const list = isRecord(paymentTypes) && Array.isArray(paymentTypes.PAYMENT_LIST) ? paymentTypes.PAYMENT_LIST : null;
  const payment = list?.find((item) => isRecord(item) && String(item.ID) === paymentId);
  if (!isRecord(payment)) return null;
  const options = Array.isArray(payment.OPTIONS) ? payment.OPTIONS.filter(isRecord) : [];
  if (options.length === 0) {
    if (paymentId !== '-1') return '';
    const banks = isRecord(paymentTypes) && Array.isArray(paymentTypes.BANK_LIST) ? paymentTypes.BANK_LIST.filter(isRecord) : [];
    const bank = banks.find((item) => String(item.SELECTED ?? '') === '1') ?? (banks.length === 1 ? banks[0] : undefined);
    return bank && bank.ID !== undefined && bank.ID !== null ? String(bank.ID) : null;
  }

  if (optionId !== null) return options.some((option) => String(option.ID) === optionId) ? optionId : null;
  const fallback = options.find((option) => String(option.DEFAULT_VALUE ?? '') === '1') ?? (options.length === 1 ? options[0] : undefined);
  return fallback && fallback.ID !== undefined && fallback.ID !== null ? String(fallback.ID) : null;
}

export function orderNumberOf(body: unknown): string | null {
  if (!isRecord(body)) return null;
  let data: unknown = body.orderData;
  if (typeof data === 'string') {
    try {
      data = JSON.parse(data);
    } catch {
      return null;
    }
  }
  if (!isRecord(data)) return null;
  const value = data.transaction ?? data.orderCode ?? data.order_code ?? data.ORDER_CODE;
  return typeof value === 'string' || typeof value === 'number' ? String(value).trim() || null : null;
}

// Ödeme sayfasındaki gizli alan; widget başka sayfadaysa ödeme sayfasının HTML'inden (GET).
async function checkoutToken(): Promise<string | null> {
  const here = document.querySelector<HTMLInputElement>('#checkoutCSRFToken')?.value?.trim();
  if (here) return here;

  const orderPath = pageLink('ORDER');
  if (orderPath === null) return null;
  const response = await storeRequest('GET', orderPath);
  if (response === null || response.httpStatus >= 400 || typeof response.body !== 'string') return null;
  const doc = new DOMParser().parseFromString(response.body, 'text/html');
  const input = doc.querySelector('#checkoutCSRFToken');
  const value = input?.getAttribute('value')?.trim();
  return value ? value : null;
}

function failureText(body: unknown): string {
  const text = statusTextOf(body) ?? (isRecord(body) && typeof body.transactionMessage === 'string' && body.transactionMessage.trim() !== '' ? body.transactionMessage.trim() : null);
  return text ? `${text} Siparişi ödeme sayfasında tamamlayabilirsin.` : PLACE_FAILED;
}
