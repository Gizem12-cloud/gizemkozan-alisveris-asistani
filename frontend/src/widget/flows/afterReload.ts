// Girişten / üyelikten sonra sayfa yenilenir (Gizem, 2026-10-21 — tema da böyle yapıyor; oturum çerezi ve sepet
// token'ı değişebilir). Yenilemeden önce küçük bir işaret yazılır; yeni sayfada widget açık gelir, "Hoş geldin {Ad}"
// der ve gerekiyorsa siparişe devam eder. İşarette kişisel veri yok; ayrı anahtar (sohbet kaydına dokunmaz).

const KEY = 'tsoftchat:flow-after';
// Eski bir işaret (sekme saatlerce açık kaldıysa) yeni bir sayfada sürpriz yapmasın.
const MAX_AGE_MS = 5 * 60 * 1000;

export type AfterReload = {
  kind: 'login' | 'register';
  then: 'checkout' | null;
};

export function markAfterReload(storeKey: string, after: AfterReload): void {
  try {
    window.sessionStorage.setItem(KEY, JSON.stringify({ storeKey, kind: after.kind, then: after.then, at: Date.now() }));
  } catch {
    // Depolama kapalı: sayfa yenilenir, karşılama olağan akışla gelir.
  }
}

// Okur ve siler (bir kez çalışır).
export function takeAfterReload(storeKey: string): AfterReload | null {
  try {
    const raw = window.sessionStorage.getItem(KEY);
    if (raw === null) return null;
    window.sessionStorage.removeItem(KEY);

    const data: unknown = JSON.parse(raw);
    if (typeof data !== 'object' || data === null) return null;
    const d = data as Record<string, unknown>;

    if (d.storeKey !== storeKey || (d.kind !== 'login' && d.kind !== 'register')) return null;
    if (typeof d.at !== 'number' || Date.now() - d.at > MAX_AGE_MS || d.at > Date.now() + 60_000) return null;

    return { kind: d.kind, then: d.then === 'checkout' ? 'checkout' : null };
  } catch {
    return null;
  }
}
