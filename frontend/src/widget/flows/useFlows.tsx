import { useEffect, useRef, useState, type Dispatch, type ReactNode, type SetStateAction } from 'react';
import { accountAdapterFor } from '../account/adapters';
import type { CartAdapter } from '../cart/types';
import { checkoutAdapterFor } from '../checkout/adapters';
import type { OrderSuccess } from '../checkout/types';
import type { WidgetConfig } from '../config';
import { newMessageId } from '../messageId';
import type { WidgetAction, WidgetMessage } from '../types';
import { parseCommand } from '../commands';
import { LoginCard, RegisterCard, WelcomeActions } from './AccountCards';
import { markAfterReload, takeAfterReload, type AfterReload } from './afterReload';
import { CheckoutCard, type CardCommands, type CommandReply } from './CheckoutCard';
import { resumeStep } from './checkoutSteps';
import { navigation } from './navigation';
import { AddressBookCard } from './AddressBookCard';
import { greetingText, OPENING_QUESTION, welcomeText } from './texts';
import type { CheckoutStep, FlowRef } from './types';
import { fetchWelcome } from './welcomeApi';

// Sohbetten sipariş akışının sohbete bağlandığı yer (Tur A + Tur B). WidgetChat sadece bu kancayı çağırır; akışın
// mantığı flows/ altında. Akışı kod yönetir: kartlar widget'ın kendi eklediği asistan mesajlarıdır (backend'e
// gitmez); araya giren serbest mesaj her zamanki gibi backend'e/modele gider.
//
// Kişisel veri (inceleme, 2026-10-21): giriş / üyelik / doğrulama kartı açıkken sohbet kutusu kapalıdır — müşteri
// bilgisini yanlışlıkla sohbete (backend'e) yazmasın; bilgiler sadece kartın formuna.

// Açılış (2026-11-24: kısa, sıcak, "sen" diliyle — texts.ts). Üyede ad ekranda doldurulur (kayıtta ad yok).
const GUEST_GREETING = `Merhaba! ${OPENING_QUESTION}`;
const MEMBER_GREETING = `Merhaba! ${OPENING_QUESTION}`;
const ADDRESSES_TEXT = 'Kayıtlı adreslerin aşağıda; düzenleyebilir ya da yeni adres ekleyebilirsin.';
const ADDRESSES_LOGIN_TEXT = 'Adreslerini görmek için giriş yapmalısın.';
// Gün işi G6: adres işaretli mesaj backend'e gönderilmez; widget sorar.
export const ADDRESS_ASK_TEXT = 'Adres eklemek mi istiyorsun?';
const ADDRESS_ADD_LOGIN_TEXT = 'Adres eklemek için giriş yapmalısın.';
const ADDRESS_ASK_NO_TEXT = 'Tamam.';
const LOGIN_TEXT = 'Giriş bilgilerini bu mesajın altındaki forma yaz; bu sırada sohbet kutusu kapalı.';
const REGISTER_TEXT = 'Üyelik bilgilerini bu mesajın altındaki forma yaz; bu sırada sohbet kutusu kapalı.';
const GUEST_TEXT = 'Tamam! Aradığın ürünü ya da merak ettiğini yazabilirsin.';
const FORM_CLOSED_TEXT = 'Tamam, formu kapattım; sohbete devam edebilirsin.';
const CHECKOUT_TEXT = 'Siparişini birlikte hazırlayalım.';
const RESUME_TEXT = 'Siparişe devam edelim mi?';
const CANCEL_TEXT = 'Tamam, sipariş hazırlığını bıraktım; sepetin olduğu gibi duruyor.';
export const EMPTIED_TEXT = 'Sepetin boşaldı.';
const CHECKOUT_UNAVAILABLE = 'Sipariş hazırlığı bu sayfada kullanılamıyor; sepet sayfasından devam edebilirsin.';
// [Siparişi tamamla] ya da müşteri ödeme sayfasına kendisi geçti: akış tamamlandı (Gizem, 2026-11-23).
export const ORDER_PAGE_TEXT = 'Ödeme sayfasındasın; son onayı ve sözleşmeleri buradan verebilirsin.';
// Ödeme sayfasındayken sipariş kartı açılmaz (2026-11-24 demo: kart kendiliğinden açılıp kapanıyordu).
export const ON_ORDER_PAGE_TEXT = 'Zaten ödeme sayfasındasın; siparişi buradan tamamlayabilirsin.';

