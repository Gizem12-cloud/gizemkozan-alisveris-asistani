import { noteOrderStep, reportOrderFailure } from '../../checkout/orderDiagnostics';
import { isRecord, type StoreResponse } from './common';

// T-Soft cevabından teşhis kaydının alanları (checkout/orderDiagnostics.ts): HTTP kodu, gövdedeki status, mağazanın
// mesajı (statusText ya da message; "reason" varsa ve farklıysa parantez içinde — ör. "Lütfen sayfayı yenileyiniz.
// (sayfayı yenileyin)"). Gövdenin geri kalanı (müşteri verisi olabilir) okunmaz.
export function reportTsoftFailure(step: string, response: StoreResponse | null): void {
  const body = response !== null && isRecord(response.body) ? response.body : null;
  const status = body !== null && body.status !== undefined && body.status !== null ? String(body.status) : null;
  const text = body !== null ? firstText(body.statusText, body.message, body.transactionMessage) : null;
  const reason = body !== null ? firstText(body.reason) : null;
  const message = text !== null && reason !== null && reason !== text ? `${text} (${reason})` : (text ?? reason);
  reportOrderFailure(step, { httpStatus: response === null ? null : response.httpStatus, status, message });
}

export function noteTsoftStep(step: string): void {
  noteOrderStep(step);
}

function firstText(...values: unknown[]): string | null {
  const found = values.find((value): value is string => typeof value === 'string' && value.trim() !== '');
  return found === undefined ? null : found.trim();
}
