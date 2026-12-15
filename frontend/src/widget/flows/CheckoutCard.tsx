import { useEffect, useRef, useState, type FormEvent, type KeyboardEvent, type ReactNode } from 'react';
import type { AccountAdapter } from '../account/types';
import type { CartAdapter, CartChangeResult, CartContents } from '../cart/types';
import { CartLineRow, NOT_CHANGED } from '../CartViews';
import { ADDRESS_ORDINAL_FILLER, addressOrdinalIn, isCartRequest, isQuestion, looksLikeQuestion, withoutAddressGeneric, questionParticle, topChoices, matchChoice, matchChoiceLoose, parseCardCommand, phoneAnswer, PHONE_WORDS, restAfter, sameWord, wordsOf } from '../commands';
import type {
  Address,
  Agreement,
  BankAccount,
  CheckoutAdapter,
  CheckoutNotice,
  CheckoutSummary,
  Choice,
  ChoiceList,
  ChoiceOption,
  OrderSuccess,
  SaveAddressResult,
  SummaryRow,
} from '../checkout/types';
import { reportOrderFailure, setOrderOrdinal, startOrderAttempt } from '../checkout/orderDiagnostics';
import { formatPrice } from '../format';
import { AddressFormCard } from './AddressFormCard';
import { siteFallbackText } from './texts';
import { maskPhone, nextStep, previousStep, resumeStep } from './checkoutSteps';
import { navigation } from './navigation';
import { CHECKOUT_STEPS, type CheckoutStep } from './types';

// Sipariş hazırlığı kartı. Akışı kod yönetir: giriş kontrolü → sepet özeti (+ isteğe bağlı indirim kodu) → adres
// (kayıtlı, düzenlenen ya da widget'ta yeni) mağazanın siparişine bağlanır → maskeli telefon onayı → kargo → ödeme yöntemi
// (+ alt seçeneği, ör. kapıda nakit / kart) → mağazanın sipariş özeti → [Siparişi tamamla] → mağazanın ödeme sayfası
// (adres, kargo, ödeme orada seçili gelir; son onay, sözleşmeler ve kart bilgisi orada) ve akış tamamlanır. Bayrak açıksa
// (inChatOrder — WIDGET_IN_CHAT_ORDER, varsayılan kapalı) havale / kapıda ödemede son adımda sözleşme metinleri, işaretsiz
// onay kutusu ve [Siparişi onayla (ödeme yükümlülüğü doğar)]: sipariş sohbette oluşur (sadece elle — sesli / yazılı komut
// onay veremez). Telefon adımında "Hayır, başka numara" widget'ta numara alanı açar; numara seçilen adrese kaydedilir
// (2026-11-24). Tek kargo seçeneği sorulmadan seçilir ve söylenir ("Kargo: Aras Kargo"). Her adımda
// "Geri" bir önceki adıma döner; kartın altındaki tek "Vazgeç" önce sorar (Gizem, 2026-11-23). Adres bağlanamazsa
// kargo/ödeme atlanır ve son adımda "ödeme sayfasında şu adresi seç" hatırlatması çıkar. Adres (ad soyad, açık adres
// dahil) ve telefon sadece bu bileşenin hafızasında; mesaja, oturuma, bizim backend'e gitmez. Tutarlar mağazanın satırları
// (biz hesaplamayız).

const stopKeys = (e: KeyboardEvent) => e.stopPropagation();

export const CANCEL_QUESTION = 'Sipariş hazırlığını bırakmak istediğine emin misin?';


// Kartın yazılı / sesli komutları (2026-11-23 gece): her butonun karşılığı. handle: komutu uygular; null = bu kartın
// komutu değil (metin backend'e gider). reply: sohbete yazılacak kısa onay (null: kart kendi mesajını ekledi), speech:
// sesli modda okunacak (yoksa reply + describe()). describe: o anki adımın kısa tarifi (sesli mod okur); yüklenirken null.
//
// İleri sarma (2026-11-24, sesli / yazılı: "siparişi tamamla → birinci adres → kapıda nakit"): cümle adım adım işlenir;
// her adım kendine ait sözü alır, kalanı sonraki adıma geçer (queued). Telefon ve kargo ATLANMAZ: cümlede cevabı yoksa
// soru sorulur ("Siparişte sonu 47 olan numaran kullanılsın mı?"), cevaptan sonra kalan söz (ör. "kapıda nakit") ödeme
// adımında uygulanır. Tek kargo seçeneği sorulmadan seçilir ve söylenir; birden fazlaysa sorulur (cümlede "aras kargo"
// geçtiyse o seçilir). Söz, ilgili adımın verisi yüklenince işlenir.
const PAYMENT_HINTS = ['kapida', 'nakit', 'havale', 'eft', 'kredi', 'kart', 'odeme', 'iyzico', 'stripe'];
// Ödeme yöntemi adlarında yöntemi ayırt etmeyen sözler ("Kapıda Ödeme"deki "ödeme").
const GENERIC_PAYMENT_WORDS = new Set(['odeme', 'odemesi', 'ile', 've']);
const PHONE_PATTERN = /^(?:90|0)?5\d{9}$/;
const PHONE_FORMAT = 'Cep telefonunu 05XX XXX XX XX biçiminde yaz.';
const PHONE_SAVED = 'Adresindeki telefon güncellendi.';
const FINAL_BY_HAND =
  'Son onayı sesle ya da yazıyla veremezsin: sözleşmeleri okuyup kutuyu işaretle ve "Siparişi onayla"ya elle bas. Ödeme sayfasında tamamlamak istersen "ödeme sayfasına geç" de.';
// storeAs (gece işi B3): müşterinin balonu ekranda kalır ama oturum kaydına metni yerine bu yazılır.
// fromCard (gece işi A9): komutu açık sipariş kartı işledi — kart, müşterinin balonunun altına taşınır.
export type CommandReply = { reply: string | null; speech?: string; storeAs?: string; fromCard?: boolean };
const ADDRESS_NOT_FOUND = 'Bu adresi kayıtlı adreslerinde bulamadım.';
const PHONE_CONFIRM = 'Bu numarayı mı kullanalım?';
const PHONE_NOT_UNDERSTOOD = 'Bunu numara olarak anlayamadım.';
const STORED_ADDRESS = '[adres bilgisi]';
const STORED_PHONE = '[telefon]';
export type CardCommands = {
  handle(text: string): Promise<CommandReply | null>;
  describe(): string | null;
  // Gece işi S: [Özet'e dön] — art arda Geri'ye basmakla aynı sonuç (Özet; adres, telefon, kargo, ödeme yeniden sorulur).
  toSummary(): void;
};

type Props = {
  checkout: CheckoutAdapter;
  account: AccountAdapter | null;
  startStep: CheckoutStep;
  onStep: (step: CheckoutStep) => void;
  onLogin: () => void;
  onRegister: () => void;
  // Müşteri "Vazgeç"i onayladı.
  onCancel: () => void;
  // [Siparişi tamamla]: akış tamamlanır (kart bir daha açılmaz); ardından kart mağazanın ödeme sayfasını açar. note:
  // sohbette onay yapılamadıysa müşteriye söylenecek (ödeme sayfasına yönlendirilir).
  onComplete?: (note?: string) => void;
  // Sohbet içi son onay açık mı (backend'in bayrağı; varsayılan kapalı).
  inChatOrder?: boolean;
  // Sohbette sipariş oluştu: akış tamamlanır, sipariş numarası ve "Siparişlerim".
  onOrdered?: (result: OrderSuccess) => void;
  onCartChanged: () => void;
  // Adres formu açılınca / kapanınca (sohbet kutusu kilidi).
  onFormOpen?: (open: boolean) => void;
  // Yazılı / sesli komutların kaydı (useFlows); kart kapanınca null.
  onCommands?: (commands: CardCommands | null) => void;
  // 2026-12-01: Özet adımında satır başına − / + / × (mevcut sepet adaptörüyle). Yoksa özet salt okunur.
  cart?: CartAdapter | null;
  // Özet adımında yapılan değişiklikle sepet boşaldı: kart kapanır, "Sepetin boşaldı." (useFlows).
  onEmptied?: () => void;
  // Gece işi S (Gizem, 2026-12-01): ödeme yöntemi seçildikten sonra, kart Özet'e dönene kadar sepet kilitli. cartLocked:
  // oturumdan gelen değer (yenileme); onCartLock: değişince (useFlows FlowRef'e yazar).
  cartLocked?: boolean;
  onCartLock?: (locked: boolean) => void;
  // 2026-12-15: bu sohbette kaçıncı sipariş hazırlığı (tamamlanmış kartlar + 1) — yalnız teşhis kaydı için.
  orderOrdinal?: number;
};

// Adres formu: yeni adres ya da kayıtlı adresi düzenleme.
type AddressFormState = { mode: 'new' } | { mode: 'edit'; id: string } | null;

