import { useEffect, useState, type FormEvent, type KeyboardEvent } from 'react';
import type { AddressField, AddressSchema, AddressValues, CheckoutAdapter, RegionOption } from '../checkout/types';
import { fieldForError, isVisible, validateAddress, type AddressErrors } from './addressForm';

// Widget'ta yeni adres ya da kayıtlı adresi düzenleme (sipariş akışı, 2026-11-23). Alanlar platformun formundan (T-Soft:
// ödeme sayfasının adres formu, K1); il → ilçe → mahalle listeleri mağazanın bölge uçlarından; kurumsal seçilirse firma,
// vergi dairesi (liste) ve vergi no; "T.C. uyruklu değilim" işaretlenirse T.C. no istenmez. Düzenlemede form mağazadaki
// değerlerle açılır (editId → checkout.address). Yazılanlar ve mağazadan gelen değerler (ad soyad, telefon, T.C. no,
// adres, vergi no) sadece bu bileşenin hafızasında kalır ve doğrudan mağazaya gider — mesaja, oturuma, bizim backend'e
// gitmez. Form açıkken sohbet kutusu kapalıdır (useFlows).

const stopKeys = (e: KeyboardEvent) => e.stopPropagation();

type Props = {
  checkout: CheckoutAdapter;
  // Düzenlenen kayıtlı adres; yoksa yeni adres.
  editId?: string;
  onSaved: (id: string | null) => void;
  onCancel: () => void;
};

type Options = { city: RegionOption[]; town: RegionOption[]; district: RegionOption[]; list: Record<string, string[]> };

export function AddressFormCard({ checkout, editId, onSaved, onCancel }: Props) {
  const [schema, setSchema] = useState<AddressSchema | null | undefined>(undefined);
  const [values, setValues] = useState<AddressValues>({ country_code: 'TR' });
  const [options, setOptions] = useState<Options>({ city: [], town: [], district: [], list: {} });
  const [errors, setErrors] = useState<AddressErrors>({});
  const [message, setMessage] = useState<string | null>(null);
  const [site, setSite] = useState<{ message: string; url: string | null } | null>(null);
  const [busy, setBusy] = useState(false);
  // Düzenlenecek adres okunamadı.
  const [missing, setMissing] = useState(false);

  useEffect(() => {
    let alive = true;
    (async () => {
      const [loaded, cities, current] = await Promise.all([
        checkout.addressSchema(),
        checkout.regions('city', {}),
        editId !== undefined ? checkout.address(editId) : Promise.resolve(null),
      ]);
      if (!alive) return;
      if (editId !== undefined && current === null) {
        setMissing(true);
        setSchema(loaded);
        return;
      }

      const next: Options = { city: cities ?? [], town: [], district: [], list: {} };
      let initial: AddressValues = { country_code: 'TR' };
      if (current && loaded) {
        initial = { country_code: 'TR', ...current };
        // Bölge kodu yoksa adından bulunur; alt bölge listeleri mevcut değerlere göre yüklenir.
        initial.city_code ||= codeByName(next.city, initial.city);
        if (initial.city_code) next.town = (await checkout.regions('town', { city: initial.city_code })) ?? [];
        initial.town_code ||= codeByName(next.town, initial.town);
        if (initial.town_code) next.district = (await checkout.regions('district', { city: initial.city_code, town: initial.town_code })) ?? [];
        if (next.district.length > 0) initial.district_code ||= codeByName(next.district, initial.district);
        for (const field of loaded.fields) {
          if (field.kind === 'list' && field.visibleWhen && initial[field.visibleWhen] === '1') {
            next.list[field.name] = (await checkout.listOptions(field.name)) ?? [];
          }
        }
      }
      if (!alive) return;
      setValues(initial);
      setOptions(next);
      setSchema(loaded);
    })().catch(() => alive && setSchema(null));
    return () => {
      alive = false;
    };
  }, [checkout, editId]);

  if (schema === undefined) return <div className="tc-flow-note">Adres formu yükleniyor…</div>;
  if (schema === null || missing) {
    return (
      <div className="tc-form">
        <div className="tc-flow-error">{missing ? 'Adresin bilgileri şu an okunamadı.' : 'Adres formu şu an açılamadı.'}</div>
        <div className="tc-flow-actions">
          <button type="button" className="tc-link-button" onClick={onCancel}>
            Geri dön
          </button>
        </div>
      </div>
    );
  }
  if (site) {
    return (
      <div className="tc-flow-note" role="status">
        {site.message}{' '}
        {site.url && (
          <a className="tc-cart-link" href={site.url}>
            Sitede devam et
          </a>
        )}{' '}
        <button type="button" className="tc-link-button" onClick={onCancel}>
          Geri dön
        </button>
      </div>
    );
  }

  const set = (patch: AddressValues) => setValues((prev) => ({ ...prev, ...patch }));

  async function chooseRegion(kind: 'city' | 'town' | 'district', code: string) {
    const option = options[kind].find((item) => item.code === code);
    if (kind === 'city') {
      set({ city_code: code, city: option?.name ?? '', town_code: '', town: '', district_code: '', district: '' });
      setOptions((prev) => ({ ...prev, town: [], district: [] }));
      const towns = code ? await checkout.regions('town', { city: code }) : [];
      setOptions((prev) => ({ ...prev, town: towns ?? [] }));
    } else if (kind === 'town') {
      set({ town_code: code, town: option?.name ?? '', district_code: '', district: '' });
      setOptions((prev) => ({ ...prev, district: [] }));
      const districts = code ? await checkout.regions('district', { city: values.city_code ?? '', town: code }) : [];
      setOptions((prev) => ({ ...prev, district: districts ?? [] }));
    } else {
      set({ district_code: code, district: option?.name ?? '' });
    }
  }

  async function toggle(field: AddressField, checked: boolean) {
    set({ [field.name]: checked ? '1' : '0' });
    // Bu kutuyla açılan bir liste alanı varsa (vergi dairesi) seçenekleri bir kez okunur.
    for (const dependent of schema!.fields.filter((f) => f.visibleWhen === field.name && f.kind === 'list')) {
      if (checked && !options.list[dependent.name]) {
        const list = await checkout.listOptions(dependent.name);
        setOptions((prev) => ({ ...prev, list: { ...prev.list, [dependent.name]: list ?? [] } }));
      }
    }
  }

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    if (busy) return;

    const found = validateAddress(schema!, values, options.district.length > 0);
    setErrors(found);
    setMessage(null);
    if (Object.keys(found).length > 0) return;

    setBusy(true);
    let result;
    try {
      result = editId !== undefined ? await checkout.saveAddress({ ...values }, editId) : await checkout.saveAddress({ ...values });
    } catch {
      result = { status: 'error' as const, message: 'Adres kaydedilemedi, birazdan tekrar dener misin?', errors: {} };
    }
    setBusy(false);

    if (result.status === 'ok') {
      onSaved(result.id);
    } else if (result.status === 'site') {
      setSite(result);
    } else {
      const mapped: AddressErrors = {};
      for (const [key, text] of Object.entries(result.errors)) {
        const name = fieldForError(schema!, key);
        if (name) mapped[name] = text;
      }
      setErrors(mapped);
      setMessage(result.message ?? (Object.keys(mapped).length === 0 ? 'Adres kaydedilemedi.' : null));
    }
  }

  return (
    <form className="tc-form" onSubmit={handleSubmit} onKeyDown={stopKeys} onKeyUp={stopKeys} noValidate>
      <div className="tc-flow-note">
        {editId !== undefined ? 'Adresini düzenle (bilgiler sadece mağazaya gider):' : 'Yeni teslimat adresin (bilgiler sadece mağazaya gider):'}
      </div>
      {schema.fields.filter((field) => isVisible(field, values)).map((field) => (
        <AddressInput
          key={field.name}
          field={field}
          values={values}
          options={options}
          error={errors[field.name]}
          onText={(value) => set({ [field.name]: value })}
          onCheck={(checked) => void toggle(field, checked)}
          onRegion={(kind, code) => void chooseRegion(kind, code)}
        />
      ))}
      {message && <div className="tc-flow-error" role="alert">{message}</div>}
      <div className="tc-flow-actions">
        <button type="submit" className="tc-flow-button" disabled={busy}>
          {busy ? 'Kaydediliyor…' : 'Adresi kaydet'}
        </button>
        <button type="button" className="tc-link-button" onClick={onCancel} disabled={busy}>
          Vazgeç
        </button>
      </div>
    </form>
  );
}

function AddressInput({
  field,
  values,
  options,
  error,
  onText,
  onCheck,
  onRegion,
}: {
  field: AddressField;
  values: AddressValues;
  options: Options;
  error: string | undefined;
  onText: (value: string) => void;
  onCheck: (checked: boolean) => void;
  onRegion: (kind: 'city' | 'town' | 'district', code: string) => void;
}) {
  const label = `${field.label}${field.required ? ' *' : ''}`;
  const errorView = error && <span className="tc-flow-error">{error}</span>;

  if (field.kind === 'checkbox') {
    return (
      <div className="tc-check">
        <label className="tc-check-label">
          <input type="checkbox" checked={values[field.name] === '1'} onChange={(e) => onCheck(e.target.checked)} />
          <span>{field.label}</span>
        </label>
        {errorView}
      </div>
    );
  }

  if (field.kind === 'city' || field.kind === 'town' || (field.kind === 'district' && options.district.length > 0)) {
    const kind = field.kind;
    const list = options[kind];
    const parentMissing = (kind === 'town' && !values.city_code) || (kind === 'district' && !values.town_code);
    return (
      <label className="tc-field">
        <span className="tc-field-label">{label}</span>
        <select
          className="tc-field-input"
          value={values[`${field.name}_code`] ?? ''}
          disabled={parentMissing || list.length === 0}
          onChange={(e) => onRegion(kind, e.target.value)}
          aria-invalid={error ? true : undefined}
        >
          <option value="">{parentMissing ? 'Önce üst bölgeyi seç' : 'Seç'}</option>
          {list.map((item) => (
            <option key={item.code} value={item.code}>
              {item.name}
            </option>
          ))}
        </select>
        {errorView}
      </label>
    );
  }

  if (field.kind === 'list') {
    const list = options.list[field.name] ?? [];
    return (
      <label className="tc-field">
        <span className="tc-field-label">{label}</span>
        <select className="tc-field-input" value={values[field.name] ?? ''} onChange={(e) => onText(e.target.value)} aria-invalid={error ? true : undefined}>
          <option value="">{list.length === 0 ? 'Yükleniyor…' : 'Seç'}</option>
          {list.map((item) => (
            <option key={item} value={item}>
              {item}
            </option>
          ))}
        </select>
        {errorView}
      </label>
    );
  }

  return (
    <label className="tc-field">
      <span className="tc-field-label">{label}</span>
      {field.kind === 'textarea' ? (
        <textarea
          className="tc-field-input tc-field-textarea"
          rows={3}
          maxLength={field.maxLength}
          value={values[field.name] ?? ''}
          onChange={(e) => onText(e.target.value)}
          aria-invalid={error ? true : undefined}
          autoComplete="street-address"
        />
      ) : (
        <input
          className="tc-field-input"
          type={field.kind === 'tel' ? 'tel' : 'text'}
          inputMode={field.kind === 'tel' ? 'tel' : field.name === 'identity_number' || field.name === 'tax_number' ? 'numeric' : undefined}
          maxLength={field.maxLength}
          placeholder={field.placeholder}
          value={values[field.name] ?? ''}
          onChange={(e) => onText(e.target.value)}
          aria-invalid={error ? true : undefined}
          autoComplete={autoComplete(field.name)}
        />
      )}
      {errorView}
    </label>
  );
}

function codeByName(list: RegionOption[], name: string | undefined): string {
  const wanted = (name ?? '').trim().toLocaleLowerCase('tr');
  if (wanted === '') return '';
  return list.find((item) => item.name.trim().toLocaleLowerCase('tr') === wanted)?.code ?? '';
}

function autoComplete(name: string): string {
  switch (name) {
    case 'fullname':
      return 'name';
    case 'mobile_phone':
      return 'tel';
    case 'post_code':
      return 'postal-code';
    case 'company':
      return 'organization';
    default:
      return 'off';
  }
}
