import { useEffect, useRef, useState } from 'react';
import type { Address, CheckoutAdapter } from '../checkout/types';
import { AddressFormCard } from './AddressFormCard';

// "adreslerim" (2026-11-24): üyenin kayıtlı adresleri, sipariş akışından bağımsız. Her adresin yanında "Düzenle"
// (form mağazadaki değerlerle açılır, address/save/{ID}); "Yeni adres ekle"; "Adreslerim" (sitenin sayfası). Adres
// bilgileri (ad soyad, açık adres) sadece bu bileşenin hafızasında ve butonda; mesaja, oturuma, bizim backend'e gitmez.
// Form açıkken sohbet kutusu kapalı ve sesli mod duraklar (onFormOpen).

type FormState = { mode: 'new' } | { mode: 'edit'; id: string } | null;

type Props = {
  checkout: CheckoutAdapter;
  onClose: () => void;
  onFormOpen?: (open: boolean) => void;
  // Gün işi G6: yeni adres formu boş açık başlar.
  startNew?: boolean;
};

export function AddressBookCard({ checkout, onClose, onFormOpen, startNew = false }: Props) {
  const capabilities = checkout.capabilities();
  const [addresses, setAddresses] = useState<Address[] | null | undefined>(undefined);
  const [form, setForm] = useState<FormState>(startNew ? { mode: 'new' } : null);
  const [notice, setNotice] = useState<string | null>(null);
  const [version, setVersion] = useState(0);
  const formOpenRef = useRef(onFormOpen);

  useEffect(() => {
    formOpenRef.current = onFormOpen;
  });

  useEffect(() => {
    let alive = true;
    checkout
      .addresses()
      .then((list) => alive && setAddresses(list))
      .catch(() => alive && setAddresses(null));
    return () => {
      alive = false;
    };
  }, [checkout, version]);

  useEffect(() => {
    formOpenRef.current?.(form !== null);
  }, [form]);
  useEffect(() => () => formOpenRef.current?.(false), []);

  function saved(message: string) {
    setForm(null);
    setAddresses(undefined);
    setNotice(message);
    setVersion((value) => value + 1);
  }

  if (form !== null) {
    return (
      <AddressFormCard
        key={form.mode === 'edit' ? `edit-${form.id}` : 'new'}
        checkout={checkout}
        editId={form.mode === 'edit' ? form.id : undefined}
        onSaved={() => saved(form.mode === 'edit' ? 'Adres güncellendi.' : 'Yeni adresin kaydedildi.')}
        onCancel={() => setForm(null)}
      />
    );
  }

  if (addresses === undefined) return <div className="tc-flow-note">Adreslerin yükleniyor…</div>;
  const manageUrl = checkout.newAddressUrl();

  return (
    <div className="tc-form">
      <div className="tc-flow-note">
        {addresses === null ? 'Kayıtlı adreslerin şu an okunamadı.' : addresses.length === 0 ? 'Kayıtlı adresin yok.' : 'Kayıtlı adreslerin:'}
      </div>
      {addresses && addresses.length > 0 && (
        <div className="tc-choice-list" role="list">
          {addresses.map((item) => (
            <div key={item.id} role="listitem" className="tc-choice-row">
              <div className="tc-choice tc-choice-static">
                <span>{item.title}</span>
                {item.detail && <span className="tc-choice-detail">{item.detail}</span>}
                {item.name && <span className="tc-choice-detail">{item.name}</span>}
                {item.line && <span className="tc-choice-detail">{item.line}</span>}
              </div>
              {capabilities.editAddress && (
                <button type="button" className="tc-link-button tc-choice-edit" onClick={() => setForm({ mode: 'edit', id: item.id })} title={`„${item.title}” adresini düzenle`}>
                  Düzenle
                </button>
              )}
            </div>
          ))}
        </div>
      )}
      {notice && (
        <div className="tc-flow-note" role="status">
          {notice}
        </div>
      )}
      <div className="tc-flow-actions">
        {capabilities.addAddress && (
          <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={() => setForm({ mode: 'new' })}>
            Yeni adres ekle
          </button>
        )}
        {manageUrl && (
          <a className="tc-cart-link" href={manageUrl}>
            Adreslerim
          </a>
        )}
        <button type="button" className="tc-link-button" onClick={onClose}>
          Kapat
        </button>
      </div>
    </div>
  );
}
