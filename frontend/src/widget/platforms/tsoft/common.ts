// T-Soft adaptörlerinin (hesap, sipariş) ortak yardımcıları. Sepet adaptörü (cart.ts) kendi kopyalarını kullanıyor;
// ileride buraya taşınabilir. Bütün istekler mağazanın kendi adresine, aynı origin'den ve müşterinin çerezleriyle
// (tarayıcı ekler) gider — bizim backend'e hiçbir şey gitmez (ana kural). Cevap gövdeleri loglanmaz: müşteri verisi
// içerebilir.

declare const PAGE_LINK: unknown;
declare const LANGUAGE: unknown;
declare const getEndpoint: unknown;

// Sayfa değişkenini adıyla okur; tanımlı değilse ya da okurken hata olursa undefined.
export function readGlobal(read: () => unknown): unknown {
  try {
    return read();
  } catch {
    return undefined;
  }
}

export function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

export function language(): string {
  const value = readGlobal(() => (typeof LANGUAGE === 'undefined' ? undefined : LANGUAGE));
  return typeof value === 'string' && /^[a-z]{2}(-[A-Za-z]{2})?$/.test(value) ? value : 'tr';
}

// Cevaptaki adres ("uye-kayit", "/sepet" ya da tam adres) sadece bu mağazanın kendisiyse yol olarak döner.
export function sameOriginPath(value: unknown): string | null {
  if (typeof value !== 'string' || value.trim() === '' || value.trim().startsWith('//')) return null;

  try {
    const origin = window.location.origin;
    const url = new URL(value.trim(), `${origin}/`);
    return url.origin === origin ? `${url.pathname}${url.search}${url.hash}` : null;
  } catch {
    return null;
  }
}

// PAGE_LINK.LOGIN ("uye-girisi-sayfasi") → "/uye-girisi-sayfasi". Başka bir siteye işaret eden değer kullanılmaz.
export function pageLink(key: string): string | null {
  const links = readGlobal(() => (typeof PAGE_LINK === 'undefined' ? undefined : PAGE_LINK));
  const value = isRecord(links) ? links[key] : undefined;
  if (typeof value !== 'string' || value.trim() === '') return null;

  return sameOriginPath(`/${value.trim().replace(/^\/+/, '')}`);
}

// Temanın kendi adres üreticisi (dil ve önek kuralını o biliyor: endpoint.js → getEndpoint); yoksa ya da aynı mağaza
// içinde olmayan bir şey dönerse sabit yol + dil. path: getEndpoint'in listesindeki yolun kendisi (ör.
// "/srv/customer/signin/"), params: ardına eklenen kısım.
export function endpointUrl(key: string, path: string, params = ''): string {
  const fromTheme = readGlobal(() => (typeof getEndpoint === 'function' ? getEndpoint(key, params) : undefined));

  if (typeof fromTheme === 'string' && fromTheme.startsWith('/') && !fromTheme.startsWith('//')) {
    return fromTheme;
  }

  const separator = params.includes('?') ? '&' : '?';
  return `${path}${params}${separator}language=${encodeURIComponent(language())}`;
}

export type StoreResponse = { httpStatus: number; body: unknown };

// Mağazanın ucuna istek; gövde Content-Type'a bakılmadan JSON olarak denenir (T-Soft JSON'u text/html başlığıyla da
// dönebiliyor). Ağ hatası: null. JSON olmayan gövde: body = metin.
export async function storeRequest(method: 'GET' | 'POST', url: string, body?: FormData): Promise<StoreResponse | null> {
  try {
    const res = await fetch(url, {
      method,
      ...(body ? { body } : {}),
      credentials: 'same-origin',
      // Sepet, adres, kargo ve özet her seferinde mağazadan taze okunur (tarayıcı önbelleği kullanılmaz).
      cache: 'no-store',
      headers: { 'Accept-Language': language() },
    });
    const text = await res.text();
    let parsed: unknown = text;
    try {
      parsed = JSON.parse(text);
    } catch {
      // JSON değil: metin olarak kalır (snippet ve sözleşme metinleri HTML).
    }
    return { httpStatus: res.status, body: parsed };
  } catch {
    return null;
  }
}

export function statusTextOf(body: unknown): string | null {
  if (!isRecord(body)) return null;
  const text = body.statusText ?? body.message;
  return typeof text === 'string' && text.trim() !== '' ? stripTags(text).trim() : null;
}

// T-Soft hata alanı: field ya da key (temanın common.js'i ikisine de bakıyor).
export function fieldOf(body: unknown): string {
  if (!isRecord(body)) return '';
  const field = body.field ?? body.key;
  return typeof field === 'string' ? field : '';
}

// Captcha istendi mi (temanın getCaptcha'sı: security_code ya da g-recaptcha-response). Widget captcha çözmez,
// sitenin sayfasına yönlendirir (Gizem, 2026-10-21).
export function isCaptchaField(field: string): boolean {
  return field === 'security_code' || field === 'g-recaptcha-response';
}

// Mağazanın HTML metni → düz metin (paragraflar satır sonu). Widget mağazanın HTML'ini sayfaya basmaz.
export function htmlToText(html: string): string {
  try {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    doc.querySelectorAll('br').forEach((br) => br.replaceWith('\n'));
    doc.querySelectorAll('p, div, li, h1, h2, h3, h4, h5, h6, tr').forEach((block) => block.append('\n'));
    return (doc.body.textContent ?? '')
      .split('\n')
      .map((line) => line.replace(/\s+/g, ' ').trim())
      .filter((line, index, lines) => line !== '' || (index > 0 && lines[index - 1] !== ''))
      .join('\n')
      .trim();
  } catch {
    return stripTags(html).trim();
  }
}

function stripTags(text: string): string {
  return text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ');
}

// Metnin içinde bir JSON nesnesi: start konumundaki "{"dan dengeli kapanışa kadar (dizgelerdeki parantezler sayılmaz).
// Dönüş: nesne ve kapanıştan sonraki konum; çözülemezse null.
export function extractJsonObject(text: string, start: number): { value: unknown; end: number } | null {
  if (text[start] !== '{') return null;

  let depth = 0;
  let inString = false;
  let escaped = false;

  for (let index = start; index < text.length; index++) {
    const char = text[index];

    if (inString) {
      if (escaped) escaped = false;
      else if (char === '\\') escaped = true;
      else if (char === '"') inString = false;
      continue;
    }

    if (char === '"') inString = true;
    else if (char === '{') depth++;
    else if (char === '}') {
      depth--;
      if (depth === 0) {
        try {
          return { value: JSON.parse(text.slice(start, index + 1)), end: index + 1 };
        } catch {
          return null;
        }
      }
    }
  }

  return null;
}

// Türkiye cep telefonu: temanın giriş formu gibi sadece rakamlar; başındaki 0 ya da 90 atılır (5XXXXXXXXX).
export function phoneDigits(value: string): string {
  const digits = value.replace(/\D/g, '');
  if (digits.length === 12 && digits.startsWith('90')) return digits.slice(2);
  if (digits.length === 11 && digits.startsWith('0')) return digits.slice(1);
  return digits;
}
