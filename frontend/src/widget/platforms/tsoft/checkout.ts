import type {
  Address,
  AddressField,
  AddressValues,
  BankAccount,
  CheckoutAdapter,
  CheckoutNotice,
  CheckoutSummary,
  Choice,
  ChoiceList,
  ChoiceOption,
  RegionOption,
  SaveAddressResult,
  StepResult,
  SummaryLine,
  SummaryRow,
} from '../../checkout/types';
import { formatPrice } from '../../format';
import { rememberKnownAddress } from '../../personalData';
import { endpointUrl, fieldOf, isCaptchaField, isRecord, pageLink, phoneDigits, readGlobal, statusTextOf, storeRequest, type StoreResponse } from './common';
import { noteTsoftStep, reportTsoftFailure } from './orderDiagnostics';
import { asksPageRefresh, markOrderSessionStale, orderSessionTracker } from './orderSession';
import { bankAccountOf, markSuccessShown, tsoftSuccessText, watchTsoftOrderSuccess } from './orderSuccess';
import { isTsoftOrderPage, rememberPaymentOption } from './paymentOption';
import { decodeStoreHtml, htmlToText, IN_CHAT_PAYMENTS, logOrderStepFailure, pageCheckoutToken, PLACE_FAILED, tsoftAgreements, tsoftPlaceOrder } from './placeOrder';

// T-Soft sipariş hazırlığı. Uçlar ve alanlar temanın kendi JS'inden ve Gizem'in konsol çıktılarından (K1-K3, K5;
// 2026-11-23): ödeme sayfası block/_order.js — setAddress, getCargoList, getPayment, setPayment, getSummary, saveAddress.
//   - Özet: GET cart/load; indirim kodu: POST cart/set-campaign-code/{kod} (block/cart.js).
//   - Kayıtlı adresler: GET address/get-list/member → ADDRESSES (K3).
//   - Adresi siparişe bağlama: POST order-v5/set-address/both/{ID} (teslimat = fatura; tema da böyle).
//   - Kargo: GET order-v5/get-cargo-companies/ → CARGO_COMPANY_LIST; SEÇİM ayrı bir çağrı değil: tema kargo firmasını
//     seçince o firmanın ödeme yöntemlerini ister — GET order-v5/get-payment-types/{kargoId} — ve kimliği kendi
//     LocalApi'sine ('selectedCargoCompanies') yazar; ödeme sayfası açılınca seçili kargoyu oradan okur.
//   - Ödeme yöntemi: GET order-v5/setPaymentTitleFromTab/{id}. Kimlikler (_order.js): -1 Havale/EFT (banka hesabı
//     listesi, havale indirimi), -2 kredi kartı (taksit, kayıtlı kart), -13 / -21 iyzico, -17 Stripe; -3 kodda hiç özel
//     işlenmiyor → kapıda ödeme (adı mağazanın NAME alanından gösterilir, varsayıma dayanmaz).
//   - Mağazanın sipariş özeti: GET order-v5/get-summary/ → AMOUNTS {TOTAL, CARGO_TOTAL, SERVICE_TOTAL, CART}.
//   - Yeni adres: POST address/save/ (form gövdesi; onay kutuları 1/0), cevap {status: 1, id} ya da {errors: [{key,
//     statusText}]}. Bölge listeleri GET region/get-list/{S|I|M}/…, vergi daireleri GET /Diger/tax-office.txt.
//   - Adres düzenleme (2026-11-23, _order.js → setFormAddress / saveAddress): formun değerleri GET address/get/{ID}
//     (cevabın kendisi form: title, fullname, mobile_phone, city / city_code, town / town_code, district / district_code…),
//     kayıt POST address/save/{ID} (yeni adresle aynı gövde).
//   - Ödeme alt seçenekleri (2026-11-23, _order.js → getPayment / checkout): PAYMENT_LIST[].OPTIONS [{ID, DEFAULT_VALUE…}]
//     (ör. kapıda ödemede nakit / kart). Tema seçimi kendi hafızasında tutar (SELECT_OPTION) ve sadece siparişi
//     onaylarken paymentSubId olarak gönderir; ayrı bir "seç" ucu yok. Widget'taki seçim ödeme sayfasına
//     paymentOption.ts ile taşınır (sadece kimlikler, istek yok).
// Siparişi oluşturma (order-v5/checkout): varsayılan olarak widget'ta YOK — son onay, sözleşmeler, kart bilgisi ödeme
// sayfasında. Bayrak açıksa (WIDGET_IN_CHAT_ORDER, varsayılan kapalı) sadece havale / kapıda ödemede sohbette: placeOrder.ts.

declare const MEMBER_INFO: unknown;
declare const LocalApi: unknown;

const COUPON_FAILED = 'İndirim kodu uygulanamadı.';
const COUPON_SITE = 'İndirim kodunu sepet sayfasında girebilirsin.';
const STEP_FAILED = 'Bu seçim şu an yapılamadı; ödeme sayfasında seçebilirsin.';
const CARD_NOTE = 'Kart bilgilerini güvenli ödeme sayfasında gireceksin.';
const SITE_NOTE = 'Bu ödeme yöntemi ödeme sayfasında tamamlanır.';
const ADDRESS_FAILED = 'Adres kaydedilemedi, birazdan tekrar dener misin?';

// Kartla / ödeme kuruluşuyla ödenenler (temanın kodundaki kimlikler); bilinmeyen diğerleri de ödeme sayfasında.
const CARD_PAYMENTS = ['-2', '-13', '-17', '-21'];
const CHAT_PAYMENTS = IN_CHAT_PAYMENTS;

// K1 — ödeme sayfasının adres formu ("order-address-from"). Zorunluluklar mağazanın kayıt kuralları bilinmediği için
// temkinli; mağaza başka bir alanı isterse cevabındaki errors[] alanın yanında gösterilir.
const ADDRESS_FIELDS: AddressField[] = [
  { name: 'title', label: 'Adres başlığı', kind: 'text', required: true, maxLength: 50, placeholder: 'Ev, İş…' },
  { name: 'fullname', label: 'Ad Soyad', kind: 'text', required: true, maxLength: 100 },
  {
    name: 'mobile_phone',
    label: 'Cep Telefonu',
    kind: 'tel',
    required: true,
    pattern: '^(?:90|0)?5\\d{9}$',
    patternMessage: 'Cep telefonunu 05XX XXX XX XX biçiminde yaz.',
  },
  {
    name: 'identity_number',
    label: 'T.C. Kimlik No',
    kind: 'text',
    required: true,
    hiddenWhen: 'nationality',
    pattern: '^[1-9]\\d{10}$',
    patternMessage: 'T.C. kimlik numarası 11 haneli olmalı.',
  },
  { name: 'nationality', label: 'T.C. uyruklu değilim', kind: 'checkbox', required: false },
  { name: 'city', label: 'İl', kind: 'city', required: true },
  { name: 'town', label: 'İlçe', kind: 'town', required: true },
  { name: 'district', label: 'Mahalle / Semt', kind: 'district', required: false },
  { name: 'post_code', label: 'Posta Kodu', kind: 'text', required: false, maxLength: 10 },
  { name: 'address', label: 'Adres', kind: 'textarea', required: true, maxLength: 500 },
  { name: 'is_company_active', label: 'Kurumsal fatura istiyorum', kind: 'checkbox', required: false },
  { name: 'company', label: 'Firma adı', kind: 'text', required: true, visibleWhen: 'is_company_active', maxLength: 150 },
  { name: 'tax_office', label: 'Vergi dairesi', kind: 'list', required: true, visibleWhen: 'is_company_active' },
  { name: 'tax_number', label: 'Vergi no', kind: 'text', required: true, visibleWhen: 'is_company_active', pattern: '^\\d{10,11}$', patternMessage: 'Vergi numarası 10 (T.C. no ise 11) haneli olmalı.' },
];

// Formda gönderilen alanlar (K1) — bölge kodları gizli alanlar.
const FORM_FIELDS = [
  'country_code', 'title', 'is_company_active', 'fullname', 'identity_number', 'nationality', 'mobile_phone', 'province',
  'city_code', 'city', 'town_code', 'town', 'district', 'post_code', 'address', 'company', 'tax_office', 'tax_number',
];
const CHECKBOXES = ['is_company_active', 'nationality'];

export function createTsoftCheckout(): CheckoutAdapter {
  // Seçilen kargonun ödeme yöntemleri (get-payment-types cevabı; kişisel veri yok). Sadece hafızada.
  let paymentTypes: unknown = null;
  // Seçilen kargo (H4: ödeme sayfası yeniden açılırsa seçimler temanın sırasıyla yeniden uygulanır).
  let cargoId: string | null = null;
  // H5: mağazanın son sipariş özetindeki genel toplam (başarı metninin %TOPLAM_FIYAT%'ı; sipariş öncesi tutar).
  let lastTotal: number | null = null;
  // H2: mağazanın sipariş süreci bayat mı / tazeleme (orderSession.ts).
  const session = orderSessionTracker();

  return {
    capabilities: () => ({ setAddress: true, shipping: true, payment: true, addAddress: true, editAddress: true, placeOrder: true }),

    async summary() {
      const response = await storeRequest('GET', endpointUrl('CART_LOAD', '/srv/service/cart/load'));
      track('cart/load', response, (body) => isRecord(body) && (Array.isArray(body.PRODUCTS) || body.statusCode === 'EOC0001'));
      return response === null ? null : parseSummary(response.body);
    },

    async applyCoupon(code) {
      const trimmed = code.trim();
      const response = await storeRequest(
        'POST',
        endpointUrl('CART_CAMPAIGN_SET', '/srv/service/cart/set-campaign-code/', trimmed === '' ? '' : encodeURIComponent(trimmed)),
        new FormData(),
      );
      const notice = couponNotice(response?.body, trimmed === '');
      // Sepetin tutarı değişti: mağazanın sipariş süreci bayat (orderSession.ts).
      if (notice.status === 'ok') markOrderSessionStale();
      return notice;
    },

    async addresses() {
      const response = await storeRequest('GET', endpointUrl('ADDRESS_GET_LIST_MEMBER', '/srv/service/address/get-list/member'));
      track('address/get-list', response, (body) => isRecord(body) && Array.isArray(body.ADDRESSES));
      if (response === null || !isRecord(response.body) || !Array.isArray(response.body.ADDRESSES)) return null;

      const fallbackPhone = memberPhone();
      // Cevabın kendisi (T.C. no, vergi no, ev telefonu, koordinat…) burada kalır; dışarı sadece buton bilgisi.
      return response.body.ADDRESSES.flatMap((raw, index) => parseAddress(raw, index, fallbackPhone));
    },

    async setAddress(id) {
      const bind = () => storeRequest('POST', endpointUrl('ADDRESS_SET', '/srv/service/order-v5/set-address/', `both/${encodeURIComponent(id)}`));
      const bound = (body: unknown) => isRecord(body) && (body.status === true || Number(body.status) === 1);
      const ok = (response: StoreResponse | null) => response !== null && response.httpStatus < 400 && bound(response.body);
      paymentTypes = null;
      // H2 (2026-12-15): widget bu sayfada sepeti değiştirdiyse ya da sipariş tamamlandıysa mağazanın sipariş süreci
      // bayat — temanın yaptığı gibi önce ödeme sayfası açılır (orderSession.ts), sonra bağlanır.
      if (session.stale()) await session.refresh();
      let response = await bind();
      if (!ok(response)) {
        // İkinci deneme hiç okunamazsa (ağ hatası) önceki cevabın mağaza mesajı korunur.
        if (asksPageRefresh(response)) {
          // H2: mağaza "sayfayı yenileyin" dedi — bir kez tazelenip yeniden denenir.
          await session.refresh();
          response = (await bind()) ?? response;
        } else {
          // Demo kontrolü (2026-12-01): bağlama aralıklı başarısız oluyordu. Temanın ödeme sayfası adresi bağlamadan önce
          // siparişin adres listesini okur (_order.js → getAddress: GET order-v5/get-address-list); aynı sıra uygulanıp
          // bir kez daha denenir. Bu deneme "sayfayı yenileyin" derse bir kez tazelenip yeniden denenir.
          await storeRequest('GET', endpointUrl('ADDRESS_GET_LIST', '/srv/service/order-v5/get-address-list/'));
          response = (await bind()) ?? response;
          if (!ok(response) && asksPageRefresh(response)) {
            await session.refresh();
            response = (await bind()) ?? response;
          }
        }
        if (!ok(response)) logOrderStepFailure('set-address', response);
      }
      if (ok(response)) noteTsoftStep('set-address');
      const result = stepResult(response, bound);
      // Tazelemeye rağmen mağaza yine sayfanın yenilenmesini istiyor: kart sessizce ilerlemez; mağazanın mesajı ve
      // "ödeme sayfasında devam et" seçeneği (CheckoutCard).
      return !result.ok && asksPageRefresh(response) ? { ...result, siteOnly: true } : result;
    },

    async shippingOptions() {
      const response = await storeRequest('GET', endpointUrl('ORDER_GET_CARGO_LIST', '/srv/service/order-v5/get-cargo-companies/'));
      track('get-cargo-companies', response, (body) => isRecord(body) && Array.isArray(body.CARGO_COMPANY_LIST));
      return response === null ? null : parseCargoList(response.body);
    },

    async setShipping(id) {
      const response = await storeRequest('GET', endpointUrl('ORDER_GET_PAYMENT_TYPE', '/srv/service/order-v5/get-payment-types/', encodeURIComponent(id)));
      track('get-payment-types', response, (body) => isRecord(body) && Array.isArray(body.PAYMENT_LIST));
      if (response === null || response.httpStatus >= 400 || !isRecord(response.body) || !Array.isArray(response.body.PAYMENT_LIST)) {
        return { ok: false, message: STEP_FAILED };
      }
      paymentTypes = response.body;
      cargoId = id;
      rememberCargo(id);
      return { ok: true };
    },

    async paymentMethods() {
      return paymentTypes === null ? null : parsePaymentList(paymentTypes);
    },

    async setPayment(id, optionId) {
      const response = await storeRequest('GET', endpointUrl('ORDER_SET_PAYMENT_TYPE', '/srv/service/order-v5/setPaymentTitleFromTab/', encodeURIComponent(id)));
      // Tema cevaba bakmıyor; HTTP hatası ya da açık bir status 0 başarısızlık.
      const result = stepResult(response, (body) => !(isRecord(body) && 'status' in body && Number(body.status) === 0));
      track('setPaymentTitleFromTab', response, () => result.ok);
      // Alt seçenek (ör. kapıda nakit / kart) ödeme sayfasına taşınır; seçilmediyse eski taşıma silinir. Havalede banka
      // hesabı temanın alt seçeneği değil (BANK_LIST) — taşınmaz.
      rememberPaymentOption(result.ok && optionId && id !== '-1' ? { payment: id, option: optionId } : null);
      return result;
    },

    async orderSummary() {
      const response = await storeRequest('GET', endpointUrl('ORDER_GET_SUMMARY', '/srv/service/order-v5/get-summary/'));
      track('get-summary', response, (body) => isRecord(body) && !(body.status !== undefined && Number(body.status) === 0));
      const parsed = response === null ? null : parseOrderSummary(response.body);
      lastTotal = parsed?.rows.find((row) => row.kind === 'total')?.amount ?? lastTotal;
      return parsed;
    },

    async addressSchema() {
      return { fields: ADDRESS_FIELDS };
    },

    async regions(kind, parent) {
      // Tema: U ülke, S il, I ilçe, M mahalle; üst bölge kodu adreste, filtre sorguda (common.js → tsRegion).
      const [type, parentCode, query] =
        kind === 'city'
          ? ['S', 'TR', 'U=TR&E=']
          : kind === 'town'
            ? ['I', parent.city ?? '', `U=TR&E=&S=${encodeURIComponent(parent.city ?? '')}`]
            : ['M', parent.town ?? '', `U=TR&E=&S=${encodeURIComponent(parent.city ?? '')}&I=${encodeURIComponent(parent.town ?? '')}`];
      if (parentCode === '') return null;

      const response = await storeRequest('GET', endpointUrl('REGION', '/srv/service/region/get-list/', `${type}/${encodeURIComponent(parentCode)}/0?${query}`));
      if (response === null || !isRecord(response.body) || !Array.isArray(response.body.data)) return null;

      return response.body.data.flatMap((item): RegionOption[] =>
        isRecord(item) && (typeof item.code === 'string' || typeof item.code === 'number') && typeof item.title === 'string'
          ? [{ code: String(item.code), name: item.title }]
          : [],
      );
    },

    async listOptions(field) {
      if (field !== 'tax_office') return null;
      const response = await storeRequest('GET', endpointUrl('TAX_OFFICE_LIST', '/Diger/tax-office.txt'));
      if (response === null || typeof response.body !== 'string') return null;
      const offices = response.body.split('\n').map((line) => line.trim()).filter((line) => line !== '');
      return offices.sort((a, b) => a.localeCompare(b, 'tr'));
    },

    async address(id) {
      const response = await storeRequest('GET', endpointUrl('ADDRESS_GET', '/srv/service/address/get/', encodeURIComponent(id)));
      return response === null || response.httpStatus >= 400 ? null : parseAddressValues(response.body);
    },

    async saveAddress(values, id) {
      const response = await storeRequest('POST', endpointUrl('ADDRESS_SAVE', '/srv/service/address/save/', id ? encodeURIComponent(id) : ''), addressForm(values));
      // Alan hataları (formda gösterilir) adım hatası sayılmaz; yalnız ağ / HTTP hatası.
      track('address/save', response, () => true);
      return saveResult(response);
    },

    agreements: () => tsoftAgreements(),
    // Seçilen kargonun ödeme yöntemleri (alt seçenek / banka hesabı için) hafızadan.
    // H4 (2026-12-15): sipariş anahtarı temanın sırasıyla — sayfadaki gizli alan, yoksa ödeme seçiminden ÖNCEKİ
    // açılışın (tazeleme) anahtarı; ikisi de yoksa ödeme sayfası açılır (mağaza süreci yeniden kurar, ödeme seçimi
    // sıfırlanır) ve temanın açılış sonrası sırası yeniden uygulanır: get-payment-types/{kargo} → setPaymentTitleFromTab
    // /{yöntem} → get-summary. Özet seçilen yöntemi göstermiyorsa sipariş verilmez (ödeme sayfası).
    placeOrder: async (input) => {
      if (!IN_CHAT_PAYMENTS.includes(input.paymentId)) return tsoftPlaceOrder(input, paymentTypes);
      let token = pageCheckoutToken() ?? session.token();
      if (token === null) {
        await session.refresh();
        token = session.token();
        if (token === null) {
          logOrderStepFailure('checkout CSRF', null);
          return { status: 'site', message: PLACE_FAILED, url: pageLink('ORDER') };
        }
        const reapplied = await reapplySelections(cargoId, input.paymentId);
        if ('step' in reapplied) {
          logOrderStepFailure(reapplied.step, reapplied.response);
          return { status: 'site', message: PLACE_FAILED, url: pageLink('ORDER') };
        }
        if (reapplied.types !== null) paymentTypes = reapplied.types;
      }
      const result = await tsoftPlaceOrder(input, paymentTypes, token);
      return result.status === 'ok' ? { ...result, ...orderSuccessExtras(paymentTypes, input, result.orderNumber, lastTotal) } : result;
    },
    watchOrderSuccess: (onSuccess) => watchTsoftOrderSuccess(onSuccess),

    orderUrl: () => pageLink('ORDER'),
    // K5: üyenin "Adreslerim" sayfası.
    newAddressUrl: () => '/adres',
    cartUrl: () => pageLink('CART'),
    isOrderPage: () => isTsoftOrderPage(pageLink('ORDER')),
  };
}

// address/get/{ID} cevabı (temanın adres formunu dolduran nesne) → formun değerleri. Sadece formda gönderilen alanlar ve
// bölge kodları alınır (rules, configs, koordinat… atılır); değerler sadece forma gider.
export function parseAddressValues(body: unknown): AddressValues | null {
  if (!isRecord(body) || (body.errorCode !== undefined && body.errorCode !== null && body.errorCode !== '')) return null;
  if (body.status !== undefined && Number(body.status) === 0) return null;

  const values: AddressValues = {};
  for (const name of [...FORM_FIELDS, 'district_code', 'province_code']) {
    const raw = body[name];
    if (CHECKBOXES.includes(name)) {
      values[name] = raw === true || Number(raw) === 1 ? '1' : '0';
    } else if (typeof raw === 'string' || (typeof raw === 'number' && Number.isFinite(raw))) {
      values[name] = String(raw).trim();
    }
  }
  if (!values.country_code) values.country_code = 'TR';
  // Telefon formdaki biçimde (05XX…): temanın maskesi "(5XX) XXX XX XX" ya da +90 olabilir.
  if (values.mobile_phone) {
    const national = phoneDigits(values.mobile_phone);
    if (/^5\d{9}$/.test(national)) values.mobile_phone = `0${national}`;
  }

  return Object.keys(values).some((name) => !['country_code', ...CHECKBOXES].includes(name)) ? values : null;
}

// H5: sohbetten verilen siparişin başarı metni (seçilen yöntemin SUCCESSDECLERATION'ı) ve havalede seçilen hesap. Aynı
// sipariş başarı sayfasında bir daha gösterilmesin diye işaretlenir.
function orderSuccessExtras(
  paymentTypes: unknown,
  input: { paymentId: string; optionId: string | null },
  orderNumber: string | null,
  total: number | null,
): { message: string | null; bank: BankAccount | null } {
  const list = isRecord(paymentTypes) && Array.isArray(paymentTypes.PAYMENT_LIST) ? paymentTypes.PAYMENT_LIST.filter(isRecord) : [];
  const payment = list.find((item) => text(item.ID) === input.paymentId);
  const banks = isRecord(paymentTypes) ? bankAccounts(paymentTypes.BANK_LIST) : [];
  const bank = input.paymentId === '-1' ? (banks.find((item) => item.id === input.optionId) ?? defaultBank(banks))?.account ?? null : null;
  if (orderNumber !== null) markSuccessShown(orderNumber);
  const message = payment ? tsoftSuccessText(payment.SUCCESSDECLERATION, { orderNumber, total, currency: bank?.currency ?? null }) : null;
  return { message, bank };
}

// H4: ödeme sayfası yeniden açıldıktan sonra temanın sırası (_order.js → getPayment(kargo) → setPayment → getSummary).
// Tema bu isteklerin cevabına bakmaz (hata konsola); widget de ara adım hatasında durmaz (teşhis kaydına girer, karar
// mağazanın checkout cevabında). Durduran tek durum: özet okunuyor ve BAŞKA bir ödeme yöntemi gösteriyor.
async function reapplySelections(
  cargoId: string | null,
  paymentId: string,
): Promise<{ types: unknown } | { step: string; response: StoreResponse | null }> {
  let types: unknown = null;
  if (cargoId !== null) {
    const response = await storeRequest('GET', endpointUrl('ORDER_GET_PAYMENT_TYPE', '/srv/service/order-v5/get-payment-types/', encodeURIComponent(cargoId)));
    const ok = response !== null && response.httpStatus < 400 && isRecord(response.body) && Array.isArray(response.body.PAYMENT_LIST);
    track('get-payment-types', response, () => ok);
    if (ok) types = response.body;
  }
  const set = await storeRequest('GET', endpointUrl('ORDER_SET_PAYMENT_TYPE', '/srv/service/order-v5/setPaymentTitleFromTab/', encodeURIComponent(paymentId)));
  track('setPaymentTitleFromTab', set, (body) => !(isRecord(body) && 'status' in body && Number(body.status) === 0));
  const summary = await storeRequest('GET', endpointUrl('ORDER_GET_SUMMARY', '/srv/service/order-v5/get-summary/'));
  const selected = summary !== null && isRecord(summary.body) && isRecord(summary.body.PAYMENT) ? text(summary.body.PAYMENT.ID) : null;
  if (selected !== null && selected !== paymentId) return { step: 'ödeme seçimi', response: summary };
  track('get-summary', summary, (body) => isRecord(body));
  return { types };
}

// Sipariş adımının teşhis kaydı (orderDiagnostics): başarılıysa "önceki adım" olarak not edilir, değilse konsola (sayfa
// başına bir kez) tek satır.
function track(step: string, response: StoreResponse | null, ok: (body: unknown) => boolean): void {
  if (response !== null && response.httpStatus < 400 && ok(response.body)) noteTsoftStep(step);
  else reportTsoftFailure(step, response);
}

function stepResult(response: Awaited<ReturnType<typeof storeRequest>>, ok: (body: unknown) => boolean): StepResult {
  if (response === null || response.httpStatus >= 400 || !ok(response.body)) {
    return { ok: false, message: statusTextOf(response?.body) ?? STEP_FAILED };
  }
  return { ok: true };
}

// Ödeme sayfası açılınca seçili kargo temanın LocalApi'sinden okunur (_order.js → getCargoList). Değer sadece kargo
// kimliği (kişisel veri değil); tema yoksa yazılmaz.
function rememberCargo(id: string): void {
  readGlobal(() => {
    const api = typeof LocalApi === 'undefined' ? undefined : LocalApi;
    if (isRecord(api) && typeof api.set === 'function') api.set('selectedCargoCompanies', id);
    return undefined;
  });
}

// _order.js → getCargoList: CARGO_COMPANY_LIST [{ID, RAWISDEFAULT, TOTAL, RAWTOTAL, …}], SELECTED_COMPANY, MESSAGES.
// Firma adının alanı şablonda (JS'te değil): bilinen adlar sırayla denenir.
export function parseCargoList(body: unknown): ChoiceList | null {
  if (!isRecord(body) || !Array.isArray(body.CARGO_COMPANY_LIST)) return null;

  const selectedId = isRecord(body.SELECTED_COMPANY) ? text(body.SELECTED_COMPANY.ID) : null;
  const choices = body.CARGO_COMPANY_LIST.flatMap((company, index): Choice[] => {
    if (!isRecord(company)) return [];
    const id = text(company.ID);
    if (id === null) return [];

    const label = text(company.TITLE ?? company.NAME ?? company.COMPANY_NAME ?? company.CARGO_NAME ?? company.COMPANY) ?? `Kargo ${index + 1}`;
    const raw = money(company.RAWTOTAL);
    const detail = raw === 0 ? 'Ücretsiz' : raw !== null ? formatPrice(raw) : typeof company.TOTAL === 'string' && company.TOTAL.trim() !== '' ? `${company.TOTAL.trim()} TL` : null;
    return [{ id, label, detail, preselected: company.RAWISDEFAULT === true || company.RAWISDEFAULT === 1 || id === selectedId }];
  });

  const messages = Array.isArray(body.MESSAGES) ? body.MESSAGES.filter((m): m is string => typeof m === 'string' && m.trim() !== '') : [];
  return { choices, message: messages.length > 0 ? messages.map((m) => m.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim()).join(' ') : null };
}

