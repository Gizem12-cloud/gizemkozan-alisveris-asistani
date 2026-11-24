import { afterEach, expect, it, vi } from 'vitest';
import { sendWidgetMessage } from '../../src/widget/api';

const g = globalThis as unknown as Record<string, unknown>;

afterEach(() => {
  delete g.CART_CSRF_TOKEN;
  vi.unstubAllGlobals();
});

it('sohbet isteği CART_CSRF_TOKEN taşımaz ve mağaza çerezlerini göndermez', async () => {
  const token = 'b'.repeat(64);
  g.CART_CSRF_TOKEN = token;
  const fetchMock = vi.fn(() =>
    Promise.resolve(
      new Response(JSON.stringify({ conversation_id: 1, reply: 'Merhaba', products: [], actions: [] }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      }),
    ),
  );
  vi.stubGlobal('fetch', fetchMock);

  await sendWidgetMessage({ apiBase: 'https://bot.example', storeKey: 'st_test' }, 'sepetimde ne var', null, {
    page_type: 'cart',
    cart: { count: 1, total: 799 },
  });

  const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
  expect(url).toBe('https://bot.example/api/widget/chat');
  expect(init.credentials).toBe('omit');
  expect(String(init.body)).not.toContain(token);
  expect(JSON.parse(String(init.body)).context).toEqual({ page_type: 'cart', cart: { count: 1, total: 799 } });
});