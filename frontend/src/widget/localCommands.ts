import type { Dispatch, SetStateAction } from 'react';
import { cartSummaryText } from './cart/summaryText';
import type { CartAdapter, CartLine } from './cart/types';
import { matchChoice, ordinalIn, parseCommand, wordsOf, type Command } from './commands';
import type { FavoritesAdapter } from './favorites/types';
import type { CommandReply } from './flows/CheckoutCard';
import { CART_LOCKED_TEXT } from './flows/texts';
import { navigation } from './flows/navigation';
import type { Flows } from './flows/useFlows';
import type { CartAddState, ProductCard, WidgetMessage } from './types';

// Widget'ın kendi işi olan yazılı / sesli komutlar (2026-11-23 gece): sipariş akışı (useFlows.command), favoriler,
// geçmiş, sepet satırı (çıkar, adet), son eklemeyi geri al, sepet sayfası. Backend'e ve modele gitmez. Komut değilse
// null: metin her zamanki gibi backend'e gider (ürün arama, sepete ekleme, sepeti gösterme, siparişi başlatma).

export type LocalDeps = {
  flows: Flows;
  cart: CartAdapter | null;
  favorites: FavoritesAdapter | null;
  messages: WidgetMessage[];
  setMessages: Dispatch<SetStateAction<WidgetMessage[]>>;
  newId: () => string;
  // Müşterinin en son seçim yaptığı kart (bizim ürün kimliği).
  focusId: number | null;
  setFavoriteIds: Dispatch<SetStateAction<Set<string>>>;
  showHistory: () => void;
  bumpCart: () => void;
  undoCartAdd: (state: CartAddState) => Promise<string | null>;
  // Gece işi S: sepet kilitli (ödeme seçildi): satır / adet / geri al komutları not verir, sepete istek gitmez.
  cartLocked?: boolean;
};

// Sepet komutlarında ürün adı dışındaki sözler.
const CART_WORDS = ['sepet', 'cikar', 'sil', 'kaldir', 'adet', 'tane', 'yap', 'olsun', 'artir', 'arttir', 'azalt', 'eksilt',
  'dusur', 'daha', 'fazla', 'urun', 'bunu', 'onu', 'sunu', 'bir', 'iki', 'uc', 'dort', 'bes', 'ayarla', 'lutfen'];

export async function runLocalCommand(text: string, wantSpeech: boolean, deps: LocalDeps): Promise<CommandReply | null> {
  const flowResult = await deps.flows.command(text, wantSpeech);
  if (flowResult) return flowResult;

  const command = parseCommand(text);
  if (!command) return null;

  switch (command.type) {
    case 'history':
      deps.showHistory();
      return { reply: 'Önceki sohbetlerin aşağıda; birini seçip devam edebilirsin.' };
    case 'favorites':
      return showFavorites(deps);
    case 'favoriteAdd':
    case 'favoriteRemove':
      return changeFavorite(text, command.type === 'favoriteAdd', deps);
    case 'cartRemove':
    case 'cartQuantity':
      if (deps.cartLocked && deps.cart) return { reply: CART_LOCKED_TEXT };
      return deps.cart ? changeCartLine(text, command, deps.cart, deps) : null;
    case 'undoAdd':
      if (deps.cartLocked) return { reply: CART_LOCKED_TEXT };
      return undoLastAdd(deps);
    case 'goCart': {
      const url = deps.cart?.cartUrl() ?? null;
      if (!url) return { reply: 'Sepet sayfası bu mağazada bilinmiyor; "sepeti göster" diyebilirsin.' };
      navigation.go(url);
      return { reply: 'Sepet sayfasını açıyorum.' };
    }
    default:
      return null;
  }
}

async function showFavorites(deps: LocalDeps): Promise<CommandReply> {
  const adapter = deps.favorites;
  if (!adapter) return { reply: 'Favoriler bu mağazada kullanılamıyor.' };
  if (!adapter.available()) {
    deps.flows.requireLogin('Favorilerini görmek için giriş yapmalısın.');
    return { reply: null, speech: 'Favoriler için giriş yapmalısın. Güvenliğin için giriş bilgilerini elle yaz.' };
  }

  deps.setMessages((prev) => [...prev, { id: deps.newId(), role: 'assistant', content: 'Favorilerin:', favorites: true }]);
  const list = await adapter.list().catch(() => null);
  const known = knownNames(deps.messages);
  const names = (list ?? []).map((item) => item.name ?? known[item.productId] ?? `Ürün ${item.productId}`);

  return {
    reply: null,
    speech: list === null ? 'Favorilerin şu an okunamadı.' : names.length === 0 ? 'Favori listen boş.' : `Favorilerinde ${names.length} ürün var: ${names.slice(0, 3).join(', ')}${names.length > 3 ? ' ve diğerleri' : ''}.`,
  };
}