// _order.js → getPayment: PAYMENT_LIST [{ID, NAME, PAYMENTTYPE, SERVICEAMOUNTRAW, STATUS, …}], SELECTED_PAYMENT_TYPE {id},
// BANK_LIST [{ID, NAME, BRANCH, ACCOUNT_OWNER, ACCOUNT_NUMBER, IBAN, CURRENCY, SELECTED}].
// 2026-12-15 (H4, Gizem): mağazanın kapalı bildirdiği yöntem (STATUS false — ör. iyzico "Geçersiz imza") sunulmaz.
// Havalede (-1) banka hesabı temanın kuralıyla: SELECTED == '1' olan ya da tek hesap kendiliğinden seçilir (bank);
// birden çok hesap ve seçili yoksa müşteri seçer (options; seçim siparişte paymentSubId olarak gider).
export function parsePaymentList(body: unknown): ChoiceList | null {
  if (!isRecord(body) || !Array.isArray(body.PAYMENT_LIST)) return null;

  const selectedId = isRecord(body.SELECTED_PAYMENT_TYPE) ? text(body.SELECTED_PAYMENT_TYPE.id) : null;
  const banks = bankAccounts(body.BANK_LIST);
  const choices = body.PAYMENT_LIST.flatMap((payment, index): Choice[] => {
    if (!isRecord(payment)) return [];
    const id = text(payment.ID);
    if (id === null) return [];
    // D1 (2026-12-15, Gizem): kart ödeme sayfasındaki türlerin aynısını gösterir — STATUS false (ör. iyzico "Geçersiz
    // imza") da; tema da gösterir, hatayı kendi sayfasında verir. Sohbette onaylanamayan tür seçilince son adımda
    // [Siparişi tamamla] ödeme sayfasına gönderir (Korunacak davranışlar).

    const label = text(payment.NAME ?? payment.TITLE) ?? `Ödeme yöntemi ${index + 1}`;
    // SERVICEAMOUNTRAW: eksi → indirim (havale), artı → hizmet bedeli (kapıda ödeme).
    const fee = money(payment.SERVICEAMOUNTRAW);
    const detail = fee !== null && fee < 0 ? `${formatPrice(-fee)} indirim` : fee !== null && fee > 0 ? `+${formatPrice(fee)} hizmet bedeli` : null;
    const note = CHAT_PAYMENTS.includes(id) ? undefined : CARD_PAYMENTS.includes(id) || /iyzico|stripe|paytr|kart|card/i.test(String(payment.PAYMENTTYPE ?? '')) ? CARD_NOTE : SITE_NOTE;
    const options = paymentOptions(payment.OPTIONS) ?? (id === '-1' ? bankOptions(banks) : null);
    const bank = id === '-1' && !options ? defaultBank(banks) : null;
    // H6: mağazanın açıklaması yalnız sohbette onaylanabilen yöntemlerde (kart / ödeme kuruluşu açıklamaları betik).
    const description = CHAT_PAYMENTS.includes(id) ? paymentDescription(payment.DECLERATION) : null;

    return [
      {
        id,
        label,
        detail,
        ...(note ? { note } : {}),
        preselected: id === selectedId,
        ...(options ? { options } : {}),
        ...(bank ? { bank: bank.account } : {}),
        ...(description ? { description } : {}),
        ...(CHAT_PAYMENTS.includes(id) ? { inChatOrder: true } : {}),
      },
    ];
  });

  return { choices, message: null };
}

// H6: DECLERATION (HTML; havalede tutar / adımlar / not, kapıda ödemede hizmet bedeli) → düz metin; betik / stil
// atılır, en çok 1200 karakter. Müşterinin adını taşıyabilir: yalnız kartta gösterilir (types.ts → Choice.description).
export function paymentDescription(raw: unknown): string | null {
  if (typeof raw !== 'string' || raw.trim() === '') return null;
  // D2: mağaza metni kaçışlı saklanabiliyor (decodeStoreHtml).
  const plain = htmlToText(decodeStoreHtml(raw));
  if (plain === '') return null;
  return plain.length > 1200 ? `${plain.slice(0, 1199).trimEnd()}…` : plain;
}

type BankEntry = { id: string; selected: boolean; account: BankAccount };

// Mağazanın banka hesapları (mağazanın bilgisi; müşteri verisi yok).
export function bankAccounts(raw: unknown): BankEntry[] {
  if (!Array.isArray(raw)) return [];
  return raw.flatMap((item): BankEntry[] => {
    if (!isRecord(item)) return [];
    const id = text(item.ID);
    if (id === null) return [];
    return [{ id, selected: String(item.SELECTED ?? '') === '1', account: bankAccountOf(item) }];
  });
}

// Temanın kuralı (_order.js → getPayment): SELECTED == '1' olan, yoksa tek hesap.
function defaultBank(banks: BankEntry[]): BankEntry | null {
  return banks.find((bank) => bank.selected) ?? (banks.length === 1 ? banks[0] : null);
}

// Müşteri seçer: birden çok hesap ve mağazanın seçili hesabı yok.
function bankOptions(banks: BankEntry[]): ChoiceOption[] | null {
  if (banks.length < 2 || defaultBank(banks) !== null) return null;
  return banks.map((bank) => ({ id: bank.id, label: bankLabel(bank.account), bank: bank.account }));
}

function bankLabel(account: BankAccount): string {
  const tail = account.iban ? account.iban.replace(/\s+/g, '').slice(-4) : account.accountNumber ? account.accountNumber.slice(-4) : null;
  return [account.bank, account.branch, tail ? `…${tail}` : null].filter(Boolean).join(' · ');
}

// _order.js → getPayment: OPTIONS [{ID, DEFAULT_VALUE, …}]; varsayılan DEFAULT_VALUE == '1'. Seçeneğin adı şablonda
// gösteriliyor (JS'te okunmuyor) — bilinen adlar sırayla denenir. Tek seçenek sorulmaz (tema onu kendisi seçer).
function paymentOptions(raw: unknown): ChoiceOption[] | null {
  if (!Array.isArray(raw)) return null;

  const options = raw.flatMap((option, index): ChoiceOption[] => {
    if (!isRecord(option)) return [];
    const id = text(option.ID);
    if (id === null) return [];
    const label = text(option.NAME ?? option.TITLE ?? option.VALUE ?? option.LABEL ?? option.TEXT ?? option.DESCRIPTION) ?? `Seçenek ${index + 1}`;
    return [{ id, label, preselected: String(option.DEFAULT_VALUE ?? '') === '1' }];
  });

  return options.length >= 2 ? options : null;
}

