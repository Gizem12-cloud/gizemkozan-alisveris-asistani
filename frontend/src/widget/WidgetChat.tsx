import { useEffect, useMemo, useRef, useState, type KeyboardEvent } from 'react';
import { sendWidgetMessage, WidgetApiError } from './api';
import { cartAdapterFor } from './cart/adapters';
import { checkoutAdapterFor } from './checkout/adapters';
import type { WidgetConfig } from './config';
import { readPageContext } from './platforms';
import { CartAddLine, CartListView } from './CartViews';
import { favoritesAdapterFor } from './favorites/adapters';
import { FavoritesView } from './FavoritesView';
import { BACK_TO_SUMMARY, CART_LOCKED_TEXT } from './flows/texts';
import { ADDRESS_ASK_TEXT, checkoutAfter, ON_ORDER_PAGE_TEXT, useFlows } from './flows/useFlows';
import { accountAdapterFor } from './account/adapters';
import { hasAddressMarker, MASK, maskKnownPersonalData, rememberKnownName } from './personalData';
import { knownNames, runLocalCommand } from './localCommands';
import { newMessageId } from './messageId';
import { fetchHistoryConversation } from './history';
import HistoryView from './HistoryView';
import ProductCardView from './ProductCardView';
import { saveSession, type StoredSession } from './storage';
import type { CartAdapter, AddToCartResult, CartContents } from './cart/types';
import type { CartAddState, CartRequest, ProductCard as ProductCardType, WidgetAction, WidgetChatResponse, WidgetMessage } from './types';
import { cartSnapshot, cartSnapshotText, cartSummaryText } from './cart/summaryText';
import { shortenSpeech, spokenReply } from './voice/spokenReply';
import { useVoice } from './voice/useVoice';
import { MicButton, SpeakerButton, VoiceBar, VoiceNotes, VoiceStartButton } from './voice/VoiceControls';
import type { Selection } from './cart/selection';

// Gönderilen mesajın cevabı (sesli konuşma okumak için): eklenen asistan mesajı, cevabın sepet adaptörü ve (varsa)
// okunacak hazır metin — yerel komutlarda ve sepete eklemede (eklemenin sonucu + güncel sepet).
type SentReply = { message: WidgetMessage; cart: CartAdapter | null; speech?: Promise<string> | string };

type Props = {
  config: WidgetConfig;
  // Önceki sayfadan kalan sohbet (sessionStorage); yoksa null.
  initialSession: StoredSession | null;
};

let forbiddenWarned = false;
let cartAddCounter = 0;