export function CheckoutCard({
  checkout,
  account,
  startStep,
  onStep,
  onLogin,
  onRegister,
  onCancel,
  onComplete,
  onCartChanged,
  onFormOpen,
  onCommands,
  inChatOrder = false,
  onOrdered,
  cart = null,
  onEmptied,
  cartLocked = false,
  onCartLock,
  orderOrdinal = 1,
}: Props) {
  const capabilities = checkout.capabilities();
  // Seçimler hafızada tutulmadığı için oturumdan geri gelen kart adres sonrası adımlardan başlamaz.
  const [step, setStep] = useState<CheckoutStep>(resumeStep(startStep));
  const [summary, setSummary] = useState<CheckoutSummary | null | undefined>(undefined);
  const [summaryVersion, setSummaryVersion] = useState(0);
  // Özet adımının düzenlenebilir satırları (sepet adaptörünün listesi; özetle aynı tazelikte okunur) ve bu kartta
  // satır değiştirildi mi (boşalınca kart kapanır; kart boş sepetle açıldıysa eski davranış: "Sepetin boş.").
  const [contents, setContents] = useState<CartContents | null | undefined>(undefined);
  const edited = useRef(false);
  const [addresses, setAddresses] = useState<Address[] | null | undefined>(undefined);
  const [addressForm, setAddressForm] = useState<AddressFormState>(null);
  // Gece işi B2: sözü birden çok adrese uydu — yalnız uyanların butonları + "Hangi adres: … mı, … mu?".
  const [addressChoices, setAddressChoices] = useState<Address[] | null>(null);
  // Gece işi B3: tek adrese uyan söz — "„Ev” (Kadıköy / İstanbul) adresini mi seçiyorsun?" + Evet / Başka adres.
  const [addressConfirm, setAddressConfirm] = useState<Address | null>(null);
  // B3: telefon adımında yazılan numara (yalnız bu bileşenin hafızasında): "Bu numarayı mı kullanalım?" → Evet: form dolu.
  const [phoneDraft, setPhoneDraft] = useState<string | null>(null);
  const [phoneDraftAsked, setPhoneDraftAsked] = useState(false);
  const [address, setAddress] = useState<Address | null>(null);
  // Adres mağazanın siparişine bağlandı mı (bağlanamazsa kargo / ödeme widget'ta seçilmez, hatırlatma çıkar).
  const [bound, setBound] = useState(false);
  // H2 (2026-12-15): mağaza tazelemeye rağmen sayfanın yenilenmesini istedi — adres adımında mağazanın mesajı ve
  // [Ödeme sayfasında devam et] (kart sessizce son adıma geçmez).
  const [siteFallback, setSiteFallback] = useState<string | null>(null);
  const [phoneConfirmed, setPhoneConfirmed] = useState<boolean | null>(null);
  const [options, setOptions] = useState<ChoiceList | null | undefined>(undefined);
  const [shipping, setShipping] = useState<Choice | null>(null);
  const [payment, setPayment] = useState<Choice | null>(null);
  const [paymentOption, setPaymentOption] = useState<ChoiceOption | null>(null);
  // Alt seçenekleri olan ödeme yöntemine basıldı: alt seçenek soruluyor.
  const [pendingPayment, setPendingPayment] = useState<Choice | null>(null);
  const [orderSummary, setOrderSummary] = useState<CheckoutSummary | null | undefined>(undefined);
  const [notice, setNotice] = useState<CheckoutNotice | null>(null);
  const [busy, setBusy] = useState(false);
  const [confirmCancel, setConfirmCancel] = useState(false);
  // "Hayır, başka numara": widget'ta numara alanı (numara sadece bu alanda ve adres kaydında).
  const [phoneForm, setPhoneForm] = useState(false);
  const [phoneError, setPhoneError] = useState<string | null>(null);
  // Kendiliğinden yapılan işlerin kısa notu (telefon güncellendi, tek kargo seçildi); bir sonraki adımda görünür.
  const [notes, setNotes] = useState<string[]>([]);
  // Sohbet içi son onay: sözleşme metinleri (undefined: yükleniyor, null: okunamadı) ve onay kutusu (işaretsiz başlar).
  const [agreements, setAgreements] = useState<Agreement[] | null | undefined>(undefined);
  const [accepted, setAccepted] = useState(false);
  const couponRef = useRef<HTMLInputElement>(null);
  const phoneRef = useRef<HTMLInputElement>(null);
  // Çift tıklama kilidi: sipariş isteği bir kez gider.
  const placing = useRef(false);
  // Tek kargo kendiliğinden seçildi (Geri bu adımı atlar) ve hangi liste için denendi (hata olursa tekrar denenmez).
  const [autoShipping, setAutoShipping] = useState(false);
  const autoTried = useRef<ChoiceList | null>(null);
  const loggedIn = account ? account.session().loggedIn : true;
  // Sepet kilidi: ödeme seçilince açılır, Özet'e dönünce kalkar (yenilemede FlowRef'ten gelir).
  const locked = useRef(cartLocked && resumeStep(startStep) !== 'summary');
  function setLocked(next: boolean) {
    if (locked.current === next) return;
    locked.current = next;
    onCartLock?.(next);
  }
  // Bağlanamayan adreste kargo / ödeme adımları yok.
  const effective = bound ? capabilities : { ...capabilities, shipping: false, payment: false };
  const hasPhone = maskPhone(address?.phone ?? null) !== null;
  // Sohbet içi son onay bu seçimlerle mümkün mü (bayrak + platform + bağlı adres + kart dışı yöntem + alt seçenek).
  const inChatBase =
    inChatOrder &&
    capabilities.placeOrder === true &&
    typeof checkout.placeOrder === 'function' &&
    typeof checkout.agreements === 'function' &&
    bound &&
    payment?.inChatOrder === true &&
    (!payment.options || paymentOption !== null);

  useEffect(() => {
    if (!loggedIn || step !== 'summary') return;
    let alive = true;
    // Satırlar ve toplamlar birlikte, mağazadan taze (cart/load); boşaldıysa (bu kartta değiştirildiyse) kart kapanır.
    Promise.all([checkout.summary().catch(() => null), cart ? cart.getContents().catch(() => null) : Promise.resolve(null)]).then(([loaded, lines]) => {
      if (!alive) return;
      setSummary(loaded);
      setContents(lines);
      if (edited.current && loaded !== null && loaded.lines.length === 0) onEmptied?.();
    });
    return () => {
      alive = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [checkout, cart, loggedIn, step, summaryVersion]);

  useEffect(() => {
    if (!loggedIn || step !== 'address') return;
    let alive = true;
    checkout
      .addresses()
      .then((loaded) => {
        if (!alive) return;
        if (loaded === null) cardFailure('adres listesi', null);
        setAddresses(loaded);
        // Kayıtlı adres yoksa form doğrudan açılır.
        if (loaded !== null && loaded.length === 0 && capabilities.addAddress) setAddressForm({ mode: 'new' });
      })
      .catch(() => {
        if (!alive) return;
        cardFailure('adres listesi', null);
        setAddresses(null);
      });
    return () => {
      alive = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [checkout, loggedIn, step]);

  useEffect(() => {
    if (!loggedIn || (step !== 'shipping' && step !== 'payment')) return;
    let alive = true;
    const listStep = step === 'shipping' ? 'kargo listesi' : 'ödeme listesi';
    (step === 'shipping' ? checkout.shippingOptions() : checkout.paymentMethods())
      .then((loaded) => {
        if (!alive) return;
        if (loaded === null) cardFailure(listStep, null);
        setOptions(loaded);
      })
      .catch(() => {
        if (!alive) return;
        cardFailure(listStep, null);
        setOptions(null);
      });
    return () => {
      alive = false;
    };
  }, [checkout, loggedIn, step]);

  useEffect(() => {
    if (!loggedIn || step !== 'finish' || !bound) return;
    let alive = true;
    checkout
      .orderSummary()
      .then((loaded) => {
        if (!alive) return;
        if (loaded === null) cardFailure('sipariş özeti', null);
        setOrderSummary(loaded);
      })
      .catch(() => {
        if (!alive) return;
        cardFailure('sipariş özeti', null);
        setOrderSummary(null);
      });
    return () => {
      alive = false;
    };
  }, [checkout, loggedIn, step, bound]);

  // Sohbet içi son onay: sözleşme metinleri mağazadan (her girişte taze).
  useEffect(() => {
    if (!loggedIn || step !== 'finish' || !inChatBase || !checkout.agreements) return;
    let alive = true;
    checkout
      .agreements()
      .then((loaded) => {
        if (!alive) return;
        const usable = loaded && loaded.length > 0 ? loaded : null;
        if (usable === null) cardFailure('sözleşmeler', null);
        setAgreements(usable);
      })
      .catch(() => {
        if (!alive) return;
        cardFailure('sözleşmeler', null);
        setAgreements(null);
      });
    return () => {
      alive = false;
    };
  }, [checkout, loggedIn, step, inChatBase]);

  // Adres ya da telefon formu açıkken sohbet kutusu kapalı (sesli mod durur); kart kapanırsa kilit kalkar.
  useEffect(() => {
    onFormOpen?.((addressForm !== null && step === 'address') || (phoneForm && step === 'phone'));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [addressForm, phoneForm, step]);
  useEffect(
    () => () => onFormOpen?.(false),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [],
  );

  // Komutlar her çizimde güncel durumu görsün diye ref'te; kayıt bir kez.
  const handleRef = useRef<CardCommands['handle']>(async () => null);
  // İleri sarmada sonraki adımlarda işlenecek söz; waiting: sözün cevap vermediği, müşteriye sorulan adım (o adım
  // cevaplanınca söz sonraki adımda yeniden denenir).
  const queued = useRef<{ text: string; waiting: CheckoutStep | null } | null>(null);
  const advanceRef = useRef<(text: string) => Promise<void>>(async () => undefined);
  // go() ile istenen adım: yeni adım çizilene kadar tarif (sesli mod) okunmaz — eski adımın sorusu okunmasın.
  const pendingStep = useRef<CheckoutStep | null>(null);
  const chooseShippingRef = useRef<(choice: Choice, auto?: boolean) => Promise<void>>(async () => undefined);
  const describeRef = useRef<CardCommands['describe']>(() => null);
  // Teşhis kaydının "bu sohbette kaçıncı sipariş" alanı.
  useEffect(() => {
    setOrderOrdinal(orderOrdinal);
  }, [orderOrdinal]);
  // H7: her kart yeni bir sipariş denemesi — bu denemenin ilk başarısızlığı konsola yazılır.
  useEffect(() => {
    startOrderAttempt();
  }, []);
  // Oturumdan kilitli gelen kart Özet'ten başlıyorsa kilit kalkar.
  useEffect(() => {
    if (cartLocked && !locked.current) onCartLock?.(false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const toSummaryRef = useRef<() => void>(() => undefined);
  useEffect(() => {
    onCommands?.({ handle: (text) => handleRef.current(text), describe: () => describeRef.current(), toSummary: () => toSummaryRef.current() });
    return () => onCommands?.(null);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Adımın verisi yüklenince: tek kargo seçeneği kendiliğinden seçilir; bekleyen söz (ileri sarma) bu adımda denenir.
  useEffect(() => {
    if (busy || !loggedIn) return;
    if (step === 'shipping' && options && options.choices.length === 1 && autoTried.current !== options) {
      autoTried.current = options;
      void chooseShippingRef.current(options.choices[0], true);
      return;
    }
    const pending = queued.current;
    if (pending === null || pending.waiting === step) return;
    const ready =
      (step === 'address' && addresses !== undefined && addressForm === null) ||
      ((step === 'shipping' || step === 'payment') && options !== undefined) ||
      step === 'phone' ||
      step === 'finish' ||
      step === 'summary';
    if (!ready) return;
    if (step === 'finish' || step === 'summary') {
      queued.current = null;
      return;
    }
    void advanceRef.current(pending.text);
  }, [step, addresses, options, busy, addressForm, loggedIn]);

  // keep: bir sonraki adımda görünecek notlar (kendiliğinden yapılanlar).
  function go(next: CheckoutStep, keep: string[] = []) {
    // 2026-12-01: geriye gidilince (Geri butonu dahil) saklı söz silinir — müşteri adımı yeniden cevaplıyor; eski söz
    // sonraki adımlarda kendiliğinden uygulanmasın.
    if (CHECKOUT_STEPS.indexOf(next) < CHECKOUT_STEPS.indexOf(step)) queued.current = null;
    // Gece işi S: Özet'e dönünce sepet düzenlemesi yeniden açılır (ödeme ileride yeniden sorulur: adres seçimi sıfırlar).
    if (next === 'summary') setLocked(false);
    // Kargo / ödeme seçenekleri, mağazanın özeti ve sözleşmeler her adımda taze okunur; onay kutusu işaretsiz başlar.
    if (next === 'shipping' || next === 'payment') setOptions(undefined);
    if (next === 'finish') {
      setOrderSummary(undefined);
      setAgreements(undefined);
      setAccepted(false);
    }
    if (next !== 'shipping') autoTried.current = null;
    setPendingPayment(null);
    setPhoneForm(false);
    setPhoneError(null);
    setAddressChoices(null);
    setAddressConfirm(null);
    setPhoneDraft(null);
    setPhoneDraftAsked(false);
    setSiteFallback(null);
    setNotes(keep);
    pendingStep.current = next;
    setStep(next);
    setNotice(null);
    setConfirmCancel(false);
    onStep(next);
  }

  const orderUrl = checkout.orderUrl();
  const cartUrl = checkout.cartUrl();
  // Tek kargo kendiliğinden seçildiyse ödeme adımında "Geri" kargoyu atlar (yoksa yine kendiliğinden seçilirdi).
  const previous =
    step === 'payment' && autoShipping ? previousStep('shipping', effective, hasPhone) : previousStep(step, effective, hasPhone);

  const backButton = (onBack: () => void = () => previous && go(previous)) => (
    <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={onBack} disabled={busy}>
      Geri
    </button>
  );
  const back = previous ? backButton() : null;

  // Kartın altındaki tek "Vazgeç": önce sorar.
  const footer = confirmCancel ? (
    <div className="tc-checkout-cancel" role="group" aria-label="Vazgeç">
      <div className="tc-flow-note">{CANCEL_QUESTION}</div>
      <div className="tc-flow-actions">
        <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={onCancel}>
          Evet, bırak
        </button>
        <button type="button" className="tc-flow-button" onClick={() => setConfirmCancel(false)}>
          Hayır, devam et
        </button>
      </div>
    </div>
  ) : (
    <div className="tc-checkout-footer">
      <button type="button" className="tc-link-button" onClick={() => setConfirmCancel(true)} disabled={busy}>
        Vazgeç
      </button>
    </div>
  );
  const card = (children: ReactNode) => (
    <div className="tc-form">
      {notes.length > 0 && (
        <div className="tc-flow-note tc-flow-done" role="status">
          {notes.join(' ')}
        </div>
      )}
      {children}
      {footer}
    </div>
  );

  const noticeView = notice && (
    <div className={notice.status === 'ok' ? 'tc-flow-note' : 'tc-flow-error'} role={notice.status === 'ok' ? 'status' : 'alert'}>
      {notice.message}{' '}
      {notice.url && (
        <a className="tc-cart-link" href={notice.url}>
          Sitede devam et
        </a>
      )}
    </div>
  );

  // eslint-disable-next-line react-hooks/refs
  handleRef.current = handleCommand;
  // eslint-disable-next-line react-hooks/refs
  describeRef.current = describeStep;
  // eslint-disable-next-line react-hooks/refs
  advanceRef.current = advance;
  // eslint-disable-next-line react-hooks/refs
  chooseShippingRef.current = chooseShipping;
  // eslint-disable-next-line react-hooks/refs
  toSummaryRef.current = toSummary;

  // [Özet'e dön]: art arda Geri ile aynı yer — Özet adımı (formlar kapanır, saklı söz silinir).
  function toSummary() {
    queued.current = null;
    setAddressForm(null);
    if (step !== 'summary') go('summary');
    else setLocked(false);
  }

  if (!loggedIn) {
    return card(
      <>
        <div className="tc-flow-note">Siparişi tamamlamak için giriş yapmalısın.</div>
        <div className="tc-flow-actions">
          <button type="button" className="tc-flow-button" onClick={onLogin}>
            Giriş yap
          </button>
          <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={onRegister}>
            Üye ol
          </button>
        </div>
        {orderUrl && (
          <div className="tc-flow-hint">
            Üye olmadan alışverişi mağazanın ödeme sayfasında tamamlayabilirsin:{' '}
            <a className="tc-cart-link" href={orderUrl}>
              Ödeme sayfasına git
            </a>
          </div>
        )}
      </>,
    );
  }

  async function run<T>(operation: () => Promise<T>): Promise<T | null> {
    if (busy) return null;
    setBusy(true);
    try {
      return await operation();
    } catch {
      setNotice({ status: 'error', message: 'İşlem yapılamadı, birazdan tekrar dener misin?' });
      return null;
    } finally {
      setBusy(false);
    }
  }

  // Özet adımında satır işlemi (− / + / ×): sepet adaptörüyle, sonra özet ve satırlar taze okunur.
  async function changeLine(operation: () => Promise<CartChangeResult>) {
    const result = await run(operation);
    edited.current = true;
    if (result !== null && !result.ok) setNotice({ status: 'error', message: result.message || NOT_CHANGED });
    else if (result === null) setNotice({ status: 'error', message: NOT_CHANGED });
    else setNotice(null);
    setSummaryVersion((version) => version + 1);
    onCartChanged();
  }

  async function applyCoupon(code: string) {
    const result = await run(() => checkout.applyCoupon(code));
    if (result === null) return;
    setNotice(result);
    if (result.status === 'ok') {
      if (couponRef.current) couponRef.current.value = '';
      setSummaryVersion((version) => version + 1);
      onCartChanged();
    }
  }

  function handleCoupon(e: FormEvent) {
    e.preventDefault();
    const code = couponRef.current?.value ?? '';
    if (code.trim() === '') {
      setNotice({ status: 'error', message: 'İndirim kodunu yazar mısın?' });
      return;
    }
    void applyCoupon(code);
  }

  async function chooseAddress(chosen: Address) {
    let isBound = false;
    if (capabilities.setAddress) {
      setSiteFallback(null);
      const result = await run(() => checkout.setAddress(chosen.id));
      if (result === null) return;
      if (!result.ok && result.siteOnly) {
        // H2: adım adım ilerlenmez; ileri sarmanın kalan sözü de uygulanmaz. Liste açık kalır (müşteri yeniden deneyebilir).
        queued.current = null;
        setAddressConfirm(null);
        setAddressChoices(null);
        setSiteFallback(result.message);
        cardFailure('adres', result.message);
        return;
      }
      isBound = result.ok;
    }
    setAddress(chosen);
    setBound(isBound);
    setPhoneConfirmed(null);
    setShipping(null);
    setPayment(null);
    setPaymentOption(null);
    const caps = isBound ? capabilities : { ...capabilities, shipping: false, payment: false };
    go(nextStep('address', caps, maskPhone(chosen.phone) !== null));
  }

  async function reloadAddresses(): Promise<Address[] | null> {
    setAddressForm(null);
    setAddresses(undefined);
    const list = await checkout.addresses().catch(() => null);
    setAddresses(list);
    return list;
  }

  // Yeni adres kaydedildi: liste yenilenir, yeni adres seçilir ve siparişe bağlanır.
  async function addressSaved(id: string | null) {
    const list = await reloadAddresses();
    const created = list?.find((item) => item.id === id) ?? (id === null ? list?.[list.length - 1] : undefined);
    if (created) await chooseAddress(created);
  }

  // Kayıtlı adres düzenlendi: liste yenilenir, müşteri adresini seçer.
  async function addressEdited() {
    await reloadAddresses();
    setNotice({ status: 'ok', message: 'Adres güncellendi.' });
  }

  // auto: tek seçenek kendiliğinden seçildi — müşteriye söylenir ("Kargo: Aras Kargo").
  async function chooseShipping(choice: Choice, auto = false) {
    const result = await run(() => checkout.setShipping(choice.id));
    if (result === null) return;
    if (!result.ok) {
      cardFailure('kargo seçimi', result.message);
      setNotice({ status: 'error', message: result.message });
      return;
    }
    setAutoShipping(auto);
    setShipping(choice);
    // Kargo değişince ödeme yöntemleri yeniden okunur ve seçilir.
    setPayment(null);
    setPaymentOption(null);
    go(nextStep('shipping', effective, hasPhone), auto ? [...notes, `Kargo: ${choice.label}${choice.detail ? ` (${choice.detail})` : ''}.`] : []);
  }

  async function choosePayment(choice: Choice, option: ChoiceOption | null) {
    // Alt seçenekleri olan yöntemde önce alt seçenek sorulur (ör. kapıda ödeme: nakit / kart).
    if (option === null && choice.options && choice.options.length > 0) {
      setPendingPayment(choice);
      setNotice(null);
      return;
    }
    const result = await run(() => (option ? checkout.setPayment(choice.id, option.id) : checkout.setPayment(choice.id)));
    if (result === null) return;
    if (!result.ok) {
      cardFailure('ödeme seçimi', result.message);
      setNotice({ status: 'error', message: result.message });
      return;
    }
    setPayment(choice);
    setPaymentOption(option);
    setLocked(true);
    go(nextStep('payment', effective, hasPhone));
  }

  function answerPhone(confirmed: boolean) {
    setPhoneConfirmed(confirmed);
    go(nextStep('phone', effective, true));
  }

  // "Hayır, başka numara": numara alanı açılır (adres düzenlenebiliyorsa); yoksa numara ödeme sayfasında değişir.
  function otherPhone(): CommandReply {
    if (capabilities.editAddress && address) {
      setPhoneForm(true);
      setPhoneError(null);
      setNotice(null);
      return { reply: 'Yeni numaranı aşağıdaki alana yaz.', speech: 'Yeni numaranı güvenliğin için aşağıdaki alana elle yaz.' };
    }
    answerPhone(false);
    return { reply: 'Tamam, numarayı ödeme sayfasında değiştirebilirsin.' };
  }

  // Yeni numara seçilen adrese kaydedilir (T-Soft'ta siparişe özel telefon alanı yok; numara adresten okunuyor):
  // adresin mağazadaki değerleri + yeni numara → address/save/{ID}; sipariş adrese bağlıysa yeniden bağlanır. Numara
  // sadece bu istekte ve bileşenin hafızasında.
  async function savePhone(e: FormEvent) {
    e.preventDefault();
    const target = address;
    if (!target) return;
    const digits = (phoneRef.current?.value ?? '').replace(/\D/g, '');
    if (!PHONE_PATTERN.test(digits)) {
      setPhoneError(PHONE_FORMAT);
      return;
    }
    const phone = `0${digits.slice(-10)}`;

    const result = await run(async (): Promise<SaveAddressResult> => {
      const values = await checkout.address(target.id);
      if (values === null) return { status: 'error', message: 'Adresin şu an okunamadı; numarayı ödeme sayfasında değiştirebilirsin.', errors: {} };
      const saved = await checkout.saveAddress({ ...values, mobile_phone: phone }, target.id);
      if (saved.status === 'ok' && bound && capabilities.setAddress) await checkout.setAddress(target.id).catch(() => null);
      return saved;
    });
    if (result === null) return;

    if (result.status === 'ok') {
      if (phoneRef.current) phoneRef.current.value = '';
      setAddress({ ...target, phone });
      setPhoneConfirmed(true);
      go(nextStep('phone', effective, true), [PHONE_SAVED]);
      return;
    }
    if (result.status === 'site') {
      setNotice({ status: 'site', message: result.message, url: result.url });
      return;
    }
    setPhoneError(result.errors.mobile_phone ?? result.message ?? Object.values(result.errors)[0] ?? 'Numara kaydedilemedi, birazdan tekrar dener misin?');
  }

  function complete() {
    if (!orderUrl) return;
    onComplete?.();
    navigation.go(orderUrl);
  }

  // Sohbet içi son onay: sadece kutu işaretliyken butona elle basınca. İstek bir kez gider (placing); hata olursa ödeme
  // sayfasına geçilir.
  async function placeOrder() {
    if (placing.current || !accepted || !payment || !checkout.placeOrder) return;
    placing.current = true;
    setBusy(true);
    let failure: { message: string; url: string | null };
    try {
      // G7b: sipariş öncesi sepet satırları (Özet'te okunan; ödeme seçilince sepet kilitli) — sipariş olayları için.
      const lines = (contents?.lines ?? []).map((line) => ({ productId: line.productId, variantId: line.variantId, quantity: line.quantity }));
      const result = await checkout.placeOrder({ paymentId: payment.id, optionId: paymentOption?.id ?? null, lines });
      if (result.status === 'ok') {
        onCartChanged();
        onOrdered?.({ orderNumber: result.orderNumber, ordersUrl: result.ordersUrl, message: result.message ?? null, bank: result.bank ?? null });
        return;
      }
      failure = { message: result.message, url: result.url ?? orderUrl };
      cardFailure('sipariş onayı', result.message);
    } catch (error) {
      // H7: beklenmeyen hata da teşhis kaydına (yalnız hatanın türü; içeriği kişisel veri taşıyabilir).
      cardFailure('sipariş onayı', `istisna: ${error instanceof Error ? error.name : typeof error}`);
      failure = { message: 'Sipariş burada tamamlanamadı; ödeme sayfasında devam edebilirsin.', url: orderUrl };
    } finally {
      setBusy(false);
    }
    onComplete?.(failure.message);
    if (failure.url) navigation.go(failure.url);
  }

  // Yazılı / sesli komut: butonla aynı işi yapar.
  async function handleCommand(text: string): Promise<CommandReply | null> {
    // Yazım toleransı yalnız kartın gezinme kelimelerinde; seçilebilen adres / kargo / ödeme adları korunur.
    const protectedWords = [
      ...(addresses ?? []).flatMap((item) => [item.title, item.detail]),
      ...(options?.choices ?? []).flatMap((choice) => [choice.label, ...(choice.options ?? []).map((option) => option.label)]),
    ].flatMap(wordsOf);
    const command = parseCardCommand(text, protectedWords);

    if (confirmCancel) {
      if (command?.type === 'yes' || command?.type === 'cancel') {
        onCancel();
        return { reply: null, speech: 'Tamam, sipariş hazırlığını bıraktım; sepetin olduğu gibi duruyor.' };
      }
      if (command?.type === 'no' || command?.type === 'continue') {
        setConfirmCancel(false);
        return { reply: 'Devam ediyoruz.' };
      }
      return null;
    }
    if (command?.type === 'cancel') {
      setConfirmCancel(true);
      return { reply: CANCEL_QUESTION, speech: `${CANCEL_QUESTION} Evet ya da hayır.` };
    }
    if (busy || placing.current) return null;

    if (!loggedIn) {
      if (command?.type === 'login') {
        onLogin();
        return { reply: null, speech: 'Giriş formunu açtım. Güvenliğin için bilgileri elle yaz.' };
      }
      if (command?.type === 'register') {
        onRegister();
        return { reply: null, speech: 'Üyelik formunu açtım. Güvenliğin için bilgileri elle yaz.' };
      }
      return null;
    }

    if (command?.type === 'back') {
      if (step === 'payment' && pendingPayment) {
        setPendingPayment(null);
        return { reply: 'Ödeme yöntemlerine döndüm.' };
      }
      if (step === 'phone' && phoneForm) {
        setPhoneForm(false);
        setPhoneError(null);
        return { reply: 'Telefon sorusuna döndüm.' };
      }
      if (step === 'address' && addressForm !== null) return null;
      if (!previous) return { reply: 'Bu ilk adım; geri gidilecek adım yok.' };
      queued.current = null;
      go(previous);
      return { reply: 'Bir önceki adıma döndüm.' };
    }
    // "adreslerim": kartın adres adımı (Düzenle ve yeni adres orada).
    if (command?.type === 'addresses') {
      if (step !== 'address') {
        queued.current = null;
        go('address');
      }
      return { reply: 'Kayıtlı adreslerin kartta; düzenlemek için "Düzenle"ye basabilirsin.' };
    }
    if (command?.type === 'goOrderPage') {
      if (!orderUrl) return { reply: 'Ödeme sayfası bulunamadı; sepet sayfasından devam edebilirsin.' };
      complete();
      return { reply: null, speech: 'Ödeme sayfasını açıyorum.' };
    }

    switch (step) {
      case 'summary': {
        const canProceed = summary && summary.lines.length > 0 && !summary.locked && summary.minimumOrder === null;
        if ((command?.type === 'continue' || command?.type === 'yes') && canProceed) {
          go('address');
          return { reply: 'Tamam, adrese geçiyoruz.' };
        }
        // İleri sarma: "birinci adres", "ev adresi" (+ sonraki adımların sözleri).
        if (canProceed && command === null && (addressOrdinalIn(text) !== null || wordsOf(text).some((word) => word.startsWith('adres')))) {
          queued.current = { text, waiting: null };
          go('address');
          return { reply: null };
        }
        // B2: adres başlığı, ilçe ya da il sözü ("Esenler İstanbul") da adres adımına taşınır (soru değilse).
        if (canProceed && command === null && !looksLikeQuestion(text)) {
          const list = await checkout.addresses().catch(() => null);
          if (list && topChoices(text, list.map((item) => [item.title, item.detail])).length > 0) {
            queued.current = { text, waiting: null };
            go('address');
            return { reply: null };
          }
        }
        break;
      }
      case 'address': {
        if (addressForm !== null) return null;
        if (command?.type === 'newAddress' && capabilities.addAddress) {
          setAddressForm({ mode: 'new' });
          return { reply: 'Yeni adres formunu açtım.', speech: 'Yeni adres formunu açtım. Güvenliğin için bilgileri elle yaz.' };
        }
        if (command?.type === 'continue' && (addresses === null || addresses?.length === 0)) {
          go('finish');
          return { reply: 'Tamam.' };
        }
        // B3: tek adres onayı bekleniyor.
        if (addressConfirm) {
          if (command?.type === 'yes') {
            const chosen = addressConfirm;
            await chooseAddress(chosen);
            return { reply: `„${chosen.title}” adresi seçildi.` };
          }
          if (command?.type === 'no') {
            setAddressConfirm(null);
            return { reply: null, speech: describeAddresses() };
          }
        }
        if (command === null) {
          const reply = await answerStep(text, true);
          if (reply !== null) return reply.startsWith('Hangi adres') ? { reply, speech: reply } : { reply };
        }
        // B3: kartın komutu ve soru olmayan metin backend'e gitmez; il, ilçe ve kısaltılmış açık adresle eşleştirilir.
        if (command === null && !isQuestion(text) && !isCartRequest(text) && addresses !== undefined) return guessAddress(text);
        break;
      }
      case 'phone': {
        if (phoneForm) return null;
        // B3: yazılan numara onay bekliyor.
        if (phoneDraftAsked) {
          if (command?.type === 'yes') {
            setPhoneDraftAsked(false);
            setPhoneForm(true);
            setPhoneError(null);
            return { reply: 'Yeni numaranı aşağıdaki alana yaz.', speech: 'Numarayı alana yazdım; kontrol edip kaydet.' };
          }
          if (command?.type === 'no') {
            setPhoneDraft(null);
            setPhoneDraftAsked(false);
            return { reply: null, speech: `${phoneQuestion()} "Evet" ya da "başka numara" diyebilirsin.` };
          }
        }
        if (command?.type === 'yes') {
          answerPhone(true);
          return { reply: 'Tamam, bu numara kullanılacak.' };
        }
        if (command?.type === 'no') return otherPhone();
        if (command === null) {
          const reply = await answerStep(text, true);
          if (reply !== null) return { reply };
          // Cümle sonraki adımlara ait ("kapıda nakit"): saklanır, önce telefon sorulur.
          if (hasLaterHint(text)) {
            queued.current = { text, waiting: 'phone' };
            return { reply: `Önce telefon: ${phoneQuestion()}`, speech: `Önce telefon. ${phoneQuestion()} Evet ya da başka numara.` };
          }
        }
        // B3: numara kalıbındaysa onay sorulur; değilse "anlayamadım" + adımın kendi butonları. Backend'e gitmez.
        if (command === null && !isQuestion(text) && !isCartRequest(text)) {
          const digits = text.replace(/[\s()\-.+]/g, '');
          if (PHONE_PATTERN.test(digits) && capabilities.editAddress && address) {
            setPhoneDraft(`0${digits.slice(-10)}`);
            setPhoneDraftAsked(true);
            return { reply: PHONE_CONFIRM, speech: `${PHONE_CONFIRM} Evet ya da hayır.`, storeAs: STORED_PHONE };
          }
          setPhoneDraft(null);
          setPhoneDraftAsked(false);
          return { reply: PHONE_NOT_UNDERSTOOD, speech: `${PHONE_NOT_UNDERSTOOD} ${phoneQuestion()}`, storeAs: STORED_PHONE };
        }
        break;
      }
      case 'shipping':
      case 'payment': {
        const choices = options?.choices ?? [];
        if (command?.type === 'continue' && choices.length === 0) {
          go('finish');
          return { reply: 'Tamam.' };
        }
        if (command === null) {
          const reply = await answerStep(text, true);
          if (reply !== null) return { reply };
          if (step === 'shipping' && choices.length > 1 && hasPaymentHint(text)) {
            queued.current = { text, waiting: 'shipping' };
            const list = choices.map((choice) => choice.label).join(' mi, ');
            return { reply: `Önce kargoyu seçelim: ${list} mi?` };
          }
        }
        break;
      }
      case 'finish':
        // Sohbet içi son onay sadece elle: komut onay vermez.
        if (inChatBase && agreements) {
          if (command?.type === 'complete' || command?.type === 'continue' || command?.type === 'yes') return { reply: FINAL_BY_HAND };
          break;
        }
        if ((command?.type === 'complete' || command?.type === 'continue' || command?.type === 'yes') && orderUrl) {
          complete();
          return { reply: null, speech: 'Ödeme sayfasını açıyorum. Son onayı ve sözleşmeleri orada verebilirsin.' };
        }
        break;
    }

    if (command?.type === 'complete') return { reply: 'Önce bu adımı bitirelim.' };
    return null;
  }

  // B3: adres adımında anlaşılmayan söz il, ilçe ve kısaltılmış açık adresle eşleştirilir (backend'e gitmez). Botun
  // sorusunda yalnız başlık + ilçe / il; oturum kaydına müşterinin metni yerine "[adres bilgisi]".
  function guessAddress(text: string): CommandReply {
    const list = addresses ?? [];
    const matched = topChoices(withoutAddressGeneric(text), list.map((item) => [item.detail, item.line ?? ''])).map((i) => list[i]);
    if (matched.length === 1) {
      const chosen = matched[0];
      setAddressChoices(null);
      setAddressConfirm(chosen);
      const question = addressConfirmQuestion(chosen);
      return { reply: question, speech: `${question} Evet ya da başka adres.`, storeAs: STORED_ADDRESS };
    }
    if (matched.length > 1) {
      setAddressConfirm(null);
      setAddressChoices(matched);
      const question = addressQuestion(matched);
      return { reply: question, speech: question, storeAs: STORED_ADDRESS };
    }
    setAddressConfirm(null);
    setAddressChoices(null);
    return { reply: ADDRESS_NOT_FOUND, speech: `${ADDRESS_NOT_FOUND} ${describeAddresses()}`, storeAs: STORED_ADDRESS };
  }

  function describeAddresses(): string {
    const list = addresses ?? [];
    if (list.length === 0) return 'Kayıtlı adresin yok. "Yeni adres ekle" diyebilirsin.';
    return `Siparişin hangi adrese gelsin? ${list.map((item, i) => `${i + 1}) ${item.title}${item.detail ? `, ${item.detail}` : ''}.`).join(' ')}`;
  }

  // İleri sarma: bekleyen söz bu adımda denenir; cevap yoksa söz bekler, adımın sorusu sorulur.
  async function advance(text: string) {
    const reply = await answerStep(text, false);
    // Ödeme adımına cevap olmayan saklı söz atılır: sonraki adım son adım; ödeme sorusu müşteriye sorulur ve onun cevabı
    // eski sözle birleşmez (2026-12-01).
    if (reply === null) queued.current = step === 'payment' ? null : { text, waiting: step };
  }

  // Cümlenin bu adıma ait kısmı: cevap bulunursa adım işlenir, kalan söz sonraki adımlara geçer (queued) ve onay metni
  // döner; bulunamazsa null. direct: müşteri bu adımın sorusuna cevap veriyor — sıra sözü geçerli, soru cümlesi seçim
  // sayılmaz ("aras kargo ne zaman gelir").
  async function answerStep(text: string, direct: boolean): Promise<string | null> {
    const loose = !direct || !looksLikeQuestion(text);
    // Doğrudan cevapta daha önce saklanan söz (ör. telefon adımında söylenen "kapıda nakit") korunur.
    const carry = direct ? (queued.current?.text ?? null) : null;
    const pass = (rest: string | null) => {
      const next = [carry, rest].filter((part): part is string => part !== null && part !== '').join(' ');
      queued.current = next === '' ? null : { text: next, waiting: step };
    };

    switch (step) {
      case 'address': {
        const list = addressChoices ?? addresses ?? [];
        const labels = list.map((item) => [item.title, item.detail]);
        // B1: "1 adres", "bir numara" (sadece bu adımda).
        const ordinal = addressOrdinalIn(text);
        const byOrdinal = ordinal === null ? null : ordinal === -1 ? list.length - 1 : ordinal < list.length ? ordinal : null;
        const index = byOrdinal ?? matchChoice(text, labels) ?? (loose ? matchChoiceLoose(text, labels) : null);
        if (index === null) {
          // B2: başlık / ilçe / il sözü birden çok adrese eşit uyuyor → yalnız uyanlar sorulur (soru cümlesi değilse).
          const tied = loose ? topChoices(text, labels) : [];
          if (tied.length < 2) return null;
          const matched = tied.map((i) => list[i]);
          pass(restAfter(text, matched.flatMap((item) => [item.title, item.detail])));
          setAddressChoices(matched);
          return '';
        }
        const chosen = list[index];
        pass(restAfter(text, [chosen.title, chosen.detail, ...(byOrdinal !== null ? ADDRESS_ORDINAL_FILLER : [])]));
        await chooseAddress(chosen);
        return `„${chosen.title}” adresi seçildi.`;
      }
      case 'phone': {
        if (phoneForm) return null;
        const answer = phoneAnswer(text);
        if (answer === null) return null;
        pass(restAfter(text, [...PHONE_WORDS, 'baska', 'farkli', 'yeni', 'diger', 'degistir']));
        if (answer) {
          answerPhone(true);
          return 'Tamam, bu numara kullanılacak.';
        }
        return otherPhone().reply;
      }
      case 'shipping': {
        const choices = options?.choices ?? [];
        const labels = choices.map((choice) => [choice.label, choice.detail ?? '']);
        const index = (direct ? matchChoice(text, labels) : null) ?? (loose ? matchChoiceLoose(text, labels) : null);
        if (index === null) return null;
        const choice = choices[index];
        pass(restAfter(text, [choice.label, 'kargo']));
        await chooseShipping(choice);
        return `${choice.label} seçildi.`;
      }
      case 'payment': {
        if (pendingPayment?.options) {
          const labels = pendingPayment.options.map((option) => [option.label]);
          const optionIndex = (direct ? matchChoice(text, labels) : null) ?? (loose ? matchChoiceLoose(text, labels) : null);
          if (optionIndex === null) return null;
          const chosenPayment = pendingPayment;
          const option = chosenPayment.options![optionIndex];
          pass(null);
          await choosePayment(chosenPayment, option);
          return `${chosenPayment.label} · ${option.label} seçildi.`;
        }
        const choices = options?.choices ?? [];
        // 2026-12-01 (demo: ödeme adımı atlanıyordu): yöntem ancak cümlede TEK bir yöntem açıkça geçiyorsa seçilir. İçinde
        // birden çok yöntem geçen cümle ("havale ya da kapıda ödeme", botun okuduğu yöntem listesinin yankısı) seçim
        // sayılmaz — eskiden en çok kelimesi tutan yöntem seçiliyor, liste hiç gösterilmiyordu. Saklı sözde (önceki
        // adımlardan gelen) yöntem adı yoksa da seçilmez.
        const named = namedPayments(text, choices);
        if (named === null || (!direct && named.length === 0)) return null;
        const labels = choices.map((choice) => [choice.label, choice.detail ?? '', ...(choice.options ?? []).map((o) => o.label)]);
        // Eşitlikte (ör. "kredi kartı": "Kredi kartı" yöntemi ve kapıda ödemenin "Kredi kartı (kapıda)" seçeneği) yöntemin
        // kendi adı belirler.
        const own = choices.map((choice) => [choice.label, choice.detail ?? '']);
        const index =
          named.length === 1
            ? choices.indexOf(named[0])
            : ((direct ? matchChoice(text, labels) : null) ??
              (loose ? matchChoiceLoose(text, labels) : null) ??
              (direct ? matchChoice(text, own) : null) ??
              (loose ? matchChoiceLoose(text, own) : null));
        if (index === null) return null;
        const choice = choices[index];
        // "kapıda nakit": yöntem ve alt seçenek birlikte (yöntemin kendi adındaki sözler alt seçeneği belirlemez).
        const option = optionIn(text, choice);
        pass(null);
        await choosePayment(choice, option);
        return option ? `${choice.label} · ${option.label} seçildi.` : `${choice.label} seçildi.`;
      }
      default:
        return null;
    }
  }

  // Cümlede adı açıkça geçen ödeme yöntemleri (yöntemi ayırt eden kendi ad sözleriyle). İki yöntem geçiyorsa ama
  // birinin alt seçeneği diğerinin adını da kapsıyorsa ("kapıda kredi kartı" → Kapıda ödeme · Kredi kartı (kapıda)) o
  // yöntem. null: birden çok yöntem geçiyor (belirsiz) — seçilmez.
  function namedPayments(text: string, choices: Choice[]): Choice[] | null {
    const spoken = wordsOf(text);
    const said = (words: string[]) => words.filter((word) => spoken.some((item) => sameWord(item, word)));
    const own = (choice: Choice) =>
      wordsOf(choice.label).filter(
        (word) =>
          word.length >= 3 &&
          !GENERIC_PAYMENT_WORDS.has(word) &&
          !choices.some((other) => other !== choice && wordsOf(other.label).some((otherWord) => sameWord(otherWord, word))),
      );
    const named = choices.filter((choice) => said(own(choice)).length > 0);
    if (named.length <= 1) return named;

    const covering = named.filter((choice) =>
      named.every(
        (other) =>
          other === choice ||
          (choice.options ?? []).some((option) => said(own(other)).every((word) => wordsOf(option.label).some((label) => sameWord(label, word)))),
      ),
    );
    return covering.length === 1 ? covering : null;
  }

  function optionIn(text: string, choice: Choice): ChoiceOption | null {
    if (!choice.options) return null;
    const own = wordsOf(choice.label);
    const spoken = wordsOf(text).filter((word) => !own.some((label) => sameWord(word, label)));
    const scored = choice.options.map((option) => ({
      option,
      score: spoken.filter((word) => wordsOf(option.label).some((label) => !own.includes(label) && sameWord(word, label))).length,
    }));
    const best = Math.max(0, ...scored.map((item) => item.score));
    const top = scored.filter((item) => item.score === best);
    return best > 0 && top.length === 1 ? top[0].option : null;
  }

  function hasPaymentHint(text: string): boolean {
    return wordsOf(text).some((word) => PAYMENT_HINTS.some((hint) => word.startsWith(hint)));
  }

  // Sonraki adımların sözü: ödeme yöntemi, kargo.
  function hasLaterHint(text: string): boolean {
    return hasPaymentHint(text) || wordsOf(text).some((word) => word.startsWith('kargo'));
  }

  // "Siparişte sonu 47 olan numaran kullanılsın mı?" (numaranın tamamı okunmaz).
  function phoneQuestion(): string {
    const digits = (address?.phone ?? '').replace(/\D/g, '');
    return bound
      ? `Siparişte sonu ${digits.slice(-2)} olan numaran kullanılsın mı?`
      : `Ödeme sayfasında sonu ${digits.slice(-2)} olan numaranı mı kullanacaksın?`;
  }

  // Adımın kısa tarifi (sesli mod okur). Telefon numarası, ad soyad ve açık adres okunmaz. İleri sarma sürerken null.
  function describeStep(): string | null {
    const text = describeCurrent();
    return text === null ? null : [...notes, text].join(' ');
  }

  function describeCurrent(): string | null {
    if (pendingStep.current !== null && pendingStep.current !== step) return null;
    if (queued.current !== null && queued.current.waiting !== step && step !== 'finish') return null;
    if (confirmCancel) return `${CANCEL_QUESTION} Evet ya da hayır.`;
    if (!loggedIn) return 'Siparişi tamamlamak için giriş yapmalısın. "Giriş yap" ya da "üye ol" diyebilirsin.';

    switch (step) {
      case 'summary': {
        if (summary === undefined) return null;
        if (summary === null) return 'Sepet şu an okunamadı.';
        if (summary.locked) return 'Ödeme sayfasında yarım kalmış bir işlemin var.';
        if (summary.lines.length === 0) return 'Sepetin boş.';
        const total = summary.rows.find((row) => row.kind === 'total')?.amount ?? null;
        const count = summary.lines.reduce((sum, line) => sum + line.quantity, 0);
        return `Sepetinde ${count} ürün var${total !== null ? `, genel toplam ${formatPrice(total)}` : ''}. Devam edelim mi?`;
      }
      case 'address': {
        if (addressForm !== null) return 'Adres formunu güvenliğin için elle doldur.';
        if (addresses === undefined) return null;
        if (addresses === null || addresses.length === 0) return 'Kayıtlı adresin yok. "Yeni adres ekle" diyebilirsin.';
        if (addressConfirm) return `${addressConfirmQuestion(addressConfirm)} Evet ya da başka adres.`;
        if (addressChoices) return addressQuestion(addressChoices);
        if (siteFallback !== null) return `${siteFallbackText(siteFallback, orderUrl !== null)} "Ödeme sayfasına geç" diyebilirsin.`;
        return `Siparişin hangi adrese gelsin? ${addresses.map((item, i) => `${i + 1}) ${item.title}${item.detail ? `, ${item.detail}` : ''}.`).join(' ')}`;
      }
      case 'phone':
        if (phoneForm) return 'Yeni numaranı güvenliğin için aşağıdaki alana elle yaz.';
        if (phoneDraftAsked) return `${PHONE_CONFIRM} Evet ya da hayır.`;
        return `${phoneQuestion()} "Evet" ya da "başka numara" diyebilirsin.`;
      case 'shipping':
      case 'payment': {
        if (options === undefined) return null;
        if (step === 'payment' && pendingPayment?.options) {
          return `${pendingPayment.label}: ${pendingPayment.options.map((option) => option.label).join(' mi, ')} mi?`;
        }
        const choices = options?.choices ?? [];
        if (choices.length === 0) return `${options?.message ?? 'Bu adım ödeme sayfasında seçilecek.'} "Devam" diyebilirsin.`;
        // Tek kargo kendiliğinden seçiliyor.
        if (step === 'shipping' && choices.length === 1 && notice === null) return null;
        const title = step === 'shipping' ? 'Kargo seçenekleri' : 'Ödeme yöntemleri';
        return `${title}: ${choices.map((choice, i) => `${i + 1}) ${choice.label}${choice.detail ? `, ${choice.detail}` : ''}.`).join(' ')}`;
      }
      case 'finish': {
        if (bound && orderSummary === undefined) return null;
        if (inChatBase && agreements === undefined) return null;
        const parts = [
          address ? `adres ${address.title}` : null,
          shipping ? `kargo ${shipping.label}` : null,
          payment ? `ödeme ${payment.label}${paymentOption ? ` ${paymentOption.label}` : ''}` : null,
        ].filter(Boolean);
        const total = orderSummary?.rows.find((row) => row.kind === 'total')?.amount ?? null;
        const summaryText = `Özet: ${parts.join(', ')}.${total !== null ? ` Genel toplam ${formatPrice(total)}.` : ''}`;
        if (inChatBase && agreements) {
          return `${summaryText} Siparişi burada onaylamak için sözleşmeleri okuyup kutuyu işaretle ve "Siparişi onayla"ya elle bas; ödeme sayfasında tamamlamak istersen "ödeme sayfasına geç" de.`;
        }
        return `${summaryText} "Siparişi tamamla" dersen ödeme sayfasına geçiyoruz.`;
      }
    }
    return null;
  }

  const toFinish = (
    <button type="button" className="tc-flow-button" onClick={() => go('finish')}>
      Devam et
    </button>
  );

  switch (step) {
    case 'summary': {
      if (summary === undefined) return <div className="tc-flow-note">Sepet özeti yükleniyor…</div>;
      if (summary === null) {
        return card(
          <>
            <div className="tc-flow-error">Sepet şu an okunamadı.</div>
            {cartUrl && (
              <div className="tc-flow-actions">
                <a className="tc-cart-link" href={cartUrl}>Sepete git</a>
              </div>
            )}
          </>,
        );
      }
      if (summary.locked) {
        return card(
          <>
            <div className="tc-flow-note">Ödeme sayfasında yarım kalmış bir işlemin var.</div>
            {orderUrl && (
              <div className="tc-flow-actions">
                <a className="tc-cart-link" href={orderUrl}>Ödeme sayfasına git</a>
              </div>
            )}
          </>,
        );
      }
      if (summary.lines.length === 0) {
        return card(<div className="tc-flow-note">Sepetin boş. Önce sepetine ürün ekleyebilirsin.</div>);
      }

      const editable = cart !== null && contents && contents.lines.length > 0;
      // Satır adı ve varyant özetin satırından (aynı sepet, aynı sıra): kartta görünen metin değişmesin.
      const rows = editable
        ? contents.lines.map((line, index) =>
            summary.lines.length === contents.lines.length ? { ...line, title: summary.lines[index].title, variantName: summary.lines[index].variantName } : line,
          )
        : [];
      return card(
        <>
          {editable ? (
            <ul className="tc-cart-lines" aria-label="Sepetindeki ürünler">
              {rows.map((line) => (
                <CartLineRow
                  key={`${line.productId}:${line.variantId ?? ''}:${line.role}`}
                  line={line}
                  busy={busy}
                  readonly={contents.locked === true}
                  onQuantity={(quantity) => void changeLine(() => cart.setQuantity(line.productId, line.variantId, quantity))}
                  onRemove={() => void changeLine(() => cart.removeLine(line.productId, line.variantId))}
                />
              ))}
            </ul>
          ) : (
            <ul className="tc-summary-lines" aria-label="Sepetindeki ürünler">
              {summary.lines.map((line, index) => (
                <li key={index}>
                  <span>
                    {line.title}
                    {line.variantName ? ` · ${line.variantName}` : ''} × {line.quantity}
                  </span>
                  {line.lineTotal !== null && <span>{formatPrice(line.lineTotal)}</span>}
                </li>
              ))}
            </ul>
          )}
          <SummaryRows rows={summary.rows} label="Sepet özeti" />

          {summary.couponCode ? (
            <div className="tc-flow-actions">
              <span className="tc-flow-note">İndirim kodu: {summary.couponCode}</span>
              <button type="button" className="tc-link-button" onClick={() => void applyCoupon('')} disabled={busy}>
                Kaldır
              </button>
            </div>
          ) : (
            summary.couponAvailable && (
              <form className="tc-coupon" onSubmit={handleCoupon} onKeyDown={stopKeys} onKeyUp={stopKeys} noValidate>
                <input ref={couponRef} className="tc-field-input" placeholder="İndirim kodu (isteğe bağlı)" aria-label="İndirim kodu" maxLength={40} />
                <button type="submit" className="tc-flow-button tc-flow-button-secondary" disabled={busy}>
                  Uygula
                </button>
              </form>
            )
          )}
          {noticeView}
          {cartUrl && (
            <div className="tc-flow-hint">
              Hediye paketi ve puan kullanımı için:{' '}
              <a className="tc-cart-link" href={cartUrl}>
                Sepet sayfası
              </a>
            </div>
          )}
          {summary.minimumOrder !== null && (
            <div className="tc-flow-error">Bu mağazada en az {formatPrice(summary.minimumOrder)} tutarında sipariş verilebiliyor.</div>
          )}
          <div className="tc-flow-actions">
            <button type="button" className="tc-flow-button" onClick={() => go('address')} disabled={busy || summary.minimumOrder !== null}>
              Devam et
            </button>
          </div>
        </>,
      );
    }

    case 'address': {
      if (addressForm !== null) {
        // Formun kendi "Vazgeç"i adres listesine döner (kartın Vazgeç'i form açıkken yok).
        return (
          <AddressFormCard
            key={addressForm.mode === 'edit' ? `edit-${addressForm.id}` : 'new'}
            checkout={checkout}
            editId={addressForm.mode === 'edit' ? addressForm.id : undefined}
            onSaved={(id) => void (addressForm.mode === 'edit' ? addressEdited() : addressSaved(id))}
            onCancel={() => setAddressForm(null)}
          />
        );
      }
      if (addresses === undefined) return <div className="tc-flow-note">Adreslerin yükleniyor…</div>;
      const manageUrl = checkout.newAddressUrl();
      const addButton = capabilities.addAddress && (
        <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={() => setAddressForm({ mode: 'new' })} disabled={busy}>
          Yeni adres ekle
        </button>
      );

      if (addresses === null || addresses.length === 0) {
        return card(
          <>
            <div className="tc-flow-note">
              {addresses === null ? 'Kayıtlı adreslerin şu an okunamadı.' : 'Kayıtlı adresin yok.'}
            </div>
            <div className="tc-flow-actions">
              {addButton}
              {toFinish}
              {back}
            </div>
          </>,
        );
      }

      if (addressConfirm) {
        const chosen = addressConfirm;
        return card(
          <>
            <div className="tc-flow-note">{addressConfirmQuestion(chosen)}</div>
            <div className="tc-flow-actions">
              <button type="button" className="tc-flow-button" onClick={() => void chooseAddress(chosen)} disabled={busy}>
                Evet
              </button>
              <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={() => setAddressConfirm(null)} disabled={busy}>
                Başka adres
              </button>
            </div>
          </>,
        );
      }
      return card(
        <>
          <div className="tc-flow-note">
            {addressChoices
              ? addressQuestion(addressChoices)
              : capabilities.setAddress
                ? 'Siparişin hangi adrese gelsin?'
                : 'Ödeme sayfasında hangi kayıtlı adresi seçeceksin? Seçtiğini son adımda hatırlatırım (adres buradan mağazaya gönderilmez).'}
          </div>
          <div className="tc-choice-list" role="list">
            {(addressChoices ?? addresses).map((item) => (
              <div key={item.id} role="listitem" className="tc-choice-row">
                <button type="button" className="tc-choice" onClick={() => void chooseAddress(item)} disabled={busy}>
                  <span>{item.title}</span>
                  {item.detail && <span className="tc-choice-detail">{item.detail}</span>}
                  {item.name && <span className="tc-choice-detail">{item.name}</span>}
                  {item.line && <span className="tc-choice-detail">{item.line}</span>}
                </button>
                {capabilities.editAddress && (
                  <button
                    type="button"
                    className="tc-link-button tc-choice-edit"
                    onClick={() => setAddressForm({ mode: 'edit', id: item.id })}
                    disabled={busy}
                    title={`„${item.title}” adresini düzenle`}
                  >
                    Düzenle
                  </button>
                )}
              </div>
            ))}
          </div>
          {siteFallback !== null && (
            <div className="tc-flow-error" role="alert">
              {siteFallbackText(siteFallback, orderUrl !== null)}
            </div>
          )}
          {noticeView}
          <div className="tc-flow-actions">
            {siteFallback !== null && orderUrl && (
              <button type="button" className="tc-flow-button" onClick={complete} disabled={busy}>
                Ödeme sayfasında devam et
              </button>
            )}
            {addressChoices && (
              <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={() => setAddressChoices(null)} disabled={busy}>
                Başka adres
              </button>
            )}
            {addButton}
            {manageUrl && (
              <a className="tc-cart-link" href={manageUrl}>
                Adreslerim
              </a>
            )}
            {back}
          </div>
        </>,
      );
    }

    case 'phone': {
      const masked = maskPhone(address?.phone ?? null);
      if (phoneForm && address) {
        // Numara sadece bu alanda (bileşenin hafızası) ve adres kaydında; mesaja, oturuma, bizim backend'e gitmez.
        return card(
          <form className="tc-phone-form" onSubmit={(e) => void savePhone(e)} onKeyDown={stopKeys} onKeyUp={stopKeys} noValidate>
            <label className="tc-field">
              <span className="tc-field-label">Yeni cep telefonu</span>
              <input
                ref={phoneRef}
                className="tc-field-input"
                type="tel"
                inputMode="tel"
                autoComplete="tel-national"
                placeholder="05XX XXX XX XX"
                maxLength={20}
                defaultValue={phoneDraft ?? undefined}
                aria-invalid={phoneError ? true : undefined}
                onInput={() => phoneError && setPhoneError(null)}
              />
              {phoneError && (
                <span className="tc-flow-error" role="alert">
                  {phoneError}
                </span>
              )}
            </label>
            <div className="tc-flow-hint">Numara „{address.title}” adresine kaydedilir ve siparişte kullanılır.</div>
            {noticeView}
            <div className="tc-flow-actions">
              <button type="submit" className="tc-flow-button" disabled={busy}>
                Kaydet ve devam et
              </button>
              <button
                type="button"
                className="tc-flow-button tc-flow-button-secondary"
                onClick={() => {
                  setPhoneForm(false);
                  setPhoneError(null);
                  setNotice(null);
                }}
                disabled={busy}
              >
                Geri
              </button>
            </div>
          </form>,
        );
      }
      if (phoneDraftAsked) {
        return card(
          <>
            <div className="tc-flow-note">{PHONE_CONFIRM}</div>
            <div className="tc-flow-actions">
              <button
                type="button"
                className="tc-flow-button"
                onClick={() => {
                  setPhoneDraftAsked(false);
                  setPhoneForm(true);
                  setPhoneError(null);
                }}
              >
                Evet
              </button>
              <button
                type="button"
                className="tc-flow-button tc-flow-button-secondary"
                onClick={() => {
                  setPhoneDraft(null);
                  setPhoneDraftAsked(false);
                }}
              >
                Hayır
              </button>
            </div>
          </>,
        );
      }
      return card(
        <>
          <div className="tc-flow-note">
            {bound
              ? `Siparişte ${masked} numarası kullanılsın mı?`
              : `Bu adreste kayıtlı numara: ${masked}. Ödeme sayfasında bu numarayı mı kullanacaksın?`}
          </div>
          <div className="tc-flow-actions">
            <button type="button" className="tc-flow-button" onClick={() => answerPhone(true)}>
              Evet
            </button>
            <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={() => void otherPhone()}>
              Hayır, başka numara
            </button>
            {back}
          </div>
        </>,
      );
    }

    case 'shipping':
    case 'payment': {
      if (options === undefined) return <div className="tc-flow-note">Seçenekler yükleniyor…</div>;

      // Ödeme yönteminin alt seçeneği (ör. kapıda ödeme: nakit / kart).
      if (step === 'payment' && pendingPayment?.options) {
        const chosen = pendingPayment;
        return card(
          <>
            <div className="tc-flow-note">
              {chosen.label}: {(chosen.options ?? []).some((option) => option.bank) ? 'hangi hesaba ödeyeceksin?' : 'nasıl ödeyeceksin?'}
            </div>
            <div className="tc-choice-list" role="list">
              {(chosen.options ?? []).map((option) => (
                <button
                  key={option.id}
                  type="button"
                  role="listitem"
                  className={`tc-choice${option.preselected ? ' tc-choice-selected' : ''}`}
                  onClick={() => void choosePayment(chosen, option)}
                  disabled={busy}
                >
                  <span>{option.label}</span>
                </button>
              ))}
            </div>
            {noticeView}
            <div className="tc-flow-actions">
              {backButton(() => {
                setPendingPayment(null);
                setNotice(null);
              })}
            </div>
          </>,
        );
      }

      const choices = options?.choices ?? [];
      if (choices.length === 0) {
        return card(
          <>
            <div className="tc-flow-note">
              {options?.message ?? `${step === 'shipping' ? 'Kargo seçeneği' : 'Ödeme yöntemi'} ödeme sayfasında seçilecek.`}
            </div>
            <div className="tc-flow-actions">
              {toFinish}
              {back}
            </div>
          </>,
        );
      }
      return card(
        <>
          <div className="tc-flow-note">{step === 'shipping' ? 'Kargo seçeneğini seç:' : 'Ödeme yöntemini seç:'}</div>
          {options?.message && <div className="tc-flow-hint">{options.message}</div>}
          <div className="tc-choice-list" role="list">
            {choices.map((choice) => (
              <button
                key={choice.id}
                type="button"
                role="listitem"
                className={`tc-choice${choice.preselected ? ' tc-choice-selected' : ''}`}
                onClick={() => void (step === 'shipping' ? chooseShipping(choice) : choosePayment(choice, null))}
                disabled={busy}
              >
                <span>{choice.label}</span>
                {choice.detail && <span className="tc-choice-detail">{choice.detail}</span>}
                {choice.options && <span className="tc-choice-detail">{choice.options.map((option) => option.label).join(' / ')}</span>}
                {choice.note && <span className="tc-choice-detail">{choice.note}</span>}
              </button>
            ))}
          </div>
          {noticeView}
          {back && <div className="tc-flow-actions">{back}</div>}
        </>,
      );
    }

    case 'finish': {
      const masked = maskPhone(address?.phone ?? null);
      // Sohbet içi son onay: bayrak açık, kart dışı yöntem, mağazanın özeti ve sözleşmeler okundu.
      const inChat = inChatBase && Array.isArray(agreements) && agreements.length > 0 && Boolean(orderSummary);
      return card(
        <>
          {/* Adres bağlanamadıysa "seçildi" izlenimi verilmez: ödeme sayfası için hatırlatma. */}
          {address && !bound && (
            <div className="tc-flow-note">
              Ödeme sayfasında şu adresi seç: „{address.title}”{address.detail ? ` (${address.detail})` : ''}
              {masked ? (phoneConfirmed === false ? ' ve numarayı orada değiştir.' : ` ve ${masked} numarasını seç.`) : '.'}
            </div>
          )}
          <dl className="tc-review">
            {address && bound && (
              <div className="tc-review-row">
                <dt>Teslimat adresi</dt>
                <dd>
                  {address.title}
                  {address.detail ? ` (${address.detail})` : ''}
                </dd>
              </div>
            )}
            {masked && bound && (
              <div className="tc-review-row">
                <dt>Telefon</dt>
                <dd>{phoneConfirmed === false ? 'Ödeme sayfasında değiştireceksin' : masked}</dd>
              </div>
            )}
            {shipping && (
              <div className="tc-review-row">
                <dt>Kargo</dt>
                <dd>{shipping.label}</dd>
              </div>
            )}
            {payment && (
              <div className="tc-review-row">
                <dt>Ödeme</dt>
                <dd>
                  {payment.label}
                  {paymentOption ? ` · ${paymentOption.label}` : payment.bank ? ` · ${payment.bank.bank}` : ''}
                </dd>
              </div>
            )}
          </dl>
          {payment?.note && <div className="tc-flow-note">{payment.note}</div>}
          {/* H6: mağazanın bu yöntem için açıklaması (düz metin) ve havalede seçilen hesap. Yalnız kartta. */}
          {payment?.description && (
            <div className="tc-payment-description" aria-label={`${payment.label} açıklaması`}>
              {payment.description}
            </div>
          )}
          {(paymentOption?.bank ?? payment?.bank) && <BankAccountView account={(paymentOption?.bank ?? payment?.bank)!} />}
          {inChat && summary && summary.lines.length > 0 && (
            <ul className="tc-summary-lines" aria-label="Siparişindeki ürünler">
              {summary.lines.map((line, index) => (
                <li key={index}>
                  <span>
                    {line.title}
                    {line.variantName ? ` · ${line.variantName}` : ''} × {line.quantity}
                  </span>
                  {line.lineTotal !== null && <span>{formatPrice(line.lineTotal)}</span>}
                </li>
              ))}
            </ul>
          )}
          {bound && orderSummary === undefined && <div className="tc-flow-hint">Mağazanın sipariş özeti yükleniyor…</div>}
          {bound && orderSummary && <SummaryRows rows={orderSummary.rows} label="Sipariş özeti" />}
          {inChatBase && agreements === undefined && <div className="tc-flow-hint">Sözleşmeler yükleniyor…</div>}
          {inChat && agreements ? (
            <>
              <div className="tc-agreements">
                {agreements.map((agreement) => (
                  <section key={agreement.title} className="tc-agreement" aria-label={agreement.title}>
                    <div className="tc-agreement-title">{agreement.title}</div>
                    <div className="tc-agreement-text" tabIndex={0}>
                      {agreement.text}
                    </div>
                  </section>
                ))}
              </div>
              <label className="tc-agreement-check">
                <input type="checkbox" checked={accepted} onChange={(e) => setAccepted(e.target.checked)} disabled={busy} />
                <span>{agreementNames(agreements)} okudum ve onaylıyorum.</span>
              </label>
              {noticeView}
              <div className="tc-flow-actions">
                <button type="button" className="tc-flow-button" onClick={() => void placeOrder()} disabled={!accepted || busy}>
                  Siparişi onayla (ödeme yükümlülüğü doğar)
                </button>
                {orderUrl && (
                  <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={complete} disabled={busy}>
                    Ödeme sayfasında tamamla
                  </button>
                )}
                {back}
              </div>
            </>
          ) : (
            <>
              {inChatBase && agreements === null && (
                <div className="tc-flow-hint">Sözleşmeler şu an okunamadı; siparişi ödeme sayfasında tamamlayabilirsin.</div>
              )}
              <div className="tc-flow-hint">Son onay, sözleşmeler ve ödeme mağazanın güvenli ödeme sayfasında yapılır.</div>
              <div className="tc-flow-actions">
                {orderUrl ? (
                  <button
                    type="button"
                    className="tc-flow-button"
                    // Önce akış tamamlanır (kart kapanır, tek mesaj), sonra ödeme sayfası açılır.
                    onClick={complete}
                    disabled={busy}
                  >
                    Siparişi tamamla
                  </button>
                ) : (
                  <span className="tc-flow-error">Ödeme sayfası bulunamadı; sepet sayfasından devam edebilirsin.</span>
                )}
                {back}
              </div>
            </>
          )}
        </>,
      );
    }
  }
}

// B3: "„Ev” (Kadıköy / İstanbul) adresini mi seçiyorsun?" — yalnız başlık + ilçe / il.
function addressConfirmQuestion(item: Address): string {
  return `„${item.title}”${item.detail ? ` (${item.detail})` : ''} adresini mi seçiyorsun?`;
}

// B2: "Hangi adres: „Ev” (Aladağ / Adana) mı, „Test” (Esenler / İstanbul) mu?" — yalnız başlık + ilçe / il.
function addressQuestion(choices: Address[]): string {
  const parts = choices.map((item) => {
    const label = `„${item.title}”${item.detail ? ` (${item.detail})` : ''}`;
    return `${label} ${questionParticle(item.detail || item.title)}`;
  });
  return `Hangi adres: ${parts.join(', ')}?`;
}

// "Ön Bilgilendirme Formu'nu ve Mesafeli Satış Sözleşmesi'ni" (+ "ve Aydınlatma Metni'ni").
function agreementNames(agreements: Agreement[]): string {
  const names = agreements.map((agreement) => `${agreement.title}'${accusative(agreement.title)}`);
  return names.length <= 1 ? (names[0] ?? '') : `${names.slice(0, -1).join(', ')} ve ${names[names.length - 1]}`;
}

// Belirtme hâli eki (ünlü uyumu; son harf ünlüyse kaynaştırma "n"): Form → "u", Sözleşmesi → "ni", Metni → "ni".
function accusative(word: string): string {
  const lower = word.toLocaleLowerCase('tr-TR');
  const vowels = lower.match(/[aeıioöuü]/g) ?? ['e'];
  const last = vowels[vowels.length - 1];
  const vowel = 'aı'.includes(last) ? 'ı' : 'ei'.includes(last) ? 'i' : 'ou'.includes(last) ? 'u' : 'ü';
  return /[aeıioöuü]$/.test(lower) ? `n${vowel}` : vowel;
}

function SummaryRows({ rows, label }: { rows: SummaryRow[]; label: string }) {
  return (
    <ul className="tc-summary-lines" aria-label={label}>
      {rows.map((row) => (
        <li key={`${row.kind}-${row.label}`} className={row.kind === 'total' ? 'tc-summary-total' : undefined}>
          <span>{row.label}</span>
          <span>{row.note ?? (row.amount !== null ? formatPrice(row.amount) : '')}</span>
        </li>
      ))}
    </ul>
  );
}

// H7: kartın başarısız sonu teşhis kaydına (bu denemede adaptör henüz yazmadıysa; adım "kart: …").
function cardFailure(step: string, message: string | null) {
  reportOrderFailure(`kart: ${step}`, { httpStatus: null, status: null, message });
}

// H6: havalede seçilen hesap (mağazanın bilgisi). IBAN kopyalanabilir; pano yoksa metin seçilebilir kalır.
function BankAccountView({ account }: { account: BankAccount }) {
  const [copied, setCopied] = useState(false);
  async function copy() {
    if (!account.iban) return;
    try {
      await navigator.clipboard.writeText(account.iban.replace(/\s+/g, ''));
      setCopied(true);
    } catch {
      setCopied(false);
    }
  }
  return (
    <dl className="tc-review tc-bank" aria-label="Havale hesabı">
      <div className="tc-review-row">
        <dt>Banka</dt>
        <dd>{account.bank}</dd>
      </div>
      {account.branch && (
        <div className="tc-review-row">
          <dt>Şube</dt>
          <dd>{account.branch}</dd>
        </div>
      )}
      {account.owner && (
        <div className="tc-review-row">
          <dt>Alıcı</dt>
          <dd>{account.owner}</dd>
        </div>
      )}
      {account.iban && (
        <div className="tc-review-row">
          <dt>IBAN</dt>
          <dd>
            <span className="tc-iban">{account.iban}</span>{' '}
            <button type="button" className="tc-link-button" onClick={() => void copy()}>
              {copied ? 'Kopyalandı' : "IBAN'ı kopyala"}
            </button>
          </dd>
        </div>
      )}
    </dl>
  );
}
