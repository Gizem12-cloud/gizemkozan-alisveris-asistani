import { useState } from 'react';
import type { AccountAdapter } from '../account/types';

// Onay metni: "Metni oku" ile mağazadan okunur, kartın içinde düz metin olarak açılır (mağazanın HTML'i basılmaz).
export function AgreementText({ account, textKey }: { account: AccountAdapter; textKey: string }) {
  const [state, setState] = useState<'closed' | 'loading' | 'open' | 'error'>('closed');
  const [text, setText] = useState('');

  async function toggle() {
    if (state === 'open') {
      setState('closed');
      return;
    }
    if (state === 'loading') return;

    setState('loading');
    try {
      const loaded = await account.agreementText(textKey);
      if (loaded === null) {
        setState('error');
        return;
      }
      setText(loaded);
      setState('open');
    } catch {
      setState('error');
    }
  }

  return (
    <span className="tc-agreement">
      <button type="button" className="tc-link-button" onClick={toggle}>
        {state === 'open' ? 'Metni gizle' : state === 'loading' ? 'Yükleniyor…' : 'Metni oku'}
      </button>
      {state === 'error' && <span className="tc-flow-error"> Metin şu an açılamadı.</span>}
      {state === 'open' && <span className="tc-agreement-text">{text}</span>}
    </span>
  );
}