// Sitenin ChatWidget'ından uyarlama (site dosyası değişmez). Girişsiz; Geçmiş paneli sprint Bölüm 2'de geldi.
// 06: kartta "Sepete ekle" müşterinin tarayıcısında, platformun sepet adaptörüyle; add_to_cart aksiyonu ürünün
// kartını onay kartı yapar (karar 6); get_cart ve remove_from_cart cevabın altında "Sepete git" bağlantısı olur
// (karar E — çıkarma tarayıcıda çalıştırılmaz).
function WidgetChat({ config, initialSession }: Props) {
  const [open, setOpen] = useState(initialSession?.open ?? false);
  const [messages, setMessages] = useState<WidgetMessage[]>(initialSession?.messages ?? []);
  const [input, setInput] = useState('');
  const [conversationId, setConversationId] = useState<number | null>(initialSession?.conversationId ?? null);
  // Mağazanın platformu backend cevabından (karar A); kartlar sayfa geçişinde geri geldiği için oturumda saklanır.
  const [platform, setPlatform] = useState<string | null>(initialSession?.platform ?? null);
  const cart = useMemo(() => cartAdapterFor(platform), [platform]);
  // Sohbet içi son onay (2026-11-24): backend'in bayrağı (WIDGET_IN_CHAT_ORDER, varsayılan kapalı); oturumda saklanır.
  const [inChatOrder, setInChatOrder] = useState(initialSession?.inChatOrder === true);
  // Panel önceki sayfadan açık geldiyse input odak almaz: her sayfa geçişinde mağazanın odağını çalmasın,
  // telefonda klavye açılmasın. Kullanıcı baloncuğa tıklayınca alır.
  const [focusOnOpen, setFocusOnOpen] = useState(!initialSession?.open);
  // Madde 3'ün yarış koruması: cevap beklenirken "Yeni Sohbet"e basılırsa eski cevap yeni sohbete yazılmaz.
  // Site ref'leri render'da okuyordu (lint hatası); burada her sohbetin bir oturum numarası var.
  const sessionRef = useRef(0);
  const [session, setSession] = useState(0);
  const [pendingSession, setPendingSession] = useState<number | null>(null);
  const messagesRef = useRef<HTMLDivElement>(null);
  // Sepet değiştiğinde (doğrudan ekleme, geri al, karttan ekleme) açık sepet listesi yeniden okunur.
  const [cartVersion, setCartVersion] = useState(0);
  const bumpCart = () => setCartVersion((version) => version + 1);
  // Sohbetten sipariş akışı (karşılama, giriş, üyelik, sipariş hazırlığı): mantık flows/ altında.
  const flows = useFlows({ config, open, messages, setMessages, platform, setPlatform, onCartChanged: bumpCart, inChatOrder, setInChatOrder, cart });
  // Sprint Bölüm 2: "Geçmiş" paneli açıkken mesaj listesinin yerinde önceki sohbetler.
  const [showHistory, setShowHistory] = useState(false);
  // 2026-11-23 gece: müşterinin en son seçim yaptığı kart (odak) — "M ekle", "bunu favorilere ekle".
  const [focus, setFocus] = useState<{ productId: number; options: Selection } | null>(null);
  // Favoriler (sadece üye): kalp butonları için kimlikler; favori listesi açıkken yenileme sayacı.
  const favorites = useMemo(() => favoritesAdapterFor(platform), [platform]);
  const [favoriteIds, setFavoriteIds] = useState<Set<string>>(() => new Set());
  const [favoritesVersion, setFavoritesVersion] = useState(0);
  // Mesaj kutusundaki yazı bas-konuşla mı geldi (gönderilince cevabı sesli okunur; elle yazılanlar okunmaz).
  const dictatedRef = useRef(false);
  // Sesli konuşma (voice/): konuşmadan çıkan metin handleSend'den normal mesaj gibi gider; cevabın özeti okunur.
  const voice = useVoice({
    open,
    formOpen: flows.inputLock !== null,
    send: async (text) => {
      const sent = await handleSend(text);
      if (!sent) return null;
      return shortenSpeech(sent.speech !== undefined ? await sent.speech : await spokenReply(sent.message, sent.cart));
    },
    onDictation: (text) => {
      dictatedRef.current = true;
      setInput(text);
    },
  });
  const lastFavoritesIndex = messages.reduce((last, m, i) => (m.favorites ? i : last), -1);

  // Kalpler: panel açıkken üyenin favori kimlikleri.
  useEffect(() => {
    if (!open || !favorites?.available()) return;
    let alive = true;
    favorites
      .ids()
      .then((ids) => alive && ids && setFavoriteIds(new Set(ids)))
      .catch(() => {});
    return () => {
      alive = false;
    };
  }, [open, favorites, favoritesVersion]);

  const loading = pendingSession === session;
  // Canlı sepet listesi sadece en son sepet mesajında ve ondan sonra sipariş kartı açılmadıysa; diğerlerinde "Sepete git".
  const lastCartLinkIndex = messages.reduce((last, m, i) => (m.cartLink ? i : last), -1);

  // scrollIntoView mağaza sayfasını da kaydırabilir; sadece mesaj listesi kaydırılır.
  useEffect(() => {
    const list = messagesRef.current;
    if (list) list.scrollTop = list.scrollHeight;
  }, [messages, open, loading]);

  useEffect(() => {
    saveSession(config.storeKey, { conversationId, messages, open, platform, inChatOrder });
  }, [config.storeKey, conversationId, messages, open, platform, inChatOrder]);

  // Cevap beklenirken input açık kalır (odak kaybolmasın), sadece gönderme engellenir. spoken: sesli konuşmadan
  // gelen metin (kutudaki yazıya dokunulmaz). Gönderilmediyse ya da sohbet bu arada değiştiyse null.
  async function handleSend(spoken?: string): Promise<SentReply | null> {
    const text = (spoken ?? input).trim();
    // Giriş / üyelik formu açıkken sohbet kutusu kapalı (kişisel veri sohbete yazılmasın).
    if (!text || loading || flows.inputLock) return null;
    // Bas-konuşla gelen yazı gönderiliyor: cevap sesli de okunur (elle yazılan okunmaz).
    const dictated = spoken === undefined && dictatedRef.current;
    if (spoken === undefined) dictatedRef.current = false;

    // Widget'ın kendi komutu (sipariş kartının adımı, Geri, Vazgeç, favoriler, geçmiş, sepet satırı): backend'e gitmez.
    // Komut kendi mesajını (giriş kartı, favori listesi) ekleyebilir: müşterinin balonu ondan önceye girer.
    const lastBefore = messages[messages.length - 1]?.id;
    const local = await runLocalCommand(text, spoken !== undefined || dictated, {
      flows,
      cart,
      favorites,
      messages,
      setMessages,
      newId: newMessageId,
      focusId: focus?.productId ?? null,
      setFavoriteIds,
      showHistory: () => setShowHistory(true),
      bumpCart,
      undoCartAdd,
      cartLocked: flows.cartLocked,
    });
    if (local) {
      const user: WidgetMessage = { id: newMessageId(), role: 'user', content: text, ...(local.storeAs ? { storeAs: local.storeAs } : {}) };
      const answer: WidgetMessage | null = local.reply ? { id: newMessageId(), role: 'assistant', content: local.reply } : null;
      setMessages((prev) => {
        const index = lastBefore === undefined ? -1 : prev.findIndex((m) => m.id === lastBefore);
        const at = lastBefore === undefined ? 0 : index < 0 ? prev.length : index + 1;
        const placed = [...prev.slice(0, at), user, ...prev.slice(at), ...(answer ? [answer] : [])];
        // Gece işi A9: komutu açık sipariş kartı işlediyse (adım değişti) kart müşterinin balonunun altına taşınır —
        // kullanıcının mesajıyla açılan kart balonun üstünde kalmasın. Kart kapandıysa (Vazgeç, tamamlandı) yerinde kalır.
        if (!local.fromCard) return placed;
        const userIndex = placed.indexOf(user);
        const cardIndex = placed.findIndex((m, i) => i < userIndex && m.flow?.type === 'checkout' && m.flow.done !== true && m.flow.completed !== true);
        if (cardIndex < 0 || placed.slice(cardIndex + 1).some((m) => m.flow)) return placed;
        const card = placed[cardIndex];
        const without = placed.filter((_, i) => i !== cardIndex);
        const after = without.indexOf(user) + 1;
        return [...without.slice(0, after), card, ...without.slice(after)];
      });
      if (spoken === undefined) setInput('');
      if (local.reply !== null && !local.reply.startsWith('Önceki sohbetlerin')) setShowHistory(false);
      const speech = local.speech ?? local.reply ?? '';
      if (dictated) voice.announce(speech);
      return { message: answer ?? user, cart, speech };
    }

    // Gün işi G6: adres işaretli mesaj (sipariş kartının adres formu dışında) backend'e gitmez; widget sorar. Oturum kaydına
    // mesaj yerine "[adres bilgisi]".
    if (hasAddressMarker(text)) {
      const user: WidgetMessage = { id: newMessageId(), role: 'user', content: text, storeAs: MASK.address };
      setMessages((prev) => [...prev, user]);
      if (spoken === undefined) setInput('');
      setShowHistory(false);
      flows.askAddress();
      if (dictated) voice.announce(ADDRESS_ASK_TEXT);
      return { message: user, cart, speech: ADDRESS_ASK_TEXT };
    }
    // G6: widget'ın bildiği ad soyad ve kayıtlı adres parçaları gönderilecek mesajda "[ad]" / "[adres bilgisi]" (ekranda
    // yazıldığı gibi kalır, oturum kaydına maskeli).
    rememberKnownName(accountAdapterFor(platform)?.knownFullName?.());
    const outgoing = maskKnownPersonalData(text);

    const mySession = sessionRef.current;
    const isStillActive = () => sessionRef.current === mySession;
    // Mesaj anındaki sayfa (404 sonrası yeniden gönderimde de aynısı) + müşterinin seçim yaptığı kart.
    const focusOptions = focus && Object.keys(focus.options).length > 0 ? { options: focus.options } : {};
    const context = { ...readPageContext(), ...(focus ? { focus: { product_id: focus.productId, ...focusOptions } } : {}) };
    const flowBefore = flows.beforeSend();
    // Gece işi S: gönderim anında sepet kilitliyse cevaptaki sepete ekleme çalıştırılmaz.
    const lockedBefore = flows.cartLocked;

    setMessages((prev) => [...prev, { id: newMessageId(), role: 'user', content: text, ...(outgoing !== text ? { storeAs: outgoing } : {}) }]);
    if (spoken === undefined) setInput('');
    setShowHistory(false);
    setPendingSession(mySession);

    try {
      let res: WidgetChatResponse;
      try {
        res = await sendWidgetMessage(config, outgoing, conversationId, context);
      } catch (err) {
        // Sohbet bu mağaza/ziyaretçide yok (silinmiş, ziyaretçi kimliği değişmiş): yeni sohbetle bir kez tekrar.
        if (!(err instanceof WidgetApiError && err.kind === 'not_found')) throw err;
        if (isStillActive()) setConversationId(null);
        res = await sendWidgetMessage(config, outgoing, null, context);
      }

      if (isStillActive()) {
        setConversationId(res.conversation_id);
        if (res.platform) setPlatform(res.platform);
        if (typeof res.features?.in_chat_order === 'boolean') setInChatOrder(res.features.in_chat_order);
        // Gece işi S: kilitliyken cart_add / add_to_cart çalıştırılmaz; cevabın metni, ekleme satırı ve onay kartı yerine
        // yalnız not + [Özet'e dön] (sipariş kartı açık kalır, mağazaya sepet isteği gitmez).
        if (lockedBefore && res.actions.some((action) => action.type === 'cart_add' || action.type === 'add_to_cart')) {
          const blocked: WidgetMessage = { id: newMessageId(), role: 'assistant', content: CART_LOCKED_TEXT };
          setMessages((prev) => [...prev, blocked]);
          if (dictated) voice.announce(CART_LOCKED_TEXT);
          return { message: blocked, cart: null, speech: CART_LOCKED_TEXT };
        }
        const cartRequests = cartRequestsOf(res.actions);
        const cartLink = res.actions.some((action) => action.type === 'get_cart' || action.type === 'remove_from_cart');
        // Karar 6: kod emin (cart_add) ve sepet kullanılabilirse widget doğrudan ekler; değilse onay kartı.
        const adapter = cartAdapterFor(res.platform ?? platform);
        const cartAdd = directAddOf(res, adapter, cartRequests);
        // Seçenekli soru: seçenekler buton olarak da (en çok 8).
        const options = (res.question?.options ?? []).map((option) => option.label).filter((label) => typeof label === 'string' && label.trim() !== '').slice(0, 8);
        const reply: WidgetMessage = {
          id: newMessageId(),
          role: 'assistant',
          content: res.reply,
          products: res.products,
          ...(cartRequests.length > 0 ? { cartRequests } : {}),
          ...(cartLink ? { cartLink: true as const } : {}),
          ...(cartAdd ? { cartAdd } : {}),
          ...(options.length > 0 ? { options } : {}),
        };
        setMessages((prev) => [...prev, reply]);
        // Yeni kartlar geldi: eski kart seçimi artık odak değil.
        if (res.products.length > 0) setFocus(null);
        // Eylem sadece burada, yeni gelen cevapta bir kez çalışır; oturumdan geri yüklenen mesajda çalışmaz.
        const adding = cartAdd && adapter ? runCartAdd(adapter, cartAdd) : null;
        flows.afterReply(res.actions, flowBefore, { platform: res.platform ?? platform, adding });
        // Sepete eklemede okunacak: eklemenin sonucu + mağazanın güncel sepeti. Sipariş kartı açıldıysa kartın ilk adımı.
        const startsCheckout = res.actions.some((action) => action.type === 'start_checkout');
        // B5: ödeme sayfasında sipariş isteğine tek mesaj (okunan da o).
        const onOrderPage = startsCheckout && checkoutAdapterFor(res.platform ?? platform)?.isOrderPage() === true;
        const speech = adding && cartAdd && adapter
          ? adding.then((result) => addedSpeech(result, cartAdd, adapter))
          : onOrderPage
            ? ON_ORDER_PAGE_TEXT
            : startsCheckout && (spoken !== undefined || dictated)
              ? flows.describeCard().then((step) => [res.reply, step].filter(Boolean).join(' '))
              : undefined;
        if (dictated) void Promise.resolve(speech ?? spokenReply(reply, adapter)).then((text) => voice.announce(text));
        return { message: reply, cart: adapter, ...(speech ? { speech } : {}) };
      }
    } catch (err) {
      if (isStillActive()) {
        const failed: WidgetMessage = { id: newMessageId(), role: 'assistant', content: errorMessage(err), error: true };
        setMessages((prev) => [...prev, failed]);
        return { message: failed, cart: null };
      }
    } finally {
      setPendingSession((p) => (p === mySession ? null : p));
    }
    return null;
  }

  function updateCartAdd(id: string, patch: Partial<CartAddState>) {
    setMessages((prev) =>
      prev.map((m) => (m.cartAdd?.id === id ? { ...m, cartAdd: { ...m.cartAdd, ...patch } } : m)),
    );
  }

  async function runCartAdd(adapter: CartAdapter, state: CartAddState): Promise<AddToCartResult> {
    let result: AddToCartResult;
    try {
      result = await adapter.add({ productId: state.externalId, variantId: state.variantId, quantity: state.quantity });
    } catch {
      result = { ok: false, message: 'Ürün sepete eklenemedi, birazdan tekrar dener misin?' };
    }

    updateCartAdd(
      state.id,
      result.ok ? { status: 'added' } : { status: 'failed', message: result.message, ...(result.url ? { url: result.url } : {}) },
    );
    if (result.ok) bumpCart();
    return result;
  }

  // "Sepetimi göster" (eklemenin altındaki buton): sepet listesi sohbette, mağazadan taze okunur.
  function showCart() {
    setShowHistory(false);
    setMessages((prev) => [...prev, { id: newMessageId(), role: 'assistant', content: 'Sepetin:', cartLink: true }]);
  }

  // Liste okununca mesaja kısa özet: liste sonra kapansa da balon boş kalmaz.
  function rememberCartSummary(id: string | undefined, contents: CartContents) {
    if (!id) return;
    const snapshot = cartSnapshot(contents);
    setMessages((prev) => {
      const target = prev.find((m) => m.id === id);
      const current = target?.cartSummary;
      if (!target || (current && current.items === snapshot.items && current.quantity === snapshot.quantity && current.total === snapshot.total)) return prev;
      return prev.map((m) => (m.id === id ? { ...m, cartSummary: snapshot } : m));
    });
  }

  // Favori kalbi: misafire giriş kartı; üyede ekle / çıkar.
  async function toggleFavorite(card: ProductCardType) {
    if (!favorites || !card.external_id) return;
    if (!favorites.available()) {
      flows.requireLogin('Favorilere eklemek için giriş yapmalısın.');
      return;
    }
    const id = card.external_id;
    const active = favoriteIds.has(id);
    const result = active ? await favorites.remove(id) : await favorites.add(id);
    if (!result.ok) {
      setMessages((prev) => [...prev, { id: newMessageId(), role: 'assistant', content: result.message, error: true }]);
      return;
    }
    setFavoriteIds((prev) => {
      const next = new Set(prev);
      if (active) next.delete(id);
      else next.add(id);
      return next;
    });
    setFavoritesVersion((version) => version + 1);
  }

  // Gece işi S: sepet kilitliyken sepeti değiştiren her düğme bu notu ekler (sepet isteği yok).
  function showCartLocked() {
    setMessages((prev) => [...prev, { id: newMessageId(), role: 'assistant', content: CART_LOCKED_TEXT }]);
  }

  // "Geri al": sadece eklenen adet (karar 6). Hata mesajı döner (yoksa null).
  async function undoCartAdd(state: CartAddState): Promise<string | null> {
    if (!cart) return 'Sepet bu sayfada kullanılamıyor.';
    if (flows.cartLocked) {
      showCartLocked();
      // Boş metin: işlendi ama geri alınmadı (satır "eklendi" kalır, satırda hata yazılmaz).
      return '';
    }

    try {
      const result = await cart.undoAdd({ productId: state.externalId, variantId: state.variantId, quantity: state.quantity });
      if (!result.ok) return result.message;
    } catch {
      return 'Geri alınamadı, birazdan tekrar dener misin?';
    }

    updateCartAdd(state.id, { status: 'undone' });
    bumpCart();
    return null;
  }

  function handleToggle() {
    if (!open) setFocusOnOpen(true);
    setOpen((o) => !o);
  }

  // Sprint Bölüm 2: geçmişten seçilen sohbet açılır ve oradan devam edilir (bekleyen cevap eski sohbete yazılmaz).
  async function handleHistorySelect(id: number) {
    try {
      const loaded = await fetchHistoryConversation(config, id);
      sessionRef.current += 1;
      setSession(sessionRef.current);
      setConversationId(loaded.conversationId);
      setMessages(loaded.messages);
      if (loaded.platform) setPlatform(loaded.platform);
    } catch {
      setMessages((prev) => [...prev, { role: 'assistant', content: 'Sohbet yüklenemedi, birazdan tekrar dener misin?', error: true }]);
    }
    setShowHistory(false);
  }

  function handleNewChat() {
    sessionRef.current += 1;
    setSession(sessionRef.current);
    setMessages([]);
    setConversationId(null);
    setInput('');
    flows.reset();
    setShowHistory(false);
  }

  // Shadow DOM'dan çıkan olayın hedefi host'a döner; temanın kısayolları "input'ta yazıyor" ayrımını
  // yapamaz ve tetiklenir. Tuş olayları widget'ta kalır.
  function handleKeyDown(e: KeyboardEvent<HTMLInputElement>) {
    e.stopPropagation();
    if (e.key === 'Enter' && !e.nativeEvent.isComposing) handleSend();
  }

  // Sadece geliştirmede (widget-dev.html?…&crash=1): ErrorBoundary'yi elle denemek için; build'de koddan atılır.
  if (import.meta.env.DEV && new URLSearchParams(window.location.search).has('crash')) {
    throw new Error('tsoftchat: ?crash=1 test hatası');
  }

  return (
    <div className="tc-widget">
      {open && (
        <div className="tc-panel" role="dialog" aria-label="Alışveriş Asistanı">
          <div className="tc-header">
            <span className="tc-header-title">Alışveriş Asistanı</span>
            <div className="tc-header-actions">
              <VoiceStartButton voice={voice} />
              <SpeakerButton voice={voice} />
              <button className="tc-header-button" onClick={() => setShowHistory((shown) => !shown)} aria-pressed={showHistory}>
                Geçmiş
              </button>
              <button className="tc-header-button" onClick={handleNewChat}>
                Yeni Sohbet
              </button>
              <button className="tc-header-button tc-close" onClick={() => setOpen(false)} aria-label="Kapat">
                ✕
              </button>
            </div>
          </div>
          <VoiceBar voice={voice} />

          {showHistory && (
            <HistoryView
              config={config}
              currentId={conversationId}
              onSelect={(id) => void handleHistorySelect(id)}
              onClose={() => setShowHistory(false)}
            />
          )}
          <div className="tc-messages" ref={messagesRef} aria-live="polite" hidden={showHistory}>
            {messages.length === 0 && (
              <div className="tc-empty">Merhaba! Bugün ne bakıyorsun?</div>
            )}
            {messages.map((m, i) => (
              <div key={m.id ?? i} className="tc-message-group">
                <div className={`tc-message tc-message-${m.role}${m.error ? ' tc-message-error' : ''}`}>
                  {m.cartLink && m.cartSummary && !(i === lastCartLinkIndex && cart && !checkoutAfter(messages, i))
                    ? cartSnapshotText(m.cartSummary)
                    : flows.text(m)}
                </div>
                {/* Doğrudan eklemede kart sadece eklenemezse görünür (müşteri karttan tekrar deneyebilsin). */}
                {m.products && m.products.length > 0 && (!m.cartAdd || m.cartAdd.status === 'failed') && (
                  <div className="tc-products">
                    {m.products.map((p) => (
                      <ProductCardView
                        key={p.id}
                        product={p}
                        cart={cart}
                        requestedQuantity={
                          m.cartRequests?.find((r) => r.product_id === p.id)?.quantity ??
                          (m.cartAdd?.productId === p.id ? m.cartAdd.quantity : undefined)
                        }
                        onCartChanged={bumpCart}
                        onFocus={(productId, selection) => setFocus({ productId, options: selection })}
                        onLocked={flows.cartLocked ? showCartLocked : null}
                        onUndo={undoCartAdd}
                        onShowCart={showCart}
                        favorite={
                          favorites && p.external_id
                            ? { active: favoriteIds.has(p.external_id), onToggle: () => void toggleFavorite(p) }
                            : undefined
                        }
                      />
                    ))}
                  </div>
                )}
                {m.cartAdd && <CartAddLine state={m.cartAdd} cart={cart} onUndo={undoCartAdd} onShowCart={showCart} />}
                {m.cartLink &&
                  (i === lastCartLinkIndex && cart && !checkoutAfter(messages, i) ? (
                    <CartListView
                      cart={cart}
                      version={cartVersion}
                      onChanged={bumpCart}
                      onCheckout={flows.startCheckout}
                      onLoaded={(contents) => rememberCartSummary(m.id, contents)}
                      paymentLock={flows.cartLocked ? { onBackToSummary: flows.backToSummary } : null}
                      orderPage={checkoutAdapterFor(platform)?.isOrderPage() === true}
                    />
                  ) : (
                    <CartLink url={cart?.cartUrl() ?? null} />
                  ))}
                {m.flow && flows.render(m)}
                {m.role === 'assistant' && m.content === CART_LOCKED_TEXT && flows.cartLocked && (
                  <div className="tc-flow-actions">
                    <button type="button" className="tc-flow-button tc-flow-button-secondary" onClick={flows.backToSummary}>
                      {BACK_TO_SUMMARY}
                    </button>
                  </div>
                )}
                {m.link && (
                  <div className="tc-flow-actions">
                    <a className="tc-cart-link" href={m.link.url}>
                      {m.link.label}
                    </a>
                  </div>
                )}
                {m.favorites &&
                  (i === lastFavoritesIndex && favorites ? (
                    <FavoritesView
                      adapter={favorites}
                      version={favoritesVersion}
                      knownNames={knownNames(messages)}
                      onChanged={() => setFavoritesVersion((version) => version + 1)}
                    />
                  ) : null)}
                {/* Botun seçenekli sorusu: butona basmak seçeneği mesaj olarak gönderir (yazmak / söylemek aynı). */}
                {m.options && m.role === 'assistant' && i === messages.length - 1 && !loading && flows.inputLock === null && (
                  <div className="tc-flow-actions tc-question-options" role="group" aria-label="Seçenekler">
                    {m.options.map((label) => (
                      <button key={label} type="button" className="tc-flow-button tc-flow-button-secondary" onClick={() => void handleSend(label)}>
                        {label}
                      </button>
                    ))}
                  </div>
                )}
              </div>
            ))}
            {loading && <div className="tc-message tc-message-assistant tc-typing">Yazıyor...</div>}
          </div>

          <VoiceNotes voice={voice} />
          <div className="tc-input">
            <input
              value={input}
              onChange={(e) => {
                dictatedRef.current = false;
                setInput(e.target.value);
              }}
              onKeyDown={handleKeyDown}
              onKeyUp={(e) => e.stopPropagation()}
              placeholder={flows.inputLock ?? 'Bir mesaj yaz...'}
              disabled={flows.inputLock !== null}
              maxLength={2000}
              enterKeyHint="send"
              aria-label="Mesaj"
              autoFocus={focusOnOpen}
            />
            <MicButton voice={voice} base={input} disabled={flows.inputLock !== null} />
            <button
              className="tc-send"
              onClick={() => void handleSend()}
              disabled={loading || input.trim() === '' || flows.inputLock !== null}
            >
              Gönder
            </button>
          </div>
        </div>
      )}

      <button
        className="tc-bubble"
        onClick={handleToggle}
        aria-label={open ? 'Alışveriş Asistanını Kapat' : 'Alışveriş Asistanını Aç'}
      >
        {open ? '✕' : 'TS'}
      </button>
    </div>
  );
}

