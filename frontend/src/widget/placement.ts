// Sohbet baloncuğu sayfanın altına yapışık sabit öğelerin (çerez onayı, alt menü) üstüne binmez (06 Tur 5b, karar
// M (c); demo mağazada çerez onayının "Hepsini Kabul Et" butonunu kapatıyordu). Baloncuğun normal yerinde
// (sağdan ve alttan 20px) sabit bir öğe varsa baloncuk onun 12px üstüne çıkar; öğe kalkınca geri iner.

const BUBBLE = 60;
const SIDE = 20;
const BASE = 20;
const GAP = 12;
// Ekranın bu kadarından yüksek katmanlar (ayar penceresi, sepet çekmecesi) engel sayılmaz: baloncuk ekranın
// ortasına çıkmasın; panel zaten onların üstünde açılır.
const MAX_SHARE = 0.4;
// Alt kenara "yapışık" sayılmak için tolerans (px).
const EDGE = 2;
const CHECK_MS = 1000;

export type Box = { left: number; top: number; right: number; bottom: number };

// Engellerin kutularından (ekran koordinatı, getBoundingClientRect gibi) baloncuğun alttan boşluğu.
export function bubbleLift(obstacles: Box[], viewport: { width: number; height: number }, base = BASE): number {
  const zoneLeft = viewport.width - SIDE - BUBBLE;
  const zoneRight = viewport.width - SIDE;
  let lift = base;

  for (const box of obstacles) {
    const height = box.bottom - box.top;
    if (height <= 0 || box.right - box.left <= 0) continue;
    if (box.bottom < viewport.height - EDGE) continue;
    if (height > viewport.height * MAX_SHARE) continue;
    if (box.right <= zoneLeft || box.left >= zoneRight) continue;

    lift = Math.max(lift, viewport.height - box.top + GAP);
  }

  return Math.round(lift);
}

// Baloncuğun konumunu izler; durdurma fonksiyonu döner. Sayfa taranmaz: sadece baloncuğun normal yerindeki üç
// noktada document.elementsFromPoint ile o noktadaki öğelere bakılır (her biri için tek getComputedStyle).
export function startPlacement(host: HTMLElement): () => void {
  if (typeof document.elementsFromPoint !== 'function') return () => {};

  let current = -1;
  let frame = 0;

  const apply = () => {
    frame = 0;
    const width = window.innerWidth;
    const height = window.innerHeight;
    const lift = bubbleLift(obstaclesAtBubble(host, width, height), { width, height });
    if (lift === current) return;

    current = lift;
    host.style.setProperty('bottom', `${lift}px`, 'important');
    // Panel baloncuğa göre konumlanıyor; yüksekliği bu kadar kısalır (widget.css → .tc-panel).
    host.style.setProperty('--tc-lift', `${lift - BASE}px`);
  };
  const schedule = () => {
    if (frame === 0) frame = window.requestAnimationFrame(apply);
  };
  // Çerez onayı tıklamadan sonra kapanıyor (geçiş efektiyle): kısa bir süre sonra bir daha bakılır.
  const afterClick = () => window.setTimeout(schedule, 400);

  apply();
  window.addEventListener('resize', schedule, { passive: true });
  window.addEventListener('scroll', schedule, { passive: true });
  document.addEventListener('click', afterClick, true);
  // Sonradan eklenen ya da kendiliğinden kapanan öğeler için; sekme arka plandayken bakılmaz.
  const timer = window.setInterval(() => {
    if (document.visibilityState === 'visible') schedule();
  }, CHECK_MS);

  return () => {
    window.clearInterval(timer);
    window.removeEventListener('resize', schedule);
    window.removeEventListener('scroll', schedule);
    document.removeEventListener('click', afterClick, true);
    if (frame !== 0) window.cancelAnimationFrame(frame);
  };
}

// Baloncuğun normal yerindeki (alttan BASE) orta ve iki alt köşe noktasında bulunan sabit/yapışkan öğeler.
// elementsFromPoint o noktadaki öğeyi ve atalarını döner; görünmez (visibility: hidden, display: none) öğeler gelmez.
function obstaclesAtBubble(host: HTMLElement, width: number, height: number): Box[] {
  const left = width - SIDE - BUBBLE;
  const bottom = height - BASE;
  const points: [number, number][] = [
    [left + BUBBLE / 2, bottom - BUBBLE / 2],
    [left + 4, bottom - 4],
    [left + BUBBLE - 4, bottom - 4],
  ];
  const seen = new Set<Element>();
  const boxes: Box[] = [];

  for (const [x, y] of points) {
    for (const element of document.elementsFromPoint(x, y)) {
      if (seen.has(element) || element === host || element === document.body || element === document.documentElement) {
        continue;
      }
      seen.add(element);

      const position = window.getComputedStyle(element).position;
      if (position === 'fixed' || position === 'sticky') {
        const rect = element.getBoundingClientRect();
        boxes.push({ left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom });
      }
    }
  }

  return boxes;
}