// _order.js → getSummary: AMOUNTS.TOTAL (genel toplam), CARGO_TOTAL, SERVICE_TOTAL (ödeme yöntemi farkı),
// CART.TOTAL_DISCOUNT_PRICE (indirim), COUPON.code. CUSTOMER (e-posta) okunmaz.
export function parseOrderSummary(body: unknown): CheckoutSummary | null {
  if (!isRecord(body) || !isRecord(body.AMOUNTS)) return null;

  const amounts = body.AMOUNTS;
  const cart = isRecord(amounts.CART) ? amounts.CART : {};
  const code = isRecord(body.COUPON) && typeof body.COUPON.code === 'string' && body.COUPON.code.trim() !== '' ? body.COUPON.code.trim() : null;
  const rows: SummaryRow[] = [];

  const discount = money(cart.TOTAL_DISCOUNT_PRICE);
  if (discount !== null && discount > 0) rows.push({ kind: 'discount', label: code ? `İndirim (${code} dahil)` : 'İndirim', amount: -discount });

  const cargo = money(amounts.CARGO_TOTAL);
  if (cargo !== null) rows.push(cargo === 0 ? { kind: 'shipping', label: 'Kargo', amount: 0, note: 'Ücretsiz' } : { kind: 'shipping', label: 'Kargo', amount: cargo });

  const service = money(amounts.SERVICE_TOTAL);
  if (service !== null && service !== 0) rows.push({ kind: 'payment', label: service < 0 ? 'Ödeme yöntemi indirimi' : 'Ödeme yöntemi hizmet bedeli', amount: service });

  const total = money(amounts.TOTAL);
  if (total !== null) rows.push({ kind: 'total', label: 'Genel toplam', amount: total });

  if (rows.length === 0) return null;
  return { lines: [], rows, couponCode: code, couponAvailable: false, minimumOrder: null, locked: false };
}

// Ödeme sayfasının adres formuyla aynı gövde (K1 + _order.js → saveAddress): onay kutuları 1/0, telefon temanın
// maskesindeki biçimde, ülke TR. Değerler sadece bu istekle mağazaya gider.
export function addressForm(values: AddressValues): FormData {
  const form = new FormData();
  const v = (name: string) => (values[name] ?? '').trim();

  for (const name of FORM_FIELDS) {
    if (CHECKBOXES.includes(name)) {
      form.set(name, v(name) === '1' ? '1' : '0');
    } else if (name === 'country_code') {
      form.set(name, v(name) || 'TR');
    } else if (name === 'mobile_phone') {
      form.set(name, maskedPhone(v(name)));
    } else if (name === 'identity_number' && v('nationality') === '1') {
      form.set(name, '');
    } else if (['company', 'tax_office', 'tax_number'].includes(name) && v('is_company_active') !== '1') {
      form.set(name, '');
    } else {
      form.set(name, v(name));
    }
  }

  return form;
}

// Temanın bayrak eklentisinin Türkiye kalıbı "(___) ___ __ __".
function maskedPhone(value: string): string {
  const digits = phoneDigits(value);
  return /^\d{10}$/.test(digits) ? `(${digits.slice(0, 3)}) ${digits.slice(3, 6)} ${digits.slice(6, 8)} ${digits.slice(8)}` : value;
}

export function saveResult(response: Awaited<ReturnType<typeof storeRequest>>): SaveAddressResult {
  const body = response?.body;
  if (response === null || !isRecord(body)) return { status: 'error', message: ADDRESS_FAILED, errors: {} };

  if (Number(body.status) === 1) return { status: 'ok', id: text(body.id) };
  // E00101: oturum düşmüş (tema giriş penceresi açıyor).
  if (body.errorCode === 'E00101') return { status: 'site', message: statusTextOf(body) ?? 'Oturumun kapanmış; tekrar giriş yapmalısın.', url: pageLink('LOGIN') };

  const errors: Record<string, string> = {};
  if (Array.isArray(body.errors)) {
    for (const error of body.errors) {
      if (isRecord(error) && typeof error.key === 'string') errors[error.key] = statusTextOf(error) ?? 'Bu alanı kontrol eder misin?';
    }
  }
  const key = fieldOf(body);
  if (key !== '' && !(key in errors)) errors[key] = statusTextOf(body) ?? 'Bu alanı kontrol eder misin?';

  return { status: 'error', message: Object.keys(errors).length > 0 ? null : (statusTextOf(body) ?? ADDRESS_FAILED), errors };
}

// cart/load alanları (Claude outputs/cart-load.json, demo mağaza): PRODUCTS[], PRICE_CART (ara toplam, ürün
// indirimleri uygulanmış), PRICE_COUPON + COUPON_CODE, PRICE_CAMPAIGN, PRICE_GIFT_PACKAGE, DISPLAY_CARGO /
// IS_CARGO_FREE / PRICE_CARGO, PRICE_GENERAL (genel toplam), EARN_POINT (kazanılacak puan), MIN_ORDER_PRICE,
// IS_DISCOUNT_COUPON_ACTIVE; statusCode EOC0001 = ödeme adımında kilitli sepet.
export function parseSummary(body: unknown): CheckoutSummary | null {
  if (!isRecord(body)) return null;

  if (body.statusCode === 'EOC0001') {
    return { lines: [], rows: [], couponCode: null, couponAvailable: false, minimumOrder: null, locked: true };
  }

  if (!Array.isArray(body.PRODUCTS)) return null;

  const lines: SummaryLine[] = body.PRODUCTS.flatMap((row) => {
    if (!isRecord(row)) return [];
    const quantity = Number(row.COUNT);
    if (!Number.isFinite(quantity) || quantity <= 0) return [];
    return [
      {
        title: typeof row.TITLE === 'string' ? row.TITLE : '',
        variantName: typeof row.VARIANT_NAME === 'string' ? row.VARIANT_NAME : '',
        quantity,
        lineTotal: money(row.PRICE_TOTAL),
      },
    ];
  });

  const code = typeof body.COUPON_CODE === 'string' && body.COUPON_CODE.trim() !== '' ? body.COUPON_CODE.trim() : null;
  const rows: SummaryRow[] = [];
  const push = (kind: SummaryRow['kind'], label: string, amount: number | null, note?: string) =>
    rows.push(note === undefined ? { kind, label, amount } : { kind, label, amount, note });

  const subtotal = money(body.PRICE_CART);
  if (subtotal !== null) push('subtotal', 'Ara toplam', subtotal);

  const coupon = money(body.PRICE_COUPON);
  if (coupon !== null && coupon > 0) push('coupon', code ? `İndirim kodu (${code})` : 'İndirim kodu', -coupon);

  const campaign = money(body.PRICE_CAMPAIGN);
  if (campaign !== null && campaign > 0) push('campaign', 'Kampanya indirimi', -campaign);

  const gift = money(body.PRICE_GIFT_PACKAGE);
  if (gift !== null && gift > 0) push('gift', 'Hediye paketi', gift);

  if (Number(body.DISPLAY_CARGO) === 1) {
    if (Number(body.IS_CARGO_FREE) === 1) push('shipping', 'Kargo', 0, 'Ücretsiz');
    else {
      const cargo = money(body.PRICE_CARGO);
      if (cargo !== null) push('shipping', 'Kargo', cargo);
    }
  }

  const total = money(body.PRICE_GENERAL);
  if (total !== null) push('total', 'Genel toplam', total);

  const points = Number(body.EARN_POINT);
  if (Number.isFinite(points) && points > 0) push('points', 'Kazanılacak puan', null, `${Math.round(points * 100) / 100} puan`);

  const minimum = money(body.MIN_ORDER_PRICE);

  return {
    lines,
    rows,
    couponCode: code,
    couponAvailable: Number(body.IS_DISCOUNT_COUPON_ACTIVE) === 1,
    minimumOrder: minimum !== null && minimum > 0 && total !== null && total < minimum ? minimum : null,
    locked: false,
  };
}