// Sepete eklemenin sesli özeti: "Sepete eklendi: Ürün (Siyah, M) ×1. Sepetinde 2 ürün var. Toplam tutar: …".
async function addedSpeech(result: AddToCartResult, state: CartAddState, adapter: CartAdapter): Promise<string> {
  if (!result.ok) return result.message || 'Ürün sepete eklenemedi.';
  const contents = await adapter.getContents().catch(() => null);
  return `Sepete eklendi: ${state.label ?? 'ürün'} ×${state.quantity}.${contents ? ` ${cartSummaryText(contents)}` : ''}`;
}

// Hata türüne göre müşteriye gösterilen metin (api.ts → WidgetApiError).
function errorMessage(err: unknown): string {
  if (err instanceof WidgetApiError) {
    switch (err.kind) {
      case 'forbidden':
        // Mağaza sahibi/geliştirici için, sayfa başına bir kez.
        if (!forbiddenWarned) {
          forbiddenWarned = true;
          console.warn('[tsoftchat] Mağaza doğrulanamadı (403): izleme kodundaki anahtar ya da sayfa adresi kayıtlı değil.');
        }
        return 'Asistan bu mağazada şu an etkin değil.';
      case 'rate_limited':
        return err.retryAfter
          ? `Çok hızlı mesaj gönderdin, ${err.retryAfter} saniye sonra tekrar dene.`
          : 'Çok hızlı mesaj gönderdin, biraz bekleyip tekrar dene.';
      case 'invalid':
        // Sayfa bağlamı temizlenip gönderildiği için 422 bizim hatamız demek; görünür kalsın, otomatik tekrar yok.
        console.warn('[tsoftchat] İstek reddedildi (422).');
        return 'Mesajın gönderilemedi.';
    }
  }

  // Ağ hatası, zaman aşımı, 5xx, JSON olmayan cevap, ikinci denemede de 404.
  return 'Asistana şu an ulaşılamıyor, birazdan tekrar dener misin?';
}

