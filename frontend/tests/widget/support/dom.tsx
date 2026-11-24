import { act, type ReactElement } from 'react';
import { createRoot } from 'react-dom/client';

// Akış testleri için küçük yardımcılar: bileşeni happy-dom'da react-dom ile çizer, butona basar, alana yazar.

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

export type Rendered = { container: HTMLElement; unmount: () => void };

export async function render(element: ReactElement): Promise<Rendered> {
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root = createRoot(container);
  await act(async () => {
    root.render(element);
  });
  await flush();

  return {
    container,
    unmount: () => {
      act(() => root.unmount());
      container.remove();
    },
  };
}

// Bekleyen sözleri ve zamanlayıcıları boşaltır (adaptör çağrıları, efektler).
export async function flush(times = 6): Promise<void> {
  for (let i = 0; i < times; i++) {
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 0));
    });
  }
}

export function buttons(container: HTMLElement, label: string): HTMLButtonElement[] {
  return [...container.querySelectorAll('button')].filter((b) => b.textContent?.trim() === label);
}

// Aynı adlı birden fazla buton varsa en sondaki (en son eklenen kart).
export function button(container: HTMLElement, label: string): HTMLButtonElement {
  const found = buttons(container, label);
  if (found.length === 0) throw new Error(`"${label}" butonu yok. Ekran: ${container.textContent}`);
  return found[found.length - 1];
}

export async function click(element: HTMLElement): Promise<void> {
  await act(async () => {
    element.click();
  });
  await flush();
}

// React'in denetimli alanı da görsün diye tarayıcının kendi değer atayıcısı + input olayı.
export async function type(input: HTMLInputElement | HTMLTextAreaElement, value: string): Promise<void> {
  const proto = input instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
  await act(async () => {
    Object.getOwnPropertyDescriptor(proto, 'value')!.set!.call(input, value);
    input.dispatchEvent(new Event('input', { bubbles: true }));
  });
}

// Açılır listeden seçim (React'in onChange'i change olayını dinler); bekleyen yüklemeler (ilçe listesi) boşaltılır.
export async function pick(select: HTMLSelectElement, value: string): Promise<void> {
  await act(async () => {
    Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value')!.set!.call(select, value);
    select.dispatchEvent(new Event('change', { bubbles: true }));
  });
  await flush();
}

function fieldBox(container: HTMLElement, label: string): Element | undefined {
  const matches = [...container.querySelectorAll('.tc-field')].filter(
    (f) => f.querySelector('.tc-field-label')?.textContent?.replace(/\s*\*$/, '').trim() === label,
  );
  return matches[matches.length - 1];
}

// Etiketiyle açılır liste ya da çok satırlı alan.
export function selectField(container: HTMLElement, label: string): HTMLSelectElement {
  const select = fieldBox(container, label)?.querySelector('select');
  if (!select) throw new Error(`"${label}" listesi yok. Ekran: ${container.textContent}`);
  return select;
}

export function textArea(container: HTMLElement, label: string): HTMLTextAreaElement {
  const area = fieldBox(container, label)?.querySelector('textarea');
  if (!area) throw new Error(`"${label}" alanı yok. Ekran: ${container.textContent}`);
  return area;
}

export function hasField(container: HTMLElement, label: string): boolean {
  return fieldBox(container, label) !== undefined;
}

// Etiketiyle alan (".tc-field" içinde; zorunlu işareti " *" atılır). Aynı adlı birden fazlaysa en sondaki.
export function field(container: HTMLElement, label: string): HTMLInputElement {
  const matches = [...container.querySelectorAll('.tc-field')].filter(
    (f) => f.querySelector('.tc-field-label')?.textContent?.replace(/\s*\*$/, '').trim() === label,
  );
  const input = matches[matches.length - 1]?.querySelector('input');
  if (!input) throw new Error(`"${label}" alanı yok. Ekran: ${container.textContent}`);
  return input;
}

export function checkbox(container: HTMLElement, labelStart: string): HTMLInputElement {
  const label = [...container.querySelectorAll('.tc-check-label')].filter((l) => l.textContent?.trim().startsWith(labelStart)).pop();
  const input = label?.querySelector('input');
  if (!input) throw new Error(`"${labelStart}" kutusu yok.`);
  return input;
}

export function json(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}
