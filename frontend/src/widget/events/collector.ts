// Sprint Bölüm 3 — olay toplayıcının platformdan bağımsız çekirdeği: kuyruk, toplu gönderim, sayfa kapanırken
// sendBeacon, izin kapısı. Mağaza sayfasından okuma (hangi olay, hangi kimlik) platforms/<platform>/events.ts'te.
//
// Sadece alışveriş olayları: sayfa/ürün/kategori görüntüleme, arama, sepete ekleme/çıkarma, sipariş tamamlandı. Fare
// hareketi, tıklama, tuş vuruşu, sayfa adresi, kişisel veri (ad, e-posta, telefon, adres, sipariş no) TOPLANMAZ.
// İzin yoksa hiçbir olay kuyruğa bile girmez (kaydedilip sonra gönderilmez).

export type EventType =
  | 'page_view'
  | 'product_view'
  | 'category_view'
  | 'search'
  | 'add_to_cart'
  | 'remove_from_cart'
  | 'order_complete';

// Backend'in kabul ettiği alanlar (WidgetEventsRequest; fazladan anahtar 422).
export type TrackedEvent = {
  type: EventType;
  // Tarayıcının saati (ms); backend gönderme anına göre saat farkını düzeltir.
  at: number;
  page_type?: string;
  product_id?: string;
  product_code?: string;
  variant_id?: string;
  category_id?: string;
  query?: string;
  quantity?: number;
  price?: number;
};

export type EventInput = Omit<TrackedEvent, 'at'>;

export type Consent = {
  granted(): boolean;
  // İzin sonradan verilirse (çerez bandı) bir kez çağrılır.
  onGrant(callback: () => void): void;
};

export type CollectorOptions = {
  endpoint: string;
  storeKey: string;
  visitorId: () => string;
  memberId: () => string | undefined;
  consent: Consent;
  now?: () => number;
  // Kuyruk bu kadar olunca hemen, değilse en geç flushMs sonra gönderilir.
  batchSize?: number;
  flushMs?: number;
  fetchImpl?: typeof fetch;
  beaconImpl?: (url: string, data: Blob) => boolean;
};

const MAX_PER_REQUEST = 50;
const MAX_QUEUE = 100;
// Tarayıcılar keepalive isteklerinin gövdesini toplamda 64 KB ile sınırlar; pay bırakılır.
const KEEPALIVE_MAX_BYTES = 60_000;
const ID_PATTERN = /^[A-Za-z0-9_.:-]{1,64}$/;

export class EventCollector {
  private queue: TrackedEvent[] = [];
  private timer: ReturnType<typeof setTimeout> | null = null;
  private readonly opts: Required<Omit<CollectorOptions, 'fetchImpl' | 'beaconImpl'>> &
    Pick<CollectorOptions, 'fetchImpl' | 'beaconImpl'>;

  constructor(options: CollectorOptions) {
    this.opts = { now: () => Date.now(), batchSize: 20, flushMs: 5000, ...options };
  }

  track(input: EventInput): void {
    if (!this.opts.consent.granted()) return;

    const event = sanitize({ ...input, at: this.opts.now() });
    if (event === null) return;

    this.queue.push(event);
    if (this.queue.length > MAX_QUEUE) this.queue.splice(0, this.queue.length - MAX_QUEUE);

    if (this.queue.length >= this.opts.batchSize) {
      void this.flush();
    } else if (this.timer === null) {
      this.timer = setTimeout(() => void this.flush(), this.opts.flushMs);
    }
  }

  // Sayfa kapanırken: önce keepalive fetch — tarayıcı sayfa kapansa da tamamlar ve ngrok başlığını taşıyabilir (ngrok
  // ücretsiz tünelinde başlıksız istek uyarı sayfasına takılır; bağımsız inceleme, 2026-11-22). sendBeacon sadece yedek:
  // fetch yoksa, gövde keepalive sınırını aşıyorsa ya da istek reddedilirse (ağ hatası; keepalive + CORS ön isteğini
  // desteklemeyen tarayıcı). Beacon özel başlık koyamaz → gövde text/plain JSON (backend DecodeBeaconBody çözer).
  flushOnExit(): void {
    this.clearTimer();
    while (this.queue.length > 0) {
      this.sendOnExit(this.body(this.queue.splice(0, MAX_PER_REQUEST)));
    }
  }

