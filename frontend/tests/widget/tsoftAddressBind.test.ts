import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createTsoftCheckout } from '../../src/widget/platforms/tsoft/checkout';
import { resetOrderFailureLogForTest } from '../../src/widget/platforms/tsoft/placeOrder';

// Demo kontrolü (2026-12-01): adres siparişe bağlanamayınca kart kargo ve ödeme adımlarını atlıyordu (çoğunlukla bir sipariş
// tamamlandıktan hemen sonra). Bağlama başarısızsa temanın sırası uygulanır (_order.js → getAddress: GET
// order-v5/get-address-list, sonra set-address) ve bir kez daha denenir; yine olmazsa adım konsola bir kez yazılır.

const g = globalThis as unknown as Record<string, unknown>;

function json(body: unknown): Response {
  return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
}

function stub(answers: Array<[string, () => Response]>) {
  const fetchMock = vi.fn(async (url: string, init?: RequestInit) => {
    const index = answers.findIndex(([prefix]) => String(url).startsWith(prefix));
    if (index < 0) throw new Error(`Beklenmeyen istek: ${url}`);
    const [, answer] = answers.splice(index, 1)[0];
    void init;
    return answer();
  });
  vi.stubGlobal('fetch', fetchMock);
  return () => fetchMock.mock.calls.map(([url, init]) => `${(init as RequestInit | undefined)?.method ?? 'GET'} ${String(url)}`);
}

beforeEach(() => {
  g.LANGUAGE = 'tr';
  resetOrderFailureLogForTest();
});

afterEach(() => {
  delete g.LANGUAGE;
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('T-Soft adres bağlama', () => {
  it('ilk bağlama başarısızsa siparişin adres listesi okunur ve bir kez daha denenir', async () => {
    const calls = stub([
      ['/srv/service/order-v5/set-address/both/11', () => json({ status: 0, statusText: '' })],
      ['/srv/service/order-v5/get-address-list/', () => json({ status: 1, ADDRESS_LIST: [] })],
      ['/srv/service/order-v5/set-address/both/11', () => json({ status: 1, statusText: '' })],
    ]);

    expect(await createTsoftCheckout().setAddress('11')).toEqual({ ok: true });
    expect(calls()).toEqual([
      'POST /srv/service/order-v5/set-address/both/11?language=tr',
      'GET /srv/service/order-v5/get-address-list/?language=tr',
      'POST /srv/service/order-v5/set-address/both/11?language=tr',
    ]);
  });

  it('ikinci deneme de başarısızsa mağazanın mesajı döner, adım konsola bir kez yazılır', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    stub([
      ['/srv/service/order-v5/set-address/both/11', () => json({ status: 0, statusText: 'Adres bulunamadı' })],
      ['/srv/service/order-v5/get-address-list/', () => json({ status: 1 })],
      ['/srv/service/order-v5/set-address/both/11', () => json({ status: 0, statusText: 'Adres bulunamadı' })],
    ]);

    expect(await createTsoftCheckout().setAddress('11')).toEqual({ ok: false, message: 'Adres bulunamadı' });
    expect(warn).toHaveBeenCalledTimes(1);
    expect(warn).toHaveBeenCalledWith('[tsoftchat] sipariş adımı başarısız: set-address, status 0');
  });

  it('ilk bağlama başarılıysa tek istek', async () => {
    const calls = stub([['/srv/service/order-v5/set-address/both/11', () => json({ status: 1 })]]);
    expect(await createTsoftCheckout().setAddress('11')).toEqual({ ok: true });
    expect(calls()).toEqual(['POST /srv/service/order-v5/set-address/both/11?language=tr']);
  });
});