// Form açıkken sohbet kutusunun notu.
export const INPUT_LOCK_TEXT = 'Bilgileri yukarıdaki forma yaz';

type Deps = {
  config: WidgetConfig;
  open: boolean;
  messages: WidgetMessage[];
  setMessages: Dispatch<SetStateAction<WidgetMessage[]>>;
  platform: string | null;
  setPlatform: (platform: string) => void;
  onCartChanged: () => void;
  // Sohbet içi son onay (backend'in bayrağı WIDGET_IN_CHAT_ORDER; varsayılan kapalı).
  inChatOrder?: boolean;
  setInChatOrder?: (on: boolean) => void;
  // 2026-12-01: sipariş kartının Özet adımında satır düzenleme (− / + / ×).
  cart?: CartAdapter | null;
};

export type ReplyContext = {
  // Cevabın getirdiği platform (ilk mesajda henüz state'e yazılmamış olabilir).
  platform: string | null;
  // Aynı cevaptaki doğrudan sepete ekleme; sipariş kartı bu bittikten sonra açılır.
  adding: Promise<unknown> | null;
};

export type Flows = {
  // Mesaj balonunun metni (karşılamada {Ad} burada, sadece ekranda doldurulur).
  text: (message: WidgetMessage) => string;
  render: (message: WidgetMessage) => ReactNode;
  // Giriş / üyelik formu açıkken sohbet kutusunun notu; değilse null.
  inputLock: string | null;
  // Kullanıcı mesaj göndermeden önce açık olan akış (cevaptan sonra "devam edelim mi?" için).
  beforeSend: () => FlowRef | null;
  afterReply: (actions: WidgetAction[], before: FlowRef | null, context: ReplyContext) => void;
  // Sepet listesindeki "Siparişi tamamla" (Tur B).
  startCheckout: () => void;
  // Üyelik isteyen bir işlemde (favoriler) misafire giriş kartı; text kartın üstündeki mesaj.
  requireLogin: (text: string) => void;
  // Yazılı / sesli komut (2026-11-23 gece): açık sipariş kartının adımı, "Siparişe devam edelim mi?", karşılama
  // butonları. Akışın komutu değilse null (metin backend'e gider). wantSpeech: sesli modda okunacak tarif beklenir.
  command: (text: string, wantSpeech: boolean) => Promise<CommandReply | null>;
  // Açık sipariş kartının adım tarifi yüklenince (sesli mod okur); kart yoksa null.
  describeCard: () => Promise<string | null>;
  // Gece işi S: sepet kilitli mi (açık sipariş akışında ödeme seçildi, kart Özet'te değil) ve [Özet'e dön].
  cartLocked: boolean;
  backToSummary: () => void;
  // Gün işi G6: "Adres eklemek mi istiyorsun?" [Evet] [Hayır] (müşterinin mesajı backend'e gitmedi).
  askAddress: () => void;
  reset: () => void;
};

// Sepet mesajından sonra bir sipariş kartı açıldıysa (açık, kapalı ya da tamamlanmış) o sepet listesi artık canlı değil:
// sipariş kartının özeti güncel, aynı ürünler iki kez görünmesin ve [Siparişi tamamla] ikinci bir kart açmasın.
export function checkoutAfter(messages: WidgetMessage[], index: number): boolean {
  return messages.slice(index + 1).some((m) => m.flow?.type === 'checkout');
}

