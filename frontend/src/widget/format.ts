// Kart ve sepet listesinde fiyat: "1.234,50 TL". Laravel decimal'i metin olarak dönebilir.
export function formatPrice(price: number | string): string {
  const value = Number(price);
  if (!Number.isFinite(value)) return '';

  return `${value.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} TL`;
}
