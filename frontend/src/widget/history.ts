import { WidgetApiError } from './api';
import type { WidgetConfig } from './config';
import { readMemberId } from './platforms';
import { getVisitorId, parseMessages } from './storage';
import type { WidgetMessage } from './types';

// Sprint Bölüm 2 — "Geçmiş" paneli: önceki sohbetlerin listesi ve seçilen sohbetin mesajları (POST /api/widget/history,
// /api/widget/history/{id}). Kimlikler gövdede (adreste değil). Girişli üyede sohbetler üyeyle, değilse ziyaretçi
// kimliğiyle eşleşir (backend: ConversationAccess). Mağazanın çerezleri gitmez (credentials: omit).

const TIMEOUT_MS = 15_000;

export type HistoryItem = {
  id: number;
  title: string;
  messageCount: number;
  lastMessageAt: string | null;
};

export type HistoryConversation = {
  conversationId: number;
  platform: string | null;
  messages: WidgetMessage[];
};

export async function fetchHistoryList(config: WidgetConfig): Promise<HistoryItem[]> {
  const data = await post(config, '/api/widget/history');
  const list = isRecord(data) && Array.isArray(data.conversations) ? data.conversations : [];

  return list.flatMap((item): HistoryItem[] => {
    if (!isRecord(item) || typeof item.id !== 'number' || !Number.isInteger(item.id) || typeof item.title !== 'string') {
      return [];
    }

    return [
      {
        id: item.id,
        title: item.title,
        messageCount: typeof item.message_count === 'number' ? item.message_count : 0,
        lastMessageAt: typeof item.last_message_at === 'string' ? item.last_message_at : null,
      },
    ];
  });
}

export async function fetchHistoryConversation(config: WidgetConfig, id: number): Promise<HistoryConversation> {
  const data = await post(config, `/api/widget/history/${encodeURIComponent(String(id))}`);

  if (!isRecord(data) || typeof data.conversation_id !== 'number') {
    throw new WidgetApiError('unavailable');
  }

  return {
    conversationId: data.conversation_id,
    platform: typeof data.platform === 'string' && /^[a-z0-9_-]{1,32}$/.test(data.platform) ? data.platform : null,
    messages: parseMessages(data.messages),
  };
}

// "22 Kas 14:05" — listede tarih; bozuk tarih boş.
export function formatHistoryDate(iso: string | null): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';

  return date.toLocaleString('tr-TR', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
}

async function post(config: WidgetConfig, path: string): Promise<unknown> {
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), TIMEOUT_MS);

  try {
    const res = await fetch(`${config.apiBase}${path}`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'ngrok-skip-browser-warning': '1',
      },
      body: JSON.stringify({ store_key: config.storeKey, visitor_id: getVisitorId(), member_id: readMemberId() }),
      credentials: 'omit',
      signal: controller.signal,
    });

    if (!res.ok) {
      throw new WidgetApiError(res.status === 404 ? 'not_found' : res.status === 429 ? 'rate_limited' : res.status === 403 ? 'forbidden' : 'unavailable');
    }

    return await res.json();
  } catch (err) {
    throw err instanceof WidgetApiError ? err : new WidgetApiError('unavailable');
  } finally {
    window.clearTimeout(timer);
  }
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}