export function useFlows({ config, open, messages, setMessages, platform, setPlatform, onCartChanged, inChatOrder = false, setInChatOrder, cart = null }: Deps): Flows {
  const account = accountAdapterFor(platform);
  const checkout = checkoutAdapterFor(platform);
  const welcomeRequested = useRef(false);
  const afterHandled = useRef(false);
  const orderPageHandled = useRef(false);
  // Sipariş kartında adres formu açık mı (sohbet kutusu kilidi; kişisel veri sohbete yazılmasın).
  const [checkoutFormOpen, setCheckoutFormOpen] = useState(false);
  // Açık sipariş kartının komutları (CheckoutCard kaydeder).
  const cardCommands = useRef<CardCommands | null>(null);
  const active = lastFlowMessage(messages);

  function append(...added: Omit<WidgetMessage, 'id'>[]) {
    setMessages((prev) => [...prev, ...added.map(withId)]);
  }

  function updateFlow(id: string, patch: Partial<FlowRef>) {
    setMessages((prev) => prev.map((m) => (m.id === id && m.flow ? { ...m, flow: { ...m.flow, ...patch } as FlowRef } : m)));
  }

  function replaceFlow(id: string, flow: FlowRef) {
    setMessages((prev) => prev.map((m) => (m.id === id ? { ...m, flow } : m)));
  }

  // G6: adres sorusunun cevabı. Evet: üyeye boş yeni adres formu (soru mesajı adres kartına döner), misafire giriş kartı.
  // Hayır: "Tamam." — kayıtlı hiçbir bilgi değişmez.
  function answerAddress(id: string, yes: boolean): CommandReply {
    if (!yes || !account || !checkout) {
      updateFlow(id, { done: true });
      return { reply: ADDRESS_ASK_NO_TEXT };
    }
    if (!account.session().loggedIn) {
      updateFlow(id, { done: true });
      append({ role: 'assistant', content: `${ADDRESS_ADD_LOGIN_TEXT} ${LOGIN_TEXT}`, flow: { type: 'login' } });
      return { reply: null, speech: `${ADDRESS_ADD_LOGIN_TEXT} Güvenliğin için giriş bilgilerini elle yaz.` };
    }
    replaceFlow(id, { type: 'addresses', newForm: true });
    return { reply: null };
  }

  // Platform (hesap ve sepet adaptörü) karşılama ucundan; ulaşılamazsa oturumdaki son platform.
  async function knownPlatform(): Promise<{ platform: string | null; products: NonNullable<WidgetMessage['products']> }> {
    const welcome = await fetchWelcome(config);
    if (welcome?.platform) setPlatform(welcome.platform);
    if (welcome && welcome.inChatOrder !== null) setInChatOrder?.(welcome.inChatOrder);
    return { platform: welcome?.platform ?? platform, products: welcome?.products ?? [] };
  }

  async function greet() {
    const { platform: known, products } = await knownPlatform();
    const adapter = accountAdapterFor(known);

    const greeting = withId(
      adapter?.session().loggedIn
        ? memberWelcome(products)
        : adapter
          ? { role: 'assistant', content: GUEST_GREETING, flow: { type: 'welcome', member: false } }
          : { role: 'assistant', content: `${GUEST_GREETING} Aradığın ürünü yazabilirsin.` },
    );

    // Müşteri bu arada yazdıysa karşılama en üste.
    setMessages((prev) => (prev.some((m) => m.flow?.type === 'welcome') ? prev : [greeting, ...prev]));
  }

  async function continueAfterReload(after: AfterReload) {
    const { platform: known, products } = await knownPlatform();
    const adapter = accountAdapterFor(known);
    if (!adapter) return;

    const then = after.then === 'checkout' ? { then: 'checkout' as const } : {};
    if (adapter.session().loggedIn) {
      welcomeRequested.current = true;
      const knownCheckout = after.then === 'checkout' ? checkoutAdapterFor(known) : null;
      append(
        memberWelcome(products),
        ...(knownCheckout ? [knownCheckout.isOrderPage() ? { role: 'assistant' as const, content: ON_ORDER_PAGE_TEXT } : checkoutMessage()] : []),
      );
    } else if (after.kind === 'register') {
      append({ role: 'assistant', content: 'Üyeliğin oluşturuldu; şimdi giriş yapabilirsin.', flow: { type: 'login', ...then } });
    } else {
      append({ role: 'assistant', content: 'Giriş tamamlanamadı; tekrar dener misin?', flow: { type: 'login', ...then } });
    }
  }

  function startLogin(then?: 'checkout') {
    append({ role: 'assistant', content: LOGIN_TEXT, flow: { type: 'login', ...(then ? { then } : {}) } });
  }

  function startRegister(then?: 'checkout') {
    append({ role: 'assistant', content: REGISTER_TEXT, flow: { type: 'register', ...(then ? { then } : {}) } });
  }

  function startCheckout(step?: CheckoutStep, adapterPlatform: string | null = platform, cartLocked = false) {
    const adapter = checkoutAdapterFor(adapterPlatform);
    if (!adapter) {
      append({ role: 'assistant', content: CHECKOUT_UNAVAILABLE });
      return;
    }
    // Ödeme sayfasında kart açılmaz: siparişi sayfanın kendisi tamamlar.
    append(adapter.isOrderPage() ? { role: 'assistant', content: ON_ORDER_PAGE_TEXT } : checkoutMessage(step, cartLocked));
  }

  function closeForm(id: string) {
    updateFlow(id, { done: true });
    append({ role: 'assistant', content: FORM_CLOSED_TEXT });
  }

  // 2026-12-01: Özet adımında satırlar çıkarılıp sepet boşaldı — kart kapanır, TEK mesaj (iki kez çağrılsa da çoğalmaz).
  function emptiedCheckout(id: string) {
    setMessages((prev) => {
      const target = prev.find((m) => m.id === id);
      if (!target?.flow || target.flow.done) return prev;
      const closed: FlowRef = { ...target.flow, done: true };
      const updated = prev.map((m) => (m.id === id ? { ...m, flow: closed } : m));
      return [...updated, withId({ role: 'assistant', content: EMPTIED_TEXT })];
    });
  }

  function cancelCheckout(id: string) {
    updateFlow(id, { done: true });
    append({ role: 'assistant', content: CANCEL_TEXT });
  }

  // Sipariş hazırlığı mağazanın ödeme sayfasında tamamlanıyor: kart kalıcı olarak kapanır (completed — oturumdan geri
  // gelince de açılmaz) ve TEK bir mesaj eklenir. Tek güncellemede yapılır; kart zaten kapalıysa hiçbir şey eklenmez
  // (iki kez çağrılsa da mesaj çoğalmaz).
  // note: sohbette onay yapılamadı — ödeme sayfasına geçerken söylenecek (ORDER_PAGE_TEXT yerine).
  function completeCheckout(id: string, note?: string) {
    const content = note ?? ORDER_PAGE_TEXT;
    setMessages((prev) => {
      const target = prev.find((m) => m.id === id);
      const flow = target?.flow;
      if (!flow || flow.done || (flow.type !== 'checkout' && flow.type !== 'resume')) return prev;

      const closed: FlowRef = flow.type === 'checkout' ? { ...flow, done: true, completed: true } : { ...flow, done: true };
      const updated = prev.map((m) => (m.id === id ? { ...m, flow: closed } : m));
      const last = updated[updated.length - 1];
      return last?.role === 'assistant' && last.content === content ? updated : [...updated, withId({ role: 'assistant', content })];
    });
  }

  // Sohbet içi son onayla sipariş oluştu: kart kalıcı olarak kapanır, tek mesaj (sipariş numarası + "Siparişlerim").
  // Numara mesajda kalır (oturumdaki diğer mesajlar gibi; bizim backend'e, modele, olaylara gitmez).
  // H5: sipariş ödeme sayfasında verildi ve müşteri başarı sayfasında — platformun onay kancasından bir kez (aynı sipariş
  // yenilemede tekrar gösterilmez; işaret platformda). Mesaj yalnız widget'ta.
  useEffect(() => {
    if (!checkout?.watchOrderSuccess) return;
    return checkout.watchOrderSuccess((result) =>
      append({ role: 'assistant', content: orderSuccessText(result), ...(result.ordersUrl ? { link: { label: 'Siparişlerim', url: result.ordersUrl } } : {}) }),
    );
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [checkout]);

  function orderedCheckout(id: string, result: OrderSuccess) {
    setMessages((prev) => {
      const target = prev.find((m) => m.id === id);
      const flow = target?.flow;
      if (!flow || flow.done || flow.type !== 'checkout') return prev;
      const updated = prev.map((m) => (m.id === id ? { ...m, flow: { ...flow, done: true as const, completed: true as const } } : m));
      return [
        ...updated,
        withId({
          role: 'assistant',
          content: orderSuccessText(result),
          ...(result.ordersUrl ? { link: { label: 'Siparişlerim', url: result.ordersUrl } } : {}),
        }),
      ];
    });
  }

  // Giriş / üyelik tamam: sayfa yenilenir (oturum çerezi ve sepet token'ı değişmiş olabilir); widget açık gelir.
  function succeeded(kind: AfterReload['kind'], then: 'checkout' | undefined) {
    markAfterReload(config.storeKey, { kind, then: then ?? null });
    navigation.reload();
  }

  function render(message: WidgetMessage): ReactNode {
    const flow = message.flow;
    const id = message.id;
    if (!flow || !id) return null;
    const isActive = id === active?.id;

    switch (flow.type) {
      case 'welcome':
        if (flow.member || flow.done || !isActive || !account || account.session().loggedIn) return null;
        return (
          <WelcomeActions
            onLogin={() => startLogin()}
            onRegister={() => startRegister()}
            onGuest={() => {
              updateFlow(id, { done: true });
              append({ role: 'assistant', content: GUEST_TEXT });
            }}
          />
        );
      case 'login':
        if (!account) return null;
        if (flow.done || !isActive) return <div className="tc-flow-note">Bu form kapandı.</div>;
        return (
          <LoginCard
            account={account}
            onSuccess={() => succeeded('login', flow.then)}
            onRegister={() => startRegister(flow.then)}
            onClose={() => closeForm(id)}
          />
        );
      case 'register':
        if (!account) return null;
        if (flow.done || !isActive) return <div className="tc-flow-note">Bu form kapandı.</div>;
        return <RegisterCard account={account} onSuccess={() => succeeded('register', flow.then)} onClose={() => closeForm(id)} />;
      case 'checkout': {
        if (!checkout) return null;
        // Tamamlanan kart (ödeme sayfasına geçildi) bir daha açılmaz; sonucu ayrı mesajda.
        if (flow.completed) return null;
        if (flow.done || !isActive) return <div className="tc-flow-note">Bu adım kapandı.</div>;
        return (
          <CheckoutCard
            key={id}
            checkout={checkout}
            account={account}
            startStep={flow.step ?? 'summary'}
            onStep={(step) => updateFlow(id, { step })}
            onLogin={() => startLogin('checkout')}
            onRegister={() => startRegister('checkout')}
            onCancel={() => cancelCheckout(id)}
            onComplete={(note) => completeCheckout(id, note)}
            inChatOrder={inChatOrder}
            onOrdered={(result) => orderedCheckout(id, result)}
            onCartChanged={onCartChanged}
            cart={cart}
            cartLocked={flow.cartLocked === true}
            onCartLock={(locked) => updateFlow(id, { cartLocked: locked })}
            onEmptied={() => emptiedCheckout(id)}
            onFormOpen={setCheckoutFormOpen}
            onCommands={(commands) => {
              cardCommands.current = commands;
            }}
            orderOrdinal={orderOrdinal(messages, id)}
          />
        );
      }
      case 'addresses':
        if (!checkout) return null;
        if (flow.done || !isActive) return null;
        return (
          <AddressBookCard
            key={id}
            checkout={checkout}
            onClose={() => updateFlow(id, { done: true })}
            onFormOpen={setCheckoutFormOpen}
            startNew={flow.newForm === true}
          />
        );
      case 'addressAsk':
        if (flow.done || !isActive) return null;
        return (
          <div className="tc-flow-actions">
            <button
              type="button"
              className="tc-flow-button"
              onClick={() => {
                const result = answerAddress(id, true);
                if (result.reply) append({ role: 'assistant', content: result.reply });
              }}
            >
              Evet
            </button>
            <button
              type="button"
              className="tc-flow-button tc-flow-button-secondary"
              onClick={() => {
                const result = answerAddress(id, false);
                if (result.reply) append({ role: 'assistant', content: result.reply });
              }}
            >
              Hayır
            </button>
          </div>
        );
      case 'resume':
        if (flow.done || !isActive) return null;
        return (
          <div className="tc-flow-actions">
            <button
              type="button"
              className="tc-flow-button"
              onClick={() => {
                updateFlow(id, { done: true });
                startCheckout(resumeStep(flow.step), platform, flow.cartLocked === true);
              }}
            >
              Devam et
            </button>
            <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={() => cancelCheckout(id)}>
              Vazgeç
            </button>
          </div>
        );
      default:
        return null;
    }
  }

  // Karşılama: panel açık ve sohbet boşsa bir kez (Yeni Sohbet'te yeniden).
  useEffect(() => {
    if (!open || messages.length > 0 || welcomeRequested.current) return;
    welcomeRequested.current = true;
    void greet();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, messages.length]);

  // Girişten / üyelikten sonra sayfa yenilendiyse (bir kez, ilk yüklemede).
  useEffect(() => {
    if (afterHandled.current) return;
    afterHandled.current = true;
    const after = takeAfterReload(config.storeKey);
    if (after) void continueAfterReload(after);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Widget mağazanın ödeme sayfasında açıldı ve sipariş kartı hâlâ açıksa (müşteri sitenin kendi bağlantısıyla geçti):
  // akış tamamlanmış sayılır, kart yeniden açılmaz (bir kez, ilk yüklemede).
  useEffect(() => {
    if (orderPageHandled.current) return;
    orderPageHandled.current = true;
    if (!checkout?.isOrderPage() || !active?.id || !active.flow || active.flow.done) return;
    if (active.flow.type === 'checkout' || active.flow.type === 'resume') completeCheckout(active.id);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const formOpen =
    (active?.flow?.type === 'login' || active?.flow?.type === 'register') &&
    !active.flow.done &&
    account !== null &&
    !account.session().loggedIn;

  return {
    text(message) {
      if (message.flow?.type === 'welcome' && message.flow.member && account) return welcomeText(account.session(), (message.products?.length ?? 0) > 0);
      return message.content;
    },
    render,
    inputLock:
      formOpen || (checkoutFormOpen && (active?.flow?.type === 'checkout' || active?.flow?.type === 'addresses') && !active.flow.done)
        ? INPUT_LOCK_TEXT
        : null,
    beforeSend: () => active?.flow ?? null,
    // Backend sipariş isteğini tanıdıysa (start_checkout) kart cevabın kendisine bağlanır — aynı cevapta sepete
    // ekleme varsa o bittikten sonra ("bunu sepete ekle ve ödemeye geç"). Sipariş kartı açıkken araya serbest soru
    // girdiyse cevaptan sonra "Siparişe devam edelim mi?".
    afterReply(actions, before, { platform: replyPlatform, adding }) {
      if (actions.some((action) => action.type === 'start_checkout')) {
        const known = replyPlatform ?? platform;
        const adapter = checkoutAdapterFor(known);
        if (!adapter) {
          append({ role: 'assistant', content: CHECKOUT_UNAVAILABLE });
          return;
        }
        if (adapter.isOrderPage()) {
          // Gece işi B5: ödeme sayfasında yalnız tek mesaj — backend cevabının kendi metni ("Siparişini birlikte
          // hazırlayalım.") gösterilmez; cevap balonu bu metne dönüşür.
          setMessages((prev) => {
            const last = prev[prev.length - 1];
            if (last && last.role === 'assistant' && !last.flow && !last.cartAdd && !last.cartLink && (last.products?.length ?? 0) === 0) {
              return prev.map((m) => (m === last ? { ...m, content: ON_ORDER_PAGE_TEXT } : m));
            }
            return [...prev, withId({ role: 'assistant', content: ON_ORDER_PAGE_TEXT })];
          });
          return;
        }
        const attach = () =>
          setMessages((prev) => {
            const last = prev[prev.length - 1];
            if (last && last.role === 'assistant' && !last.flow && !last.cartAdd) {
              return prev.map((m) => (m === last ? { ...m, flow: { type: 'checkout' } } : m));
            }
            return [...prev, withId(checkoutMessage())];
          });
        if (adding) void adding.finally(attach);
        else attach();
        return;
      }

      if (before?.type === 'checkout' && !before.done) {
        append({ role: 'assistant', content: RESUME_TEXT, flow: { type: 'resume', step: before.step ?? 'summary', ...(before.cartLocked ? { cartLocked: true } : {}) } });
      }
    },
    startCheckout: () => startCheckout(),
    askAddress() {
      append({ role: 'assistant', content: ADDRESS_ASK_TEXT, flow: { type: 'addressAsk' } });
    },
    requireLogin(text) {
      if (!account) return;
      append({ role: 'assistant', content: `${text} ${LOGIN_TEXT}`, flow: { type: 'login' } });
    },
    async command(text, wantSpeech) {
      const parsed = parseCommand(text);
      const flow = active?.flow;
      const id = active?.id;
      const describe = () => cardCommands.current?.describe() ?? null;

      if (flow && id && !flow.done) {
        if (flow.type === 'checkout' && cardCommands.current) {
          const handled = await cardCommands.current.handle(text);
          if (handled) {
            const result = { ...handled, fromCard: true };
            if (result.speech !== undefined || !wantSpeech) return result;
            const after = await waitFor(describe);
            return { ...result, speech: [result.reply, after].filter(Boolean).join(' ') };
          }
        }

        if (flow.type === 'resume') {
          if (parsed?.type === 'continue' || parsed?.type === 'yes') {
            updateFlow(id, { done: true });
            startCheckout(resumeStep(flow.step), platform, flow.cartLocked === true);
            const after = wantSpeech ? await waitFor(describe) : null;
            return { reply: null, speech: ['Siparişe devam ediyoruz.', after].filter(Boolean).join(' ') };
          }
          if (parsed?.type === 'cancel' || parsed?.type === 'no') {
            cancelCheckout(id);
            return { reply: null, speech: CANCEL_TEXT };
          }
        }

        if (flow.type === 'welcome' && !flow.member && parsed?.type === 'guest') {
          updateFlow(id, { done: true });
          append({ role: 'assistant', content: GUEST_TEXT });
          return { reply: null, speech: GUEST_TEXT };
        }

        // G6: adres sorusuna yazılı / sesli cevap.
        if (flow.type === 'addressAsk' && (parsed?.type === 'yes' || parsed?.type === 'no')) {
          return answerAddress(id, parsed.type === 'yes');
        }

        if (flow.type === 'addresses' && (parsed?.type === 'cancel' || parsed?.type === 'back')) {
          updateFlow(id, { done: true });
          return { reply: 'Tamam, adres listesini kapattım.' };
        }
      }

      // Selamlaşma: kısa ve sıcak karşılık (üyeyse adıyla); açık sipariş akışı varsa ardından "Siparişe devam edelim mi?".
      if (parsed?.type === 'greeting') {
        const reply = greetingText(parsed.salute, account?.session().firstName ?? null);
        const openCheckout = flow && id && !flow.done && (flow.type === 'checkout' || flow.type === 'resume') ? flow : null;
        if (openCheckout && id) {
          updateFlow(id, { done: true });
          const step = openCheckout.type === 'checkout' ? (openCheckout.step ?? 'summary') : openCheckout.step;
          const carried = openCheckout.cartLocked ? { cartLocked: true } : {};
          append({ role: 'assistant', content: reply }, { role: 'assistant', content: RESUME_TEXT, flow: { type: 'resume', step, ...carried } });
          return { reply: null, speech: `${reply} ${RESUME_TEXT}` };
        }
        append({ role: 'assistant', content: reply });
        return { reply: null, speech: reply };
      }

      // "adreslerim": üyeye adres listesi (Düzenle ile), misafire giriş kartı.
      if (parsed?.type === 'addresses' && account && checkout) {
        if (!account.session().loggedIn) {
          append({ role: 'assistant', content: `${ADDRESSES_LOGIN_TEXT} ${LOGIN_TEXT}`, flow: { type: 'login' } });
          return { reply: null, speech: `${ADDRESSES_LOGIN_TEXT} Güvenliğin için giriş bilgilerini elle yaz.` };
        }
        append({ role: 'assistant', content: ADDRESSES_TEXT, flow: { type: 'addresses' } });
        const list = wantSpeech ? await checkout.addresses().catch(() => null) : null;
        const spoken = list && list.length > 0 ? ` ${list.map((item, i) => `${i + 1}) ${item.title}${item.detail ? `, ${item.detail}` : ''}.`).join(' ')}` : '';
        return { reply: null, speech: `${ADDRESSES_TEXT}${spoken}` };
      }

      // Giriş / üyelik formu her zaman açılabilir (misafirken); form açılınca sesli mod duraklar.
      if (account && !account.session().loggedIn && (parsed?.type === 'login' || parsed?.type === 'register')) {
        if (parsed.type === 'login') startLogin();
        else startRegister();
        return { reply: null, speech: `${parsed.type === 'login' ? 'Giriş' : 'Üyelik'} formunu açtım. Güvenliğin için bilgileri elle yaz.` };
      }

      return null;
    },
    describeCard: () => waitFor(() => cardCommands.current?.describe() ?? null),
    cartLocked:
      active?.flow !== undefined &&
      (active.flow.type === 'checkout' || active.flow.type === 'resume') &&
      !active.flow.done &&
      active.flow.cartLocked === true,
    backToSummary() {
      const flow = active?.flow;
      const id = active?.id;
      if (!flow || !id || flow.done) return;
      if (flow.type === 'checkout' && cardCommands.current) {
        cardCommands.current.toSummary();
        return;
      }
      // "Siparişe devam edelim mi?" açıkken: kart Özet'ten yeniden açılır (kilitsiz).
      if (flow.type === 'resume') {
        updateFlow(id, { done: true });
        startCheckout('summary');
      }
    },
    reset() {
      welcomeRequested.current = false;
    },
  };
}

// Komuttan sonra kartın yeni adımı yüklenene kadar (en çok ms) bekler: sesli mod adımın tarifini okusun.
async function waitFor(read: () => string | null, ms = 3_000): Promise<string | null> {
  const end = Date.now() + ms;
  for (;;) {
    const value = read();
    if (value !== null || Date.now() >= end) return value;
    await new Promise((resolve) => setTimeout(resolve, 50));
  }
}

export function orderedText(orderNumber: string | null): string {
  return orderNumber
    ? `Siparişin alındı, teşekkürler! Sipariş numaran: ${orderNumber}. Durumunu "Siparişlerim" sayfasından takip edebilirsin.`
    : 'Siparişin alındı, teşekkürler! Durumunu "Siparişlerim" sayfasından takip edebilirsin.';
}

// H5: mağazanın sipariş sonrası metni (adsız; yoksa bugünkü mesaj); havalede altında hesap ve açıklama hatırlatması.
export function orderSuccessText(result: Pick<OrderSuccess, 'orderNumber' | 'message' | 'bank'>): string {
  const base = result.message ?? orderedText(result.orderNumber);
  const bank = result.bank;
  if (!bank) return base;
  const lines = [
    `Havale hesabı: ${[bank.bank, bank.branch].filter(Boolean).join(' · ')}`,
    bank.owner ? `Alıcı: ${bank.owner}` : null,
    bank.iban ? `IBAN: ${bank.iban}` : null,
    result.orderNumber
      ? `Ödemenin açıklamasına sipariş numaranı (${result.orderNumber}) yazmayı unutma.`
      : 'Ödemenin açıklamasına sipariş numaranı yazmayı unutma.',
  ];
  return `${base}\n\n${lines.filter(Boolean).join('\n')}`;
}

function withId(message: Omit<WidgetMessage, 'id'> & { id?: string }): WidgetMessage {
  return { ...message, id: message.id ?? newMessageId() };
}

function memberWelcome(products: NonNullable<WidgetMessage['products']>): Omit<WidgetMessage, 'id'> {
  return {
    role: 'assistant',
    content: MEMBER_GREETING,
    ...(products.length > 0 ? { products } : {}),
    flow: { type: 'welcome', member: true },
  };
}

function checkoutMessage(step?: CheckoutStep, cartLocked = false): Omit<WidgetMessage, 'id'> {
  return { role: 'assistant', content: CHECKOUT_TEXT, flow: { type: 'checkout', ...(step ? { step } : {}), ...(cartLocked && step !== 'summary' ? { cartLocked: true } : {}) } };
}

// Teşhis kaydı (2026-12-15): bu kart, bu sohbette kaçıncı sipariş hazırlığı — kendisinden önce tamamlanan (ödeme sayfasına
// geçilen ya da sohbette sipariş verilen) kartlar + 1. "Siparişe devam" ile açılan kartlar ayrı sipariş sayılmaz.
export function orderOrdinal(messages: WidgetMessage[], id: string): number {
  const index = messages.findIndex((m) => m.id === id);
  const before = index < 0 ? messages : messages.slice(0, index);
  return before.filter((m) => m.flow?.type === 'checkout' && m.flow.completed === true).length + 1;
}

// Etkin akış: en son akış kartı (önceki kartlar kapanır).
export function lastFlowMessage(messages: WidgetMessage[]): WidgetMessage | null {
  for (let index = messages.length - 1; index >= 0; index--) {
    if (messages[index].flow) return messages[index];
  }
  return null;
}
