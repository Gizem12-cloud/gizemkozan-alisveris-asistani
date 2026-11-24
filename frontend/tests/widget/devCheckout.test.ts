import { beforeEach, describe, expect, it, vi } from 'vitest';
import { checkoutAdapterFor } from '../../src/widget/checkout/adapters';
import { createDevCheckout } from '../../src/widget/platforms/dev/checkout';

// Geliştirme sipariş hazırlığı (platform json): akışın tamamı (kargo, ödeme dahil) widget-dev.html'de uçtan uca
// denensin diye sahte; mağazaya istek yok.

beforeEach(() => {
  window.sessionStorage.clear();
  vi.unstubAllGlobals();
});

describe('geliştirme sipariş hazırlığı', () => {
  it('özet geliştirme sepetinden (aynı ürün + varyant birleşir)', async () => {
    window.sessionStorage.setItem(
      'tsoftchat:devcart',
      JSON.stringify([
        { productId: '12', variantId: 'M', quantity: 1 },
        { productId: '12', variantId: 'M', quantity: 2 },
        { productId: '7', variantId: null, quantity: 1 },
      ]),
    );

    const summary = await createDevCheckout().summary();

    expect(summary?.lines.map((line) => [line.title, line.variantName, line.quantity])).toEqual([
      ['Ürün 12', 'M', 3],
      ['Ürün 7', '', 1],
    ]);
    expect(summary?.rows.find((row) => row.kind === 'total')?.amount).toBe(400);
  });

  it('indirim kodu senaryoları', async () => {
    window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: '7', variantId: null, quantity: 2 }]));
    const checkout = createDevCheckout();

    expect(await checkout.applyCoupon('yanlis')).toMatchObject({ status: 'error' });
    expect(await checkout.applyCoupon('captcha')).toMatchObject({ status: 'site' });
    expect(await checkout.applyCoupon('indirim10')).toMatchObject({ status: 'ok' });
    expect((await checkout.summary())?.rows.find((row) => row.kind === 'total')?.amount).toBe(180);
    expect(await checkout.applyCoupon('')).toMatchObject({ status: 'ok' });
    expect((await checkout.summary())?.couponCode).toBeNull();
  });

  it('adres, kargo ve ödeme seçilebilir; hiçbir ağ isteği yok', async () => {
    const fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
    const checkout = createDevCheckout();

    expect(checkout.capabilities()).toEqual({ setAddress: true, shipping: true, payment: true, addAddress: true, editAddress: true, placeOrder: true });
    const [home] = (await checkout.addresses()) ?? [];
    expect(await checkout.setAddress(home.id)).toEqual({ ok: true });
    expect(await checkout.setShipping('aras')).toEqual({ ok: true });
    expect(await checkout.setPayment('yok')).toMatchObject({ ok: false });
    expect(checkout.orderUrl()).toBe('#siparis');
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('kapıda ödemenin alt seçeneği (nakit / kart) gerekli; kayıtlı adres düzenlenir; butonda ad soyad ve açık adresin başı', async () => {
    vi.stubGlobal('fetch', vi.fn());
    const checkout = createDevCheckout();
    const [home] = (await checkout.addresses()) ?? [];
    expect(home).toMatchObject({ id: 'ev', title: 'Ev', detail: 'Kadıköy / İstanbul', name: 'Deneme Kullanıcı', line: 'Moda Caddesi No 5 Daire 2' });

    await checkout.setAddress('ev');
    await checkout.setShipping('aras');
    const door = (await checkout.paymentMethods())?.choices.find((choice) => choice.id === '-3');
    expect(door?.options?.map((option) => option.label)).toEqual(['Nakit', 'Kredi kartı (kapıda)']);
    expect(await checkout.setPayment('-3')).toMatchObject({ ok: false });
    expect(await checkout.setPayment('-3', '2')).toEqual({ ok: true });

    const values = await checkout.address('ev');
    expect(values).toMatchObject({ fullname: 'Deneme Kullanıcı', city_code: '34', town_code: '341' });
    expect(await checkout.saveAddress({ ...values!, title: 'Evim', address: 'Yeni Sokak 1' }, 'ev')).toEqual({ status: 'ok', id: 'ev' });
    expect((await checkout.addresses())?.find((a) => a.id === 'ev')).toMatchObject({ title: 'Evim', line: 'Yeni Sokak 1' });
    expect(await checkout.address('yok')).toBeNull();
    expect(checkout.isOrderPage()).toBe(false);
  });

  it('adaptör platformdan seçilir', () => {
    expect(checkoutAdapterFor('json')).not.toBeNull();
    expect(checkoutAdapterFor('tsoft')).not.toBeNull();
    expect(checkoutAdapterFor('baska')).toBeNull();
    expect(checkoutAdapterFor('constructor')).toBeNull();
    expect(checkoutAdapterFor(null)).toBeNull();
  });
});
