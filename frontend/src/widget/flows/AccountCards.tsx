import { useEffect, useRef, useState, type FormEvent, type KeyboardEvent } from 'react';
import type { AccountAdapter, LoginMethod, RegisterResult, RegisterSchema, VerificationKind } from '../account/types';
import { AgreementText } from './AgreementText';
import { validateRegistration, type RegisterErrors } from './registerForm';

// Tur A kartları: karşılama, giriş formu, üyelik form kartı (+ doğrulama kodu). Kişisel veri kuralı (Gizem,
// 2026-10-21): formlara yazılanlar bu bileşenlerin hafızasında kalır ve sadece hesap adaptörüyle mağazaya gider —
// sohbet mesajına, bizim backend'e, sessionStorage'a yazılmaz.

// Formdaki tuşlar widget'ta kalsın (temanın kısayolları tetiklenmesin) — WidgetChat'in mesaj kutusuyla aynı.
const stopKeys = (e: KeyboardEvent) => e.stopPropagation();

type SiteState = { message: string; url: string | null };

function SiteLink({ site, onClose }: { site: SiteState; onClose: () => void }) {
  return (
    <div className="tc-flow-note" role="status">
      {site.message}{' '}
      {site.url && (
        <a className="tc-cart-link" href={site.url}>
          Sitede devam et
        </a>
      )}{' '}
      <button type="button" className="tc-link-button" onClick={onClose}>
        Sohbete dön
      </button>
    </div>
  );
}

// --- Karşılama ---

export function WelcomeActions({
  onLogin,
  onRegister,
  onGuest,
}: {
  onLogin: () => void;
  onRegister: () => void;
  onGuest: () => void;
}) {
  return (
    <div className="tc-flow-actions">
      <button type="button" className="tc-flow-button" onClick={onLogin}>
        Giriş yap
      </button>
      <button type="button" className="tc-flow-button" onClick={onRegister}>
        Üye ol
      </button>
      <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={onGuest}>
        Üye olmadan devam et
      </button>
    </div>
  );
}

// --- Giriş ---

const LOGIN_LABELS: Record<LoginMethod, string> = { email: 'E-posta', phone: 'Telefon' };

