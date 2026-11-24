import type { WidgetConfig } from './config';
import { readMemberId, type PageContext } from './platforms';
import { getVisitorId } from './storage';
import type { WidgetChatResponse } from './types';

// Backend'in Ollama zaman aşımı 45 sn; üstüne pay.
const TIMEOUT_MS = 55_000;

export type WidgetErrorKind = 'forbidden' | 'not_found' | 'invalid' | 'rate_limited' | 'unavailable';

export class WidgetApiError extends Error {
  readonly kind: WidgetErrorKind;
  readonly retryAfter: number | null;

  constructor(kind: WidgetErrorKind, retryAfter: number | null = null) {
    super(`tsoftchat: ${kind}`);
    this.kind = kind;
    this.retryAfter = retryAfter;
  }
}

// Düz fetch, kimlik başlığı yok. (Eski sitenin api/axios.ts'i — repo ayırmada site reposunda kaldı — localStorage.token'ı
// Bearer olarak ekliyordu; mağaza sayfasında o anahtar mağazanın kendi token'ı olabilir ve bizim backend'e sızardı.
// Widget'a böyle bir istemci eklenmez.)
export async function sendWidgetMessage(
  config: WidgetConfig,
  message: string,
  conversationId: number | null,
  context: PageContext,
): Promise<WidgetChatResponse> {
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), TIMEOUT_MS);

  try {
    const res = await fetch(`${config.apiBase}/api/widget/chat`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'ngrok-skip-browser-warning': '1',
      },
      body: JSON.stringify({
        store_key: config.storeKey,
        visitor_id: getVisitorId(),
        // Sprint Bölüm 2: giriş yapmış üyenin kimliği (sohbet üyeyle eşleşir); yoksa alan gitmez.
        member_id: readMemberId(),
        conversation_id: conversationId ?? undefined,
        message,
        context: Object.keys(context).length > 0 ? context : undefined,
      }),
      // Mağazanın çerezleri bizim backend'e gitmesin.
      credentials: 'omit',
      signal: controller.signal,
    });

    if (!res.ok) {
      throw errorFor(res);
    }

    const data: unknown = await res.json();
    if (!isChatResponse(data)) {
      throw new WidgetApiError('unavailable');
    }

    return { ...data, products: data.products ?? [], actions: data.actions ?? [] };
  } catch (err) {
    // Ağ hatası, CORS reddi, zaman aşımı, JSON olmayan cevap (ör. ngrok uyarı sayfası) → ulaşılamıyor.
    throw err instanceof WidgetApiError ? err : new WidgetApiError('unavailable');
  } finally {
    window.clearTimeout(timer);
  }
}

function errorFor(res: Response): WidgetApiError {
  switch (res.status) {
    case 403:
      return new WidgetApiError('forbidden');
    case 404:
      // Sadece backend'in kendi (JSON) 404'ü "sohbet bulunamadı" demek; ngrok'un HTML hata sayfası değil.
      return new WidgetApiError(isJson(res) ? 'not_found' : 'unavailable');
    case 422:
      return new WidgetApiError('invalid');
    case 429: {
      const seconds = Number(res.headers.get('Retry-After'));
      return new WidgetApiError('rate_limited', Number.isFinite(seconds) && seconds > 0 ? seconds : null);
    }
    default:
      return new WidgetApiError('unavailable');
  }
}

// products/actions eksikse boş liste sayılır (ör. Ollama yedek cevabı).
type RawChatResponse = Omit<WidgetChatResponse, 'products' | 'actions'> &
  Partial<Pick<WidgetChatResponse, 'products' | 'actions'>>;

function isJson(res: Response): boolean {
  return (res.headers.get('Content-Type') ?? '').includes('application/json');
}

function isChatResponse(data: unknown): data is RawChatResponse {
  if (typeof data !== 'object' || data === null) return false;
  const d = data as Record<string, unknown>;

  return typeof d.conversation_id === 'number' && typeof d.reply === 'string';
}