async function changeFavorite(text: string, add: boolean, deps: LocalDeps): Promise<CommandReply> {
  const adapter = deps.favorites;
  if (!adapter) return { reply: 'Favoriler bu mağazada kullanılamıyor.' };
  if (!adapter.available()) {
    deps.flows.requireLogin('Favorilere eklemek için giriş yapmalısın.');
    return { reply: null, speech: 'Favoriler için giriş yapmalısın. Güvenliğin için giriş bilgilerini elle yaz.' };
  }

  const card = focusedCard(text, deps);
  if (!card?.external_id) {
    return { reply: `Hangi ürünü favorilerine ${add ? 'ekleyeyim' : 'çıkarayım'}? Ürünü göster ya da "ikincisini favorilere ekle" de.` };
  }

  const result = add ? await adapter.add(card.external_id) : await adapter.remove(card.external_id);
  if (!result.ok) return { reply: result.message };

  const id = card.external_id;
  deps.setFavoriteIds((prev) => {
    const next = new Set(prev);
    if (add) next.add(id);
    else next.delete(id);
    return next;
  });

  return { reply: add ? `${card.name} favorilerine eklendi.` : `${card.name} favorilerinden çıkarıldı.` };
}

async function changeCartLine(text: string, command: Extract<Command, { type: 'cartRemove' | 'cartQuantity' }>, cart: CartAdapter, deps: LocalDeps): Promise<CommandReply | null> {
  const contents = await cart.getContents().catch(() => null);
  if (!contents) return { reply: 'Sepet şu an okunamadı.' };
  const lines = contents.lines.filter((line) => line.role === 'item');
  if (lines.length === 0) return { reply: 'Sepetin boş.' };

  const line = pickLine(text, lines);
  if (!line) {
    const list = lines.map((item, i) => `${i + 1}) ${item.title}${item.variantName ? ` (${item.variantName})` : ''}`).join(' ');
    return { reply: `Hangisini? ${list}` };
  }
  const name = `${line.title}${line.variantName ? ` (${line.variantName})` : ''}`;

  if (command.type === 'cartRemove') {
    const result = await cart.removeLine(line.productId, line.variantId);
    if (!result.ok) return { reply: result.message };
    deps.bumpCart();
    const after = await cart.getContents().catch(() => null);
    return { reply: `Sepetten çıkarıldı: ${name}.${after ? ` ${cartSummaryText(after)}` : ''}` };
  }

  const quantity = command.quantity === 'up' ? line.quantity + line.step : command.quantity === 'down' ? line.quantity - line.step : command.quantity;
  if (quantity < line.min) return { reply: `${name} en az ${line.min} adet olabilir; çıkarmak için "sepetten çıkar" de.` };
  if (line.max !== null && quantity > line.max) return { reply: `${name} en fazla ${line.max} adet olabilir.` };

  const result = await cart.setQuantity(line.productId, line.variantId, quantity);
  if (!result.ok) return { reply: result.message };
  deps.bumpCart();
  const after = await cart.getContents().catch(() => null);
  return { reply: `${name} adedi ${quantity} oldu.${after ? ` ${cartSummaryText(after)}` : ''}` };
}

// Sepet satırı: ürün adı / sırası; tek satırlık sepette ad gerekmez.
function pickLine(text: string, lines: CartLine[]): CartLine | null {
  const rest = wordsOf(text).filter((word) => !CART_WORDS.some((cartWord) => word.startsWith(cartWord)) && !/^\d+$/.test(word));
  const ordinal = ordinalIn(text);
  if (ordinal !== null) return ordinal === -1 ? lines[lines.length - 1] : (lines[ordinal] ?? null);
  if (rest.length > 0) {
    const index = matchChoice(rest.join(' '), lines.map((line) => [line.title, line.variantName]));
    if (index !== null) return lines[index];
  }
  return lines.length === 1 ? lines[0] : null;
}

async function undoLastAdd(deps: LocalDeps): Promise<CommandReply> {
  const last = [...deps.messages].reverse().find((m) => m.cartAdd?.status === 'added');
  if (!last?.cartAdd) return { reply: 'Geri alınacak bir ekleme yok.' };
  const error = await deps.undoCartAdd(last.cartAdd);
  return { reply: error ?? 'Son ekleme geri alındı.' };
}

// Komutun hedef kartı: son çok kartlı listede sıra sözü ("ikincisini") > müşterinin seçim yaptığı kart > son tek kartlı
// cevap.
export function focusedCard(text: string, deps: Pick<LocalDeps, 'messages' | 'focusId'>): ProductCard | null {
  const withProducts = deps.messages.filter((m) => m.role === 'assistant' && (m.products?.length ?? 0) > 0);
  const list = [...withProducts].reverse().find((m) => (m.products?.length ?? 0) > 1)?.products ?? [];
  const ordinal = ordinalIn(text);
  if (ordinal !== null && list.length > 0) return ordinal === -1 ? list[list.length - 1] : (list[ordinal] ?? null);

  if (deps.focusId !== null) {
    for (const message of [...withProducts].reverse()) {
      const card = message.products?.find((product) => product.id === deps.focusId);
      if (card) return card;
    }
  }

  const last = withProducts[withProducts.length - 1];
  return last?.products?.length === 1 ? last.products[0] : null;
}

// Sohbette gösterilmiş kartların adları (favori listesinde ad yoksa).
export function knownNames(messages: WidgetMessage[]): Record<string, string> {
  const names: Record<string, string> = {};
  for (const message of messages) {
    for (const product of message.products ?? []) {
      if (product.external_id) names[product.external_id] = product.name;
    }
  }
  return names;
}
