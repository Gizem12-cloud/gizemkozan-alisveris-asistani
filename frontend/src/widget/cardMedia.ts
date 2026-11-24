// Kartta ürün fotoğrafı ve ürün sayfası bağlantısı (06 Tur 5b, karar M). Değerler backend'den gelir ama sayfaya
// bağlantı ve resim olarak girdiği için burada da denetlenir: bağlantı sadece mağazanın kendi adresine, resim
// sadece https.

// Ürün sayfasının bağlantısı: kökten başlayan göreli yol ("/ornek-urun-9") ya da aynı mağazanın tam adresi. Sonuç
// her zaman göreli yol: müşteri hangi adresteyse (www'lu ya da www'suz) orada kalır. Başka adres, "//" ile
// başlayan, ters bölü içeren ya da betik çalıştıran değerde null.
export function productLink(url: unknown, origin: string): string | null {
  if (typeof url !== 'string' || url === '' || url.includes('\\')) return null;
  if (!url.startsWith('/') && !/^https?:\/\//i.test(url)) return null;

  let parsed: URL;
  try {
    parsed = new URL(url, origin);
  } catch {
    return null;
  }

  return parsed.origin === origin ? parsed.pathname + parsed.search : null;
}

// Ürün fotoğrafı: sadece tam https adresi. Diğer her değerde null (kart baş harfli gri kutu gösterir).
export function productImage(url: unknown): string | null {
  if (typeof url !== 'string' || url === '') return null;

  try {
    return new URL(url).protocol === 'https:' ? url : null;
  } catch {
    return null;
  }
}

// Fotoğrafsız kartın baş harfi: addaki ilk harf ya da rakam, Türkçe kuralla büyük (ı → I, i → İ). Yoksa boş.
export function cardInitial(name: string): string {
  const first = name.match(/[\p{L}\p{N}]/u)?.[0];

  return first ? first.toLocaleUpperCase('tr-TR') : '';
}
