import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { markAfterReload, takeAfterReload } from '../../src/widget/flows/afterReload';
import { parseFlowRef } from '../../src/widget/flows/types';
import { loadSession, saveSession } from '../../src/widget/storage';

// Akış kartlarının oturum kaydı: sadece tür ve adım (kişisel veri yok); yenileme sonrası işaret bir kez okunur.

const STORE = 'st_deneme';

beforeEach(() => window.sessionStorage.clear());
afterEach(() => vi.useRealTimers());

describe('akış işareti', () => {
  it('geçerli işaretler', () => {
    expect(parseFlowRef({ type: 'welcome', member: true })).toEqual({ type: 'welcome', member: true });
    expect(parseFlowRef({ type: 'welcome', member: false, done: true })).toEqual({ type: 'welcome', member: false, done: true });
    expect(parseFlowRef({ type: 'login', then: 'checkout' })).toEqual({ type: 'login', then: 'checkout' });
    expect(parseFlowRef({ type: 'checkout', step: 'address' })).toEqual({ type: 'checkout', step: 'address' });
    expect(parseFlowRef({ type: 'resume', step: 'summary' })).toEqual({ type: 'resume', step: 'summary' });
  });

  it('bilinmeyen tür ve fazladan alanlar düşer (kayıttaki veri güvenilmez)', () => {
    expect(parseFlowRef({ type: 'payment' })).toBeNull();
    expect(parseFlowRef({ type: 'welcome' })).toBeNull();
    expect(parseFlowRef({ type: 'resume', step: 'kart' })).toBeNull();
    expect(parseFlowRef({ type: 'login', email: 'a@b.com', then: 'x' })).toEqual({ type: 'login' });
    expect(parseFlowRef({ type: 'checkout', step: 'odeme', address: 'Ev' })).toEqual({ type: 'checkout' });
  });

  it('mesajla birlikte kaydedilir ve geri gelir', () => {
    saveSession(STORE, {
      conversationId: 3,
      open: true,
      platform: 'json',
      messages: [
        { role: 'assistant', content: 'Merhaba, hoş geldiniz!', flow: { type: 'welcome', member: false } },
        { role: 'assistant', content: 'Siparişini birlikte hazırlayalım.', flow: { type: 'checkout', step: 'address' } },
      ],
    });

    expect(loadSession(STORE)?.messages.map((m) => m.flow)).toEqual([
      { type: 'welcome', member: false },
      { type: 'checkout', step: 'address' },
    ]);
  });
});

describe('yenileme sonrası işaret', () => {
  it('bir kez okunur ve silinir', () => {
    markAfterReload(STORE, { kind: 'login', then: 'checkout' });

    expect(takeAfterReload(STORE)).toEqual({ kind: 'login', then: 'checkout' });
    expect(takeAfterReload(STORE)).toBeNull();
  });

  it('başka mağazanın işareti yok sayılır', () => {
    markAfterReload('st_baska', { kind: 'register', then: null });
    expect(takeAfterReload(STORE)).toBeNull();
  });

  it('eski işaret (5 dakikadan eski) yok sayılır', () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-10-21T10:00:00Z'));
    markAfterReload(STORE, { kind: 'login', then: null });

    vi.setSystemTime(new Date('2026-10-21T10:06:00Z'));
    expect(takeAfterReload(STORE)).toBeNull();
  });

  it('işarette kişisel veri yok', () => {
    markAfterReload(STORE, { kind: 'register', then: null });
    expect(Object.keys(JSON.parse(window.sessionStorage.getItem('tsoftchat:flow-after')!)).sort()).toEqual(['at', 'kind', 'storeKey', 'then']);
  });
});