// block/cart.js: status doğruysa uygulandı; captcha istenirse sepet sayfası.
export function couponNotice(body: unknown, removing: boolean): CheckoutNotice {
  if (!isRecord(body)) return { status: 'error', message: COUPON_FAILED };
  if (isCaptchaField(fieldOf(body))) return { status: 'site', message: COUPON_SITE, url: pageLink('CART') };

  const message = statusTextOf(body);
  if (body.status === true || Number(body.status) === 1) {
    return { status: 'ok', message: message ?? (removing ? 'İndirim kodu kaldırıldı.' : 'İndirim kodu uygulandı.') };
  }
  return { status: 'error', message: message ?? COUPON_FAILED };
}

// K3 — adres listesi: ID, TITLE, TOWN, CITY, FULLNAME, ADDRESS, MOBILE_PHONE (HOME_PHONE, IDENTITY_NUMBER, TAX_NUMBER,
// COMPANY, COORDINATE_X/Y… OKUNMAZ). Teslimata kapalı adres (STATUSDELIVERY 0) listelenmez. Buton: TITLE + TOWN / CITY
// + ad soyad + kısaltılmış açık adres (Gizem, 2026-11-23). Telefon sadece maskeli onay için.
export function parseAddress(raw: unknown, index: number, fallbackPhone: string | null): Address[] {
  if (!isRecord(raw)) return [];
  if (raw.STATUSDELIVERY !== undefined && Number(raw.STATUSDELIVERY) === 0) return [];

  const id = text(raw.ID);
  if (id === null) return [];

  const title = text(raw.TITLE) ?? `Adres ${index + 1}`;
  const detail = [text(raw.TOWN), text(raw.CITY)].filter((part): part is string => part !== null).join(' / ');
  const phone = displayPhone(text(raw.MOBILE_PHONE));

  // G6: tam açık adres yalnız widget'ın belleğinde maskeleme için (butonda kısaltılmış satır).
  rememberKnownAddress(text(raw.ADDRESS));
  return [{ id, title, detail, name: text(raw.FULLNAME), line: shortAddress(raw.ADDRESS), phone: phone ?? fallbackPhone }];
}

const ADDRESS_LINE_MAX = 32;

// Açık adresin başı: müşteri adresini tanısın diye; uzunsa kelime sınırında kesilir ("Lale Sokak No 7 Daire 3 Kat…").
export function shortAddress(value: unknown): string | null {
  if (typeof value !== 'string') return null;
  const line = value.replace(/\s+/g, ' ').trim();
  if (line === '') return null;
  if (line.length <= ADDRESS_LINE_MAX) return line;

  const cut = line.slice(0, ADDRESS_LINE_MAX);
  const space = cut.lastIndexOf(' ');
  return `${(space >= 12 ? cut.slice(0, space) : cut).replace(/[\s,.;:-]+$/, '')}…`;
}

// Girişli üyenin sayfadaki telefonu (MEMBER_INFO'da alan adı belgesiz): sadece maskeli gösterim için, widget'ta kalır.
function memberPhone(): string | null {
  const info = readGlobal(() => (typeof MEMBER_INFO === 'undefined' ? undefined : MEMBER_INFO));
  if (!isRecord(info)) return null;
  const key = Object.keys(info).find((name) => /^(MOBILE_?PHONE|GSM|CEP|PHONE|TELEPHONE)$/i.test(name));
  return key ? displayPhone(text(info[key])) : null;
}

// Türkiye numarası ulusal biçimde (0 + 10 hane); başka biçim olduğu gibi (en az 7 rakam).
function displayPhone(value: string | null): string | null {
  if (value === null) return null;
  const national = phoneDigits(value);
  if (/^5\d{9}$/.test(national)) return `0${national}`;
  const digits = value.replace(/\D/g, '');
  return digits.length >= 7 ? digits : null;
}

function text(value: unknown): string | null {
  if (typeof value === 'number' && Number.isFinite(value)) return String(value);
  return typeof value === 'string' && value.trim() !== '' ? value.trim().slice(0, 80) : null;
}

function money(value: unknown): number | null {
  const number = typeof value === 'number' ? value : typeof value === 'string' && value.trim() !== '' ? Number(value) : NaN;
  return Number.isFinite(number) ? Math.round(number * 100) / 100 : null;
}
