import { formatPrice } from '../format';
import type { CartContents } from './types';

// "sepetimde ne var" sorusunun yazılı cevabı (2026-11-23): listeyle AYNI cevaptan (mağazanın o anki sepeti — T-Soft'ta
// cart/load) üretilir; rakamı backend ya da sayfa değişkenleri vermez (bayat kalabiliyorlardı). Tutar Türkçe biçimde.
// Kalem ve adet listedeki satırlardan: paketin içindeki parçalar ayrı sayılmaz (paket tek kalem, kendi adedi kadar).
// Liste kapandıktan sonra balonda kısa özet: "Sepetin: 4 ürün · 2.448,70 TL" (2026-11-24).
export function cartSnapshot(contents: CartContents): { items: number; quantity: number; total: number | null } {
  const lines = contents.lines.filter((line) => line.role !== 'package-part');
  return { items: lines.length, quantity: lines.reduce((sum, line) => sum + line.quantity, 0), total: contents.total };
}

export function cartSnapshotText(snapshot: { items: number; quantity: number; total: number | null }): string {
  if (snapshot.items === 0) return 'Sepetin boş.';
  const count = snapshot.quantity > snapshot.items ? `${snapshot.items} ürün (${snapshot.quantity} adet)` : `${snapshot.items} ürün`;
  return `Sepetin: ${count}${snapshot.total !== null ? ` · ${formatPrice(snapshot.total)}` : ''}`;
}

export function cartSummaryText(contents: CartContents): string {
  const lines = contents.lines.filter((line) => line.role !== 'package-part');
  const items = lines.length;
  if (items === 0) return 'Sepetin boş.';

  const quantity = lines.reduce((sum, line) => sum + line.quantity, 0);
  const countText = quantity > items ? `${items} ürün var (toplam ${quantity} adet)` : `${items} ürün var`;
  const totalText = contents.total !== null ? ` Toplam tutar: ${formatPrice(contents.total)}.` : '';

  return `Sepetinde ${countText}.${totalText}`;
}