export function LoginCard({
  account,
  onSuccess,
  onRegister,
  onClose,
}: {
  account: AccountAdapter;
  onSuccess: () => void;
  onRegister: () => void;
  // Formu kapatır (sohbet kutusu açılır).
  onClose: () => void;
}) {
  const methods = account.loginMethods();
  const [method, setMethod] = useState<LoginMethod>(methods[0] ?? 'email');
  const identifierRef = useRef<HTMLInputElement>(null);
  const passwordRef = useRef<HTMLInputElement>(null);
  const rememberRef = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [site, setSite] = useState<SiteState | null>(null);
  const resetUrl = account.passwordResetUrl();

  if (account.session().loggedIn) {
    return <div className="tc-flow-note">Zaten giriş yaptın.</div>;
  }

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    if (busy) return;

    const identifier = identifierRef.current?.value ?? '';
    const password = passwordRef.current?.value ?? '';
    if (identifier.trim() === '' || password === '') {
      setError(`${LOGIN_LABELS[method]} ve şifre gerekli.`);
      return;
    }

    setBusy(true);
    setError(null);
    let result;
    try {
      // "Beni hatırla" sadece müşteri işaretlerse (önceden işaretli değil).
      result = await account.login({ method, identifier, password, remember: rememberRef.current?.checked === true });
    } catch {
      result = { status: 'error' as const, message: 'Giriş yapılamadı, birazdan tekrar dener misin?' };
    }
    // Şifre ekranda ve hafızada kalmasın.
    if (passwordRef.current) passwordRef.current.value = '';
    setBusy(false);

    if (result.status === 'ok') {
      onSuccess();
    } else if (result.status === 'site') {
      setSite(result);
    } else {
      setError(result.message);
    }
  }

  if (site) return <SiteLink site={site} onClose={onClose} />;

  return (
    <form className="tc-form" onSubmit={handleSubmit} onKeyDown={stopKeys} onKeyUp={stopKeys} noValidate>
      {methods.length > 1 && (
        <div className="tc-segment" role="radiogroup" aria-label="Giriş yöntemi">
          {methods.map((option) => (
            <button
              key={option}
              type="button"
              role="radio"
              aria-checked={method === option}
              className={`tc-segment-button${method === option ? ' tc-segment-selected' : ''}`}
              onClick={() => setMethod(option)}
            >
              {LOGIN_LABELS[option]}
            </button>
          ))}
        </div>
      )}
      <label className="tc-field">
        <span className="tc-field-label">{LOGIN_LABELS[method]}</span>
        <input
          key={method}
          ref={identifierRef}
          className="tc-field-input"
          type={method === 'phone' ? 'tel' : 'email'}
          inputMode={method === 'phone' ? 'tel' : 'email'}
          autoComplete="username"
          placeholder={method === 'phone' ? '05XX XXX XX XX' : 'ornek@eposta.com'}
        />
      </label>
      <label className="tc-field">
        <span className="tc-field-label">Şifre</span>
        <input ref={passwordRef} className="tc-field-input" type="password" autoComplete="current-password" />
      </label>
      <label className="tc-check-label">
        <input ref={rememberRef} type="checkbox" />
        <span>Beni hatırla</span>
      </label>
      {error && (
        <div className="tc-flow-error" role="alert">
          {error}{' '}
          {resetUrl && (
            <a className="tc-cart-link" href={resetUrl}>
              Şifremi unuttum
            </a>
          )}
        </div>
      )}
      <div className="tc-flow-actions">
        <button type="submit" className="tc-flow-button" disabled={busy}>
          {busy ? 'Giriş yapılıyor…' : 'Giriş yap'}
        </button>
        <button type="button" className="tc-link-button" onClick={onRegister}>
          Üye değil misin? Üye ol
        </button>
        <button type="button" className="tc-link-button" onClick={onClose}>
          Vazgeç
        </button>
      </div>
      <div className="tc-flow-hint">Şifren sadece mağazaya gider; asistan görmez.</div>
    </form>
  );
}

// --- Üyelik ---

type RegisterStep = 'form' | 'review' | 'verify' | 'site' | 'fallback';

const VERIFY_TEXT: Record<VerificationKind, string> = {
  sms: 'Telefonuna gelen doğrulama kodunu yaz.',
  email: 'E-posta adresine gelen doğrulama kodunu yaz.',
  otp: 'Sana gönderilen tek kullanımlık kodu yaz.',
};

