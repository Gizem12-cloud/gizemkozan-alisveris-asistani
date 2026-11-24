import { beforeEach, describe, expect, it, vi } from 'vitest';
import { DEV_CODE, createDevAccount } from '../../src/widget/platforms/dev/account';
import { accountAdapterFor } from '../../src/widget/account/adapters';

// Geliştirme hesabı (platform json): akışı widget-dev.html'de uçtan uca denemek için sahte uçlar. Mağazaya istek yok;
// oturumda sadece "girişli" işareti (yazılan ad/e-posta/şifre saklanmaz).

beforeEach(() => {
  window.sessionStorage.clear();
  vi.unstubAllGlobals();
});

describe('geliştirme hesabı', () => {
  it('hiçbir ağ isteği atmaz', async () => {
    const fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
    const account = createDevAccount();

    await account.login({ method: 'email', identifier: 'a@b.com', password: 'x', remember: false });
    await account.registrationSchema();
    await account.agreementText('kvkk');

    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('giriş senaryoları: yanlış şifre, sitenin sayfası, başarı', async () => {
    const account = createDevAccount();

    expect(await account.login({ method: 'email', identifier: 'a@b.com', password: 'yanlis', remember: false })).toMatchObject({ status: 'error' });
    expect(await account.login({ method: 'email', identifier: 'captcha@b.com', password: 'x', remember: false })).toMatchObject({ status: 'site' });
    expect(account.session().loggedIn).toBe(false);

    expect(await account.login({ method: 'email', identifier: 'a@b.com', password: 'x', remember: false })).toEqual({ status: 'ok' });
    expect(account.session()).toEqual({ loggedIn: true, firstName: 'Deneme' });
  });

  it('oturumda yazılan bilgiler saklanmaz', async () => {
    await createDevAccount().login({ method: 'email', identifier: 'gizli@ornek.com', password: 'Sifre.123', remember: true });

    const stored = JSON.stringify({ ...window.sessionStorage });
    expect(stored).not.toContain('gizli@ornek.com');
    expect(stored).not.toContain('Sifre.123');
  });

  it('kayıtta SMS kodu: yanlış kodda adımda kalır, doğru kodda tamam', async () => {
    const account = createDevAccount();

    expect(await account.register({ values: { email: 'sms@ornek.com' }, consents: {} })).toMatchObject({ status: 'verify', kind: 'sms' });
    expect(await account.verify('000000')).toMatchObject({ status: 'verify', kind: 'sms' });
    expect(await account.verify(DEV_CODE)).toEqual({ status: 'ok' });
    expect(account.session().loggedIn).toBe(true);
  });

  it('kayıtta alan hatası (kayıtlı e-posta)', async () => {
    expect(await createDevAccount().register({ values: { email: 'mevcut@ornek.com' }, consents: {} })).toEqual({
      status: 'error',
      message: 'Bu e-posta adresiyle kayıtlı bir üye var.',
      field: 'email',
    });
  });

  it('adaptör platformdan seçilir; tanınmayan platformda yok', () => {
    expect(accountAdapterFor('json')).not.toBeNull();
    expect(accountAdapterFor('tsoft')).not.toBeNull();
    expect(accountAdapterFor('baska')).toBeNull();
    // Nesnenin kendi olmayan adları platform sayılmaz (inceleme, 2026-10-21).
    expect(accountAdapterFor('toString')).toBeNull();
    expect(accountAdapterFor('__proto__')).toBeNull();
    expect(accountAdapterFor(null)).toBeNull();
    // Bekleyen kayıt (doğrulama) aynı örnekte kalsın diye platform başına tek örnek.
    expect(accountAdapterFor('json')).toBe(accountAdapterFor('json'));
  });
});
