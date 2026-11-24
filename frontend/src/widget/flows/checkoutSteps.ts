import type { CheckoutCapabilities } from '../checkout/types';
import { CHECKOUT_STEPS, type CheckoutStep } from './types';

// Sipariş hazırlığının adımları (Tur B; kod yönetir, model değil). Sıra: özet (+ indirim kodu) → adres → telefon
// onayı (adreste ya da üyelikte telefon varsa) → kargo / ödeme (platform destekliyorsa) → son adım (mağazanın ödeme
// sayfası). Giriş kontrolü adımlardan önce kartta yapılır.

type StepCapabilities = Pick<CheckoutCapabilities, 'shipping' | 'payment'>;

export function stepsFor(capabilities: StepCapabilities, hasPhone: boolean): CheckoutStep[] {
  return [
    'summary',
    'address',
    ...(hasPhone ? (['phone'] as const) : []),
    ...(capabilities.shipping ? (['shipping'] as const) : []),
    ...(capabilities.payment ? (['payment'] as const) : []),
    'finish',
  ];
}

export function nextStep(current: CheckoutStep, capabilities: StepCapabilities, hasPhone: boolean): CheckoutStep {
  const steps = stepsFor(capabilities, hasPhone);
  const index = steps.indexOf(current);
  return index >= 0 && index < steps.length - 1 ? steps[index + 1] : 'finish';
}

// "Geri" (Gizem, 2026-11-23): bir önceki adım; ilk adımda (özet) null. Adımlar ileri gidişle aynı kurala göre (telefon
// yoksa telefon adımı, adres bağlanamadıysa kargo / ödeme adımı yok).
export function previousStep(current: CheckoutStep, capabilities: StepCapabilities, hasPhone: boolean): CheckoutStep | null {
  const steps = stepsFor(capabilities, hasPhone);
  const index = steps.indexOf(current);
  if (index > 0) return steps[index - 1];
  // Bu kurallarla listede olmayan bir adımdan (ör. telefonsuz adreste "phone") en yakın önceki listedeki adıma.
  if (index < 0) {
    const order = CHECKOUT_STEPS.indexOf(current);
    for (let i = order - 1; i >= 0; i--) if (steps.includes(CHECKOUT_STEPS[i])) return CHECKOUT_STEPS[i];
  }
  return null;
}

// Araya giren sorudan sonra devam: seçimler (adres, telefon, kargo) hafızada tutulmadığı için adres sonrası adımlar
// adresten yeniden başlar.
export function resumeStep(step: CheckoutStep): CheckoutStep {
  return step === 'summary' ? 'summary' : 'address';
}

// "0532 *** ** 47": 11 haneli numarada ilk 4 ve son 2 rakam görünür; daha kısa numarada en az yarısı gizlenir
// (sadece widget'ta; numara hiçbir yere yazılmaz).
export function maskPhone(phone: string | null): string | null {
  if (phone === null) return null;
  const digits = phone.replace(/\D/g, '');
  if (digits.length < 7) return null;

  const head = digits.length >= 11 ? 4 : Math.max(0, Math.floor(digits.length / 2) - 2);
  const hidden = digits.length - head - 2;
  const stars = hidden === 5 ? '*** **' : '*'.repeat(hidden);
  return `${head > 0 ? `${digits.slice(0, head)} ` : ''}${stars} ${digits.slice(-2)}`;
}