export function RegisterCard({ account, onSuccess, onClose }: { account: AccountAdapter; onSuccess: () => void; onClose: () => void }) {
  const [schema, setSchema] = useState<RegisterSchema | null | undefined>(undefined);
  const [step, setStep] = useState<RegisterStep>('form');
  const [values, setValues] = useState<Record<string, string>>({});
  const [consents, setConsents] = useState<Record<string, boolean>>({});
  const [errors, setErrors] = useState<RegisterErrors>({});
  const [message, setMessage] = useState<string | null>(null);
  const [verifyKind, setVerifyKind] = useState<VerificationKind>('sms');
  const [site, setSite] = useState<SiteState | null>(null);
  const [busy, setBusy] = useState(false);
  const codeRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    let alive = true;
    account
      .registrationSchema()
      .then((loaded) => {
        if (!alive) return;
        setSchema(loaded);
        if (loaded === null) setStep('fallback');
      })
      .catch(() => {
        if (alive) {
          setSchema(null);
          setStep('fallback');
        }
      });

    // Kart kapanırsa (yeni sohbet, sayfa değişimi) bekleyen kayıt (şifre dahil) hafızadan silinir.
    return () => {
      alive = false;
      account.cancelRegistration();
    };
  }, [account]);

  if (account.session().loggedIn) {
    return <div className="tc-flow-note">Zaten giriş yaptın.</div>;
  }

  if (step === 'fallback') {
    const url = account.registerPageUrl();
    return <SiteLink site={{ message: 'Üyeliği sitenin kayıt sayfasında tamamlayabilirsin.', url }} onClose={onClose} />;
  }

  if (step === 'site' && site) return <SiteLink site={site} onClose={onClose} />;

  if (schema === undefined) return <div className="tc-flow-note">Üyelik formu yükleniyor…</div>;
  if (schema === null) return null;

  function handleResult(result: RegisterResult) {
    switch (result.status) {
      case 'ok':
        onSuccess();
        return;
      case 'verify':
        setVerifyKind(result.kind);
        setMessage(result.message);
        setStep('verify');
        if (codeRef.current) codeRef.current.value = '';
        return;
      case 'site':
        setSite(result);
        setStep('site');
        return;
      case 'error':
        // Mağazanın hata mesajı alanın yanında (alan biliniyorsa), değilse formun altında; şifre yeniden istenir.
        setErrors(result.field && schema!.fields.some((f) => f.name === result.field) ? { [result.field]: result.message } : {});
        setMessage(result.field && schema!.fields.some((f) => f.name === result.field) ? null : result.message);
        setValues((prev) => ({ ...prev, password: '' }));
        setStep('form');
    }
  }

  async function run(operation: () => Promise<RegisterResult>) {
    if (busy) return;
    setBusy(true);
    let result: RegisterResult;
    try {
      result = await operation();
    } catch {
      result = { status: 'error', message: 'Üyelik oluşturulamadı, birazdan tekrar dener misin?', field: null };
    }
    setBusy(false);
    handleResult(result);
  }

  function handleContinue(e: FormEvent) {
    e.preventDefault();
    const found = validateRegistration(schema!, values, consents);
    setErrors(found);
    setMessage(null);
    if (Object.keys(found).length === 0) setStep('review');
  }

  function handleConfirm() {
    const input = { values: { ...values }, consents: { ...consents } };
    // Şifre gönderimden sonra kartın hafızasında kalmaz (bekleyen kayıt adaptörde, doğrulama için).
    setValues((prev) => ({ ...prev, password: '' }));
    void run(() => account.register(input));
  }

  function handleVerify(e: FormEvent) {
    e.preventDefault();
    const code = codeRef.current?.value ?? '';
    if (code.trim() === '') {
      setMessage('Kodu yazar mısın?');
      return;
    }
    void run(() => account.verify(code));
  }

  if (step === 'verify') {
    return (
      <form className="tc-form" onSubmit={handleVerify} onKeyDown={stopKeys} onKeyUp={stopKeys} noValidate>
        <div className="tc-flow-note">{VERIFY_TEXT[verifyKind]}</div>
        {message && <div className="tc-flow-error" role="alert">{message}</div>}
        <label className="tc-field">
          <span className="tc-field-label">Doğrulama kodu</span>
          <input ref={codeRef} className="tc-field-input" inputMode="numeric" autoComplete="one-time-code" maxLength={12} />
        </label>
        <div className="tc-flow-actions">
          <button type="submit" className="tc-flow-button" disabled={busy}>
            {busy ? 'Doğrulanıyor…' : 'Doğrula'}
          </button>
          <button type="button" className="tc-link-button" disabled={busy} onClick={() => void run(() => account.resendCode())}>
            Kodu tekrar gönder
          </button>
          <button type="button" className="tc-link-button" disabled={busy} onClick={onClose}>
            Vazgeç
          </button>
        </div>
      </form>
    );
  }

  const contact = schema.consents.filter((c) => c.group === 'contact');
  const agreements = schema.consents.filter((c) => c.group === 'agreement');

  if (step === 'review') {
    const chosenContact = contact.filter((c) => consents[c.name]).map((c) => c.label);
    return (
      <div className="tc-form">
        <div className="tc-flow-note">Bilgilerin doğru mu?</div>
        <dl className="tc-review">
          {schema.fields
            .filter((field) => field.type !== 'password' && (values[field.name] ?? '').trim() !== '')
            .map((field) => (
              <div key={field.name} className="tc-review-row">
                <dt>{field.label}</dt>
                <dd>{values[field.name]}</dd>
              </div>
            ))}
          <div className="tc-review-row">
            <dt>İletişim izinleri</dt>
            <dd>{chosenContact.length > 0 ? chosenContact.join(', ') : 'Yok'}</dd>
          </div>
          {agreements.map((consent) => (
            <div key={consent.name} className="tc-review-row">
              <dt>{consent.label}</dt>
              <dd>{consents[consent.name] ? 'Onaylandı' : 'Onaylanmadı'}</dd>
            </div>
          ))}
        </dl>
        <div className="tc-flow-actions">
          <button type="button" className="tc-flow-button" onClick={handleConfirm} disabled={busy}>
            {busy ? 'Üyelik oluşturuluyor…' : 'Evet, üye ol'}
          </button>
          <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={() => setStep('form')} disabled={busy}>
            Düzelt
          </button>
          <button type="button" className="tc-link-button" onClick={onClose} disabled={busy}>
            Vazgeç
          </button>
        </div>
      </div>
    );
  }

  const passwordHint = schema.passwordRule?.hint ?? null;

  return (
    <form className="tc-form" onSubmit={handleContinue} onKeyDown={stopKeys} onKeyUp={stopKeys} noValidate>
      {schema.fields.map((field) => (
        <label key={field.name} className="tc-field">
          <span className="tc-field-label">
            {field.label}
            {field.required ? ' *' : ''}
          </span>
          <input
            className="tc-field-input"
            type={field.type}
            inputMode={field.type === 'tel' ? 'tel' : field.type === 'email' ? 'email' : undefined}
            autoComplete={autoComplete(field.name, field.type)}
            value={values[field.name] ?? ''}
            onChange={(e) => setValues((prev) => ({ ...prev, [field.name]: e.target.value }))}
            aria-invalid={errors[field.name] ? true : undefined}
          />
          {field.type === 'password' && passwordHint && <span className="tc-flow-hint">{passwordHint}</span>}
          {errors[field.name] && <span className="tc-flow-error">{errors[field.name]}</span>}
        </label>
      ))}

      {contact.length > 0 && (
        <fieldset className="tc-consents">
          <legend className="tc-field-label">İletişim izinleri (isteğe bağlı)</legend>
          {contact.map((consent) => (
            <ConsentRow key={consent.name} account={account} consent={consent} checked={consents[consent.name] === true} error={errors[consent.name]} onChange={(checked) => setConsents((prev) => ({ ...prev, [consent.name]: checked }))} />
          ))}
        </fieldset>
      )}

      {agreements.map((consent) => (
        <ConsentRow key={consent.name} account={account} consent={consent} checked={consents[consent.name] === true} error={errors[consent.name]} onChange={(checked) => setConsents((prev) => ({ ...prev, [consent.name]: checked }))} />
      ))}

      {message && <div className="tc-flow-error" role="alert">{message}</div>}
      <div className="tc-flow-actions">
        <button type="submit" className="tc-flow-button">
          Devam
        </button>
        <button type="button" className="tc-link-button" onClick={onClose}>
          Vazgeç
        </button>
      </div>
      <div className="tc-flow-hint">Bilgilerin sadece mağazaya gider; asistan görmez.</div>
    </form>
  );
}

function ConsentRow({
  account,
  consent,
  checked,
  error,
  onChange,
}: {
  account: AccountAdapter;
  consent: RegisterSchema['consents'][number];
  checked: boolean;
  error: string | undefined;
  onChange: (checked: boolean) => void;
}) {
  return (
    <div className="tc-check">
      <label className="tc-check-label">
        {/* Hiçbiri önceden işaretli gelmez (KVKK; mağazanın formu da öyle). */}
        <input type="checkbox" checked={checked} onChange={(e) => onChange(e.target.checked)} />
        <span>
          {consent.label}
          {consent.required ? ' *' : ''}
        </span>
      </label>
      {consent.textKey && <AgreementText account={account} textKey={consent.textKey} />}
      {error && <span className="tc-flow-error">{error}</span>}
    </div>
  );
}

function autoComplete(name: string, type: string): string {
  if (type === 'password') return 'new-password';
  if (type === 'email') return 'email';
  if (type === 'tel') return 'tel';
  if (name === 'name') return 'given-name';
  if (name === 'surname') return 'family-name';
  return 'off';
}
