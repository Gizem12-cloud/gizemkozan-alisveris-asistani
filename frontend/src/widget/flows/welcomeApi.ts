import type { WidgetConfig } from '../config';
import { readMemberId } from '../platforms';
import { getVisitorId } from '../storage';
import type { ProductCard } from '../types';

// Karşılama (Tur A → birleştirme, 2026-11-22): tek yol, öneri servisi — POST /api/widget/recommendations
// (Recommendations::forIdentity: profil varsa ona göre, yoksa popüler, olay da yoksa yeni ürünler). Cevap: mağazanın
// platformu + 3 ürün + her ürünün sebebi ("Sepetine eklemiştin"); sebep kartta görünür. İstekte sadece mağaza anahtarı,
// ziyaretçi kimliği ve (varsa) üye numarası — geçmiş ucuyla aynı kimlik alanları; ad, e-posta, telefon gitmez.
// Ulaşılamazsa null: karşılama yine çıkar (ürünsüz).

const TIMEOUT_MS = 10_000;
const LIMIT = 3;
const MAX_REASON = 60;

// inChatOrder: sohbet içi son onay bayrağı (backend; cevapta yoksa null — bilinen değer korunur).
export type Welcome = { platform: string | null; products: ProductCard[]; inChatOrder: boolean | null };

export async function fetchWelcome(config: WidgetConfig): Promise<Welcome | null> {
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), TIMEOUT_MS);

  try {
    const res = await fetch(`${config.apiBase}/api/widget/recommendations`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'ngrok-skip-browser-warning': '1' },
      body: JSON.stringify({ store_key: config.storeKey, visitor_id: getVisitorId(), member_id: readMemberId(), limit: LIMIT }),
      // Mağazanın çerezleri bizim backend'e gitmesin.
      credentials: 'omit',
      signal: controller.signal,
    });
    if (!res.ok) return null;

    const data: unknown = await res.json();
    if (typeof data !== 'object' || data === null) return null;
    const d = data as Record<string, unknown>;

    const platform = typeof d.platform === 'string' && /^[a-z0-9_-]{1,32}$/.test(d.platform) ? d.platform : null;
    const reasons = typeof d.reasons === 'object' && d.reasons !== null ? (d.reasons as Record<string, unknown>) : {};
    const products = (Array.isArray(d.products) ? d.products.filter(isCard) : []).slice(0, LIMIT).map((card) => withReason(card, reasons[String(card.id)]));

    const features = typeof d.features === 'object' && d.features !== null ? (d.features as Record<string, unknown>) : {};
    const inChatOrder = typeof features.in_chat_order === 'boolean' ? features.in_chat_order : null;

    return { platform, products, inChatOrder };
  } catch {
    return null;
  } finally {
    window.clearTimeout(timer);
  }
}

function withReason(card: ProductCard, reason: unknown): ProductCard {
  return typeof reason === 'string' && reason.trim() !== '' ? { ...card, reason: reason.trim().slice(0, MAX_REASON) } : card;
}

function isCard(value: unknown): value is ProductCard {
  if (typeof value !== 'object' || value === null) return false;
  const p = value as Record<string, unknown>;
  return typeof p.id === 'number' && typeof p.name === 'string' && (p.price === null || typeof p.price === 'number' || typeof p.price === 'string');
}
