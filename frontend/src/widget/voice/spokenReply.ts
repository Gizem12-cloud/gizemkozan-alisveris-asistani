import { cardPrice } from '../cart/selection';
import { cartSummaryText } from '../cart/summaryText';
import type { CartAdapter } from '../cart/types';
import type { ProductCard, WidgetMessage } from '../types';
import { cleanForSpeech, firstSentences, speakPrice, speakPrices } from './text';

// Botun cevabından sesli okunacak kısa metin (2026-11-23). Ekranda her şey olduğu gibi kalır; ses sadece özet:
// - ürün kartları: kaç ürün + ilk 3 ürünün adı ve fiyatı ("3 ürün buldum. İlki …, 899 lira 90 kuruş. …"),
// - sepet sorusu: listeyle aynı cevaptan sepet özeti (cartSummaryText — rakamı backend vermiyor),
// - diğerleri: cevabın ilk 3 cümlesi, uzunsa "Devamı ekranda."

const ORDINALS = ['İlki', 'İkincisi', 'Üçüncüsü'];

export async function spokenReply(message: WidgetMessage, cart: CartAdapter | null): Promise<string> {
  if (message.cartLink && cart) {
    try {
      const contents = await cart.getContents();
      if (contents) return cleanForSpeech(cartSummaryText(contents));
    } catch {
      // Okunamazsa cevabın kendisi.
    }
  }

  return replySpeech(message);
}

export function replySpeech(message: WidgetMessage): string {
  const products = message.products ?? [];
  // Sepete ekleme cevabında (onay kartı ya da doğrudan ekleme) ürün listesi değil cevabın kendisi okunur.
  const cartAnswer = (message.cartRequests?.length ?? 0) > 0 || message.cartAdd !== undefined;
  if (!message.error && products.length > 0 && !cartAnswer) return productSummary(products);

  const text = firstSentences(cleanForSpeech(message.content));
  if (text !== '') return text;

  return products.length > 0 ? productSummary(products) : '';
}

export function productSummary(products: ProductCard[]): string {
  const item = (product: ProductCard) => {
    // 7c-2: fiyatı olmayan kart (bayi girişi, 0 / boş) fiyatsız okunur. G3: indirimli fiyat varsa o; satışa kapalı fiyatsız.
    const current = cardPrice(product).price;
    const price = product.not_for_sale === true || current === null || Number(current) <= 0 ? '' : speakPrice(current);
    return price ? `${product.name.trim()}, ${price}` : product.name.trim();
  };

  if (products.length === 1) return `1 ürün buldum: ${item(products[0])}.`;

  const listed = products.slice(0, 3).map((product, index) => `${ORDINALS[index]} ${item(product)}.`);
  const rest = products.length > 3 ? ' Diğerleri ekranda.' : '';

  return `${products.length} ürün buldum. ${listed.join(' ')}${rest}`;
}

// Gece işi C2 (2026-12-01): sesli modda uzun okumalar kısalır (ekranda her şey aynı). Mevcut testlerin beklediği okuma
// metinleri değişmez; yalnız şu kalıplar:
// - sipariş kartının Özet tarifi: "Sepetinde 2 ürün var, genel toplam 1.234,50 TL. Devam edelim mi?" →
//   "2 ürün, toplam 1234 lira 50 kuruş. Devam edelim mi?"
// - sohbet içi son adım: sözleşme cümlesi yerine "Onaylamak için kutuyu işaretleyip butona bas." (sözleşme metni zaten
//   okunmaz). Sepet listesi satır satır okunmaz (spokenReply yalnız özeti okur). Kişisel veri okunmaz (dokunulmadı).
const SUMMARY_SPEECH = /Sepetinde (\d+) ürün var(?: \(toplam \d+ adet\))?, genel toplam ([^.]+?(?:\.\d{3})*[^.]*?)\. Devam edelim mi\?/u;
const IN_CHAT_FINAL = /Siparişi burada onaylamak için sözleşmeleri okuyup kutuyu işaretle ve "Siparişi onayla"ya elle bas; ödeme sayfasında tamamlamak istersen "ödeme sayfasına geç" de\./u;

export function shortenSpeech(text: string): string {
  return text
    .replace(SUMMARY_SPEECH, (_, count: string, total: string) => `${count} ürün, toplam ${speakPrices(total)}. Devam edelim mi?`)
    .replace(IN_CHAT_FINAL, 'Onaylamak için kutuyu işaretleyip butona bas.');
}

