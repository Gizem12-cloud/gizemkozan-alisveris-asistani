import { describe, expect, it } from 'vitest';
import { maskPhone, nextStep, previousStep, resumeStep, stepsFor } from '../../src/widget/flows/checkoutSteps';
import { parseFlowRef } from '../../src/widget/flows/types';

// Sipariş hazırlığının adım sırası (kod yönetir) ve maskeli telefon (Tur B).

const NONE = { setAddress: false, shipping: false, payment: false };
const ALL = { setAddress: true, shipping: true, payment: true };

describe('sipariş adımları', () => {
  it('Salı sürümü (T-Soft): özet → adres → telefon → son adım', () => {
    expect(stepsFor(NONE, true)).toEqual(['summary', 'address', 'phone', 'finish']);
    expect(stepsFor(NONE, false)).toEqual(['summary', 'address', 'finish']);
  });

  it('platform destekliyorsa kargo ve ödeme de widget’ta', () => {
    expect(stepsFor(ALL, true)).toEqual(['summary', 'address', 'phone', 'shipping', 'payment', 'finish']);
  });

  it('sıradaki adım', () => {
    expect(nextStep('summary', NONE, true)).toBe('address');
    expect(nextStep('address', NONE, false)).toBe('finish');
    expect(nextStep('address', NONE, true)).toBe('phone');
    expect(nextStep('phone', ALL, true)).toBe('shipping');
    expect(nextStep('payment', ALL, true)).toBe('finish');
    expect(nextStep('finish', ALL, true)).toBe('finish');
  });

  it('araya soru girince: seçimler hafızada olmadığı için adresten devam', () => {
    expect(resumeStep('summary')).toBe('summary');
    expect(resumeStep('address')).toBe('address');
    expect(resumeStep('phone')).toBe('address');
    expect(resumeStep('finish')).toBe('address');
  });

  it('vazgeçilen sipariş kartı oturumda kapalı kalır', () => {
    expect(parseFlowRef({ type: 'checkout', step: 'phone', done: true })).toEqual({ type: 'checkout', step: 'phone', done: true });
  });

  it('"Geri": bir önceki adım; ilk adımda yok; telefonsuz ya da bağlanamayan adreste atlanan adımlar atlanır', () => {
    expect(previousStep('summary', ALL, true)).toBeNull();
    expect(previousStep('address', ALL, true)).toBe('summary');
    expect(previousStep('phone', ALL, true)).toBe('address');
    expect(previousStep('shipping', ALL, true)).toBe('phone');
    expect(previousStep('shipping', ALL, false)).toBe('address');
    expect(previousStep('payment', ALL, true)).toBe('shipping');
    expect(previousStep('finish', ALL, true)).toBe('payment');
    // Adres bağlanamadı (kargo / ödeme yok): son adımdan telefona ya da adrese.
    expect(previousStep('finish', NONE, true)).toBe('phone');
    expect(previousStep('finish', NONE, false)).toBe('address');
    // Bu kurallarla listede olmayan adımdan en yakın önceki adıma.
    expect(previousStep('phone', ALL, false)).toBe('address');
  });

  it('tamamlanan sipariş kartı (ödeme sayfasına geçildi) oturumdan hep kapalı gelir', () => {
    expect(parseFlowRef({ type: 'checkout', step: 'finish', done: true, completed: true })).toEqual({ type: 'checkout', step: 'finish', done: true, completed: true });
    // done yazılmamış olsa da tamamlanan kart kapalıdır.
    expect(parseFlowRef({ type: 'checkout', step: 'finish', completed: true })).toEqual({ type: 'checkout', step: 'finish', done: true, completed: true });
    expect(parseFlowRef({ type: 'checkout', completed: 'evet' })).toEqual({ type: 'checkout' });
  });
});

describe('maskeli telefon', () => {
  it.each([
    ['05321234547', '0532 *** ** 47'],
    ['0532 123 45 47', '0532 *** ** 47'],
    ['4915123456789', '4915 ******* 89'],
    // Kısa numarada en az yarısı gizli (inceleme, 2026-10-21).
    ['5321234567', '532 *** ** 67'],
    ['1234567', '1 **** 67'],
    ['123', null],
    [null, null],
  ])('%s → %s', (phone, masked) => {
    expect(maskPhone(phone)).toBe(masked);
  });
});