// Sepet sorusu ve sepetten çıkarma cevabının altında; sepet adresi bilinmiyorsa (geliştirme sepeti, tanınmayan
// platform) hiçbir şey gösterilmez.
function CartLink({ url }: { url: string | null }) {
  if (url === null) return null;

  return (
    <a className="tc-cart-link" href={url}>
      Sepete git
    </a>
  );
}

// Karar 6: cart_add eylemi (kod emin) → sepet kullanılabilirse doğrudan ekleme durumu; kullanılamıyorsa ya da kart
// eksikse onay kartına döner (cartRequests'e eklenir).
function directAddOf(res: WidgetChatResponse, adapter: CartAdapter | null, cartRequests: CartRequest[]): CartAddState | null {
  const action = res.actions.find((a): a is Extract<WidgetAction, { type: 'cart_add' }> => a.type === 'cart_add');
  if (!action) return null;

  const card = res.products.find((product) => product.id === action.product_id);
  if (!adapter || !card?.external_id) {
    cartRequests.push({ product_id: action.product_id, quantity: action.quantity });
    return null;
  }

  cartAddCounter += 1;
  // "Rota Erkek Kumaş Klasik Pantolon (Siyah, M)" — kartın adı ve varyantın seçenekleri.
  const variant = card.variants?.find((item) => item.id === action.variant_id);
  const values = variant ? variant.options.map((option) => option.value).join(', ') : '';
  return {
    id: `add-${Date.now()}-${cartAddCounter}`,
    productId: card.id,
    externalId: card.external_id,
    variantId: action.variant_id,
    quantity: action.quantity,
    status: 'pending',
    label: values ? `${card.name} (${values})` : card.name,
  };
}

// Sohbetten gelen sepete ekleme istekleri (karar 6): widget eklemez, ilgili kartı onay kartı yapar.
function cartRequestsOf(actions: WidgetAction[]): CartRequest[] {
  return actions.flatMap((action) =>
    action.type === 'add_to_cart' ? [{ product_id: action.product_id, quantity: action.quantity }] : [],
  );
}

export default WidgetChat;