  private sendOnExit(body: string): void {
    const fetchImpl = this.fetchFn();

    if (fetchImpl && new TextEncoder().encode(body).length <= KEEPALIVE_MAX_BYTES) {
      try {
        void fetchImpl(this.opts.endpoint, this.init(body, true)).catch(() => this.beacon(body));
        return;
      } catch {
        // Senkron hata (keepalive desteklenmiyor): beacon'a düşülür.
      }
    }

    this.beacon(body);
  }

  private beacon(body: string): boolean {
    const beacon = this.opts.beaconImpl ?? defaultBeacon();

    return beacon !== null && beacon(this.opts.endpoint, new Blob([body], { type: 'text/plain;charset=UTF-8' }));
  }

  async flush(): Promise<void> {
    this.clearTimer();
    while (this.queue.length > 0) {
      const batch = this.queue.splice(0, MAX_PER_REQUEST);
      const ok = await this.post(this.body(batch), false);
      if (!ok) {
        // Ağ hatası: bir sonraki gönderimde tekrar denenir (kuyruk sınırlı); sunucu reddettiyse (4xx) atılır.
        return;
      }
    }
  }

  pending(): number {
    return this.queue.length;
  }

  private body(events: TrackedEvent[]): string {
    return JSON.stringify({
      store_key: this.opts.storeKey,
      visitor_id: this.opts.visitorId(),
      member_id: this.opts.memberId(),
      sent_at: this.opts.now(),
      events,
    });
  }

  // true: gönderildi ya da sunucu reddetti (tekrar denenmez); false: ağ hatası (kuyruğa geri).
  private async post(body: string, keepalive: boolean): Promise<boolean> {
    const fetchImpl = this.fetchFn();
    if (!fetchImpl) return true;

    try {
      await fetchImpl(this.opts.endpoint, this.init(body, keepalive));
      return true;
    } catch {
      if (!keepalive) {
        const events = (JSON.parse(body) as { events: TrackedEvent[] }).events;
        this.queue = [...events, ...this.queue].slice(-MAX_QUEUE);
      }
      return false;
    }
  }

  private init(body: string, keepalive: boolean): RequestInit {
    return {
      method: 'POST',
      headers: { 'Content-Type': 'text/plain;charset=UTF-8', 'ngrok-skip-browser-warning': '1' },
      body,
      keepalive,
      // Mağazanın çerezleri bizim backend'e gitmesin.
      credentials: 'omit',
    };
  }

  private fetchFn(): typeof fetch | null {
    return this.opts.fetchImpl ?? (typeof fetch === 'function' ? fetch.bind(window) : null);
  }

  private clearTimer(): void {
    if (this.timer !== null) {
      clearTimeout(this.timer);
      this.timer = null;
    }
  }
}

// Kimlikler backend kuralına uymuyorsa alan atılır; arama metni e-posta/telefon gibiyse olay hiç gönderilmez.
export function sanitize(event: TrackedEvent): TrackedEvent | null {
  const clean: TrackedEvent = { type: event.type, at: Math.round(event.at) };

  if (typeof event.page_type === 'string' && event.page_type.trim() !== '') clean.page_type = event.page_type.trim().slice(0, 50);
  for (const key of ['product_id', 'product_code', 'variant_id', 'category_id'] as const) {
    const value = event[key];
    if (typeof value === 'string' && ID_PATTERN.test(value.trim())) clean[key] = value.trim();
  }
  if (typeof event.quantity === 'number' && Number.isInteger(event.quantity) && event.quantity >= 1 && event.quantity <= 999) {
    clean.quantity = event.quantity;
  }
  if (typeof event.price === 'number' && Number.isFinite(event.price) && event.price >= 0) {
    clean.price = Math.round(event.price * 100) / 100;
  }

  if (event.type === 'search') {
    const query = cleanQuery(event.query);
    if (query === null) return null;
    clean.query = query;
  }

  return clean;
}

export function cleanQuery(query: unknown): string | null {
  if (typeof query !== 'string') return null;
  const text = query.replace(/\s+/g, ' ').trim();
  if (text === '' || text.includes('@') || (text.match(/\d/g) ?? []).length >= 7) return null;

  return text.slice(0, 100);
}

function defaultBeacon(): ((url: string, data: Blob) => boolean) | null {
  return typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function'
    ? (url, data) => navigator.sendBeacon(url, data)
    : null;
}
