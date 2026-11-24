import { afterEach, describe, expect, it, vi } from 'vitest';
import { sendWidgetMessage } from '../../src/widget/api';
import { fetchHistoryConversation, fetchHistoryList } from '../../src/widget/history';
import { readMemberId } from '../../src/widget/platforms';
import { readTsoftMemberId } from '../../src/widget/platforms/tsoft/member';

// Sprint Bölüm 2: "Geçmiş" paneli ve üye kimliği (MEMBER_INFO.ID). Kimlikler gövdede gider, mağazanın çerezleri ve
// MEMBER_INFO'nun diğer alanları (e-posta, telefon) hiçbir isteğe girmez.
const g = globalThis as unknown as Record<string, unknown>;
const config = { apiBase: 'https://bot.example', storeKey: 'st_test' };

afterEach(() => {
  delete g.MEMBER_INFO;
  vi.unstubAllGlobals();
});

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

describe('üye kimliği', () => {
  it('giriş yapmış üyenin ID alanı okunur; çıkışta ve geçersiz değerde yok', () => {
    g.MEMBER_INFO = { ID: '1234', EMAIL: 'test@example.com' };
    expect(readTsoftMemberId()).toBe('1234');
    expect(readMemberId()).toBe('1234');

    g.MEMBER_INFO = { ID: 5678 };
    expect(readTsoftMemberId()).toBe('5678');

    for (const id of [0, '0', '', '12 34', 'a'.repeat(65), null]) {
      g.MEMBER_INFO = { ID: id };
      expect(readTsoftMemberId()).toBeUndefined();
    }

    delete g.MEMBER_INFO;
    expect(readTsoftMemberId()).toBeUndefined();
  });

  it('sohbet isteğine üye kimliği eklenir, diğer üye alanları eklenmez', async () => {
    g.MEMBER_INFO = { ID: '1234', EMAIL: 'test@example.com', PHONE: '05550000000' };
    const fetchMock = vi.fn(() => Promise.resolve(jsonResponse({ conversation_id: 1, reply: 'Merhaba' })));
    vi.stubGlobal('fetch', fetchMock);

    await sendWidgetMessage(config, 'merhaba', null, {});

    const body = String((fetchMock.mock.calls[0] as unknown as [string, RequestInit])[1].body);
    expect(JSON.parse(body).member_id).toBe('1234');
    expect(body).not.toContain('test@example.com');
    expect(body).not.toContain('05550000000');
  });
});

describe('geçmiş istemcisi', () => {
  it('liste isteği POST, kimlikler gövdede, çerezsiz; bozuk kayıtlar atlanır', async () => {
    g.MEMBER_INFO = { ID: '42' };
    const fetchMock = vi.fn(() =>
      Promise.resolve(
        jsonResponse({
          conversations: [
            { id: 7, title: 'çanta bakıyorum', message_count: 4, last_message_at: '2026-11-22T10:00:00+00:00' },
            { id: 'x', title: 'bozuk' },
            { id: 8, title: 5 },
          ],
        }),
      ),
    );
    vi.stubGlobal('fetch', fetchMock);

    const items = await fetchHistoryList(config);

    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('https://bot.example/api/widget/history');
    expect(init.method).toBe('POST');
    expect(init.credentials).toBe('omit');
    const body = JSON.parse(String(init.body));
    expect(body.store_key).toBe('st_test');
    expect(body.member_id).toBe('42');
    expect(typeof body.visitor_id).toBe('string');
    expect(url).not.toContain(body.visitor_id);
    expect(items).toEqual([{ id: 7, title: 'çanta bakıyorum', messageCount: 4, lastMessageAt: '2026-11-22T10:00:00+00:00' }]);
  });

  it('seçilen sohbetin mesajları doğrulanarak okunur', async () => {
    vi.stubGlobal('fetch', () =>
      Promise.resolve(
        jsonResponse({
          conversation_id: 7,
          platform: 'tsoft',
          messages: [
            { role: 'user', content: 'çanta bakıyorum', products: [] },
            {
              role: 'assistant',
              content: 'Buldum.',
              products: [{ id: 68, name: 'Deri Çanta', brand: 'Nehir', color: null, price: '1899.90', stock: 1 }],
            },
            { role: 'system', content: 'atılmalı' },
          ],
        }),
      ),
    );

    const loaded = await fetchHistoryConversation(config, 7);

    expect(loaded.conversationId).toBe(7);
    expect(loaded.platform).toBe('tsoft');
    expect(loaded.messages).toHaveLength(2);
    expect(loaded.messages[1].products?.[0].name).toBe('Deri Çanta');
  });

  it('başkasının sohbeti (404) hata olarak döner', async () => {
    vi.stubGlobal('fetch', () => Promise.resolve(jsonResponse({ message: 'Konuşma bulunamadı.' }, 404)));

    await expect(fetchHistoryConversation(config, 99)).rejects.toMatchObject({ kind: 'not_found' });
  });
});
