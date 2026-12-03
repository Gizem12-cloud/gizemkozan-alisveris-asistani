<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Event;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ChatTools
{
    // Katalog kapsamı: null = sitenin kataloğu (store_id boş, /api/chat), dolu = o mağazanın kataloğu (widget).
    // Kategori/ürün okuyan her sorgu categories()/products() üzerinden geçer (risk i: mağazalar arası karışma).
    private ?int $storeId = null;

    // Kapsamdaki aktif kategori ağacı, kelime düzeyinde eşleştirme için (istek başına bir kez kurulur).
    private ?CategoryIndex $categoryIndex = null;

    public function forStore(?Store $store): static
    {
        $this->storeId = $store?->id;
        $this->categoryIndex = null;

        return $this;
    }

    // Gece işi 7c-1 (2026-12-01): art arda "sonuç yok" cevabında önerilecek kategoriler — stoklu aktif ürünü en çok olan
    // yaprak kategoriler (en çok $limit); cinsiyet biliniyorsa o cinsiyete uyanlar. Etiket: kategorinin adı (cinsiyet
    // bilinmiyorsa ve yaprak bir cinsiyete aitse önüne cinsiyet sözü: "Kadın Gömlek"). Mağaza kapsamı scopeToStore'dan.
    /** @return list<string> */
    public function popularLeafCategoryLabels(?string $gender, int $limit = 4): array
    {
        $index = $this->categoryIndex();
        $categories = $this->categories()->where('is_active', true)->get(['id', 'name', 'parent_id']);
        $parents = array_flip(array_filter($categories->pluck('parent_id')->all()));
        $leaves = $categories->filter(fn (Category $category) => ! isset($parents[$category->id]));
        if ($gender !== null) {
            $fitting = $leaves->filter(fn (Category $category) => $index->genderMatches($index->has($category->id) ? $index->genderOf($category->id) : null, $gender));
            $leaves = $fitting->isNotEmpty() ? $fitting : $leaves;
        }

        $counts = $this->products()->where('is_active', true)->where('stock', '>', 0)
            ->whereIn('category_id', $leaves->pluck('id')->all())
            ->selectRaw('category_id, count(*) as total')->groupBy('category_id')
            ->orderByDesc('total')->orderBy('category_id')
            ->pluck('total', 'category_id')->all();

        $labels = [];
        foreach (array_keys($counts) as $id) {
            $category = $leaves->firstWhere('id', $id);
            $own = $index->has($id) ? $index->genderOf($id) : null;
            $name = $index->has($id) ? ($index->strippedName($id) ?: $category->name) : $category->name;
            $label = $gender === null && $own !== null && $own !== CategoryIndex::UNISEX ? trim($index->genderDisplay($own).' '.$name) : $name;
            $labels[$label] = true;
            if (count($labels) >= $limit) {
                break;
            }
        }

        return array_keys($labels);
    }

    private function categoryIndex(): CategoryIndex
    {
        return $this->categoryIndex ??= new CategoryIndex(
            $this->categories()->where('is_active', true)->get(['id', 'name', 'parent_id'])
        );
    }

    private function categories(): Builder
    {
        return $this->scopeToStore(Category::query());
    }

    private function products(): Builder
    {
        return $this->scopeToStore(Product::query());
    }

    private function scopeToStore(Builder $query): Builder
    {
        return $this->storeId === null
            ? $query->whereNull('store_id')
            : $query->where('store_id', $this->storeId);
    }

    // Kapsamdaki aktif yaprak kategoriler: [id => "Kadın > Üst Giyim > Gömlek"], yola göre sıralı.
    // Yol platformdan bağımsız, kategori ağacından (parent_id) üretilir; slug'a güvenilmez
    // (T-Soft'ta anlamsız: ornek-kategori-1-1-2). Tek sorgu, ağaç bellekte yürünür.
    private function leafCategoryPaths(): array
    {
        $all = $this->categories()->get(['id', 'name', 'parent_id', 'is_active'])->keyBy('id');
        $parentIds = $all->pluck('parent_id')->filter()->flip();
        $paths = [];

        foreach ($all as $category) {
            // Eskisiyle aynı yaprak tanımı: hiç alt kategorisi olmayan (pasif alt kategori de sayılır).
            if (! $category->is_active || $parentIds->has($category->id)) {
                continue;
            }

            $names = [];
            $seen = [];
            $current = $category;

            while ($current !== null && ! isset($seen[$current->id])) { // bozuk veride döngüye karşı
                $seen[$current->id] = true;
                array_unshift($names, $current->name);
                $current = $current->parent_id !== null ? $all->get($current->parent_id) : null;
            }

            $paths[$category->id] = implode(' > ', $names);
        }

        asort($paths);

        return $paths;
    }

    public function definitions(): array
    {
        $categories = collect($this->leafCategoryPaths())
            ->map(fn (string $path, int $id) => "{$id}: {$path}")
            ->implode(', ');

        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'search_products',
                    'description' => 'Ürün kataloğunda arama yapar. Sadece bu aracın döndürdüğü ürünler önerilebilir.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'category_id' => [
                                'type' => 'integer',
                                'description' => "Kategori kimliği. Yalnızca şu değerlerden birini kullan: {$categories}",
                            ],
                            'query' => ['type' => 'string', 'description' => 'Ürün adı veya açıklamasında aranacak kelime'],
                            'brand' => ['type' => 'string', 'description' => 'Marka filtresi'],
                            'color' => ['type' => 'string', 'description' => 'Renk filtresi'],
                            'min_price' => ['type' => 'number', 'description' => 'Minimum fiyat (TL)'],
                            'max_price' => ['type' => 'number', 'description' => 'Maksimum fiyat (TL)'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'list_categories',
                    'description' => 'Kategori listesini getirir. "parent" verilmezse ana kategorileri, verilirse o kategorinin alt kategorilerini döndürür. Kullanıcı bir kategoriden bahsettiğinde ürün aramadan ÖNCE bu tool çağrılmalı.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'parent' => ['type' => 'string', 'description' => 'Alt kategorileri istenen üst kategori adı (boş bırakılırsa ana kategoriler döner)'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_product',
                    'description' => 'Belirli bir ürünün tüm detaylarını (fiyat, açıklama, stok) product_id ile getirir.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'product_id' => ['type' => 'integer', 'description' => 'Ürünün ID numarası'],
                        ],
                        'required' => ['product_id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'check_stock',
                    'description' => 'Belirli bir ürünün şu anki stok durumunu kontrol eder.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'product_id' => ['type' => 'integer', 'description' => 'Ürünün ID numarası'],
                        ],
                        'required' => ['product_id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_cart',
                    'description' => 'Kullanıcının sepetindeki ürünleri ve toplam tutarı getirir.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => new \stdClass,
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'add_to_cart',
                    'description' => 'Belirtilen ürünü, istenen adette kullanıcının sepetine ekler.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'product_id' => ['type' => 'integer', 'description' => 'Sepete eklenecek ürünün ID numarası'],
                            'quantity' => ['type' => 'integer', 'description' => 'Eklenecek adet (belirtilmezse 1 kabul edilir)'],
                        ],
                        'required' => ['product_id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'remove_from_cart',
                    'description' => 'Belirtilen ürünü kullanıcının sepetinden tamamen çıkarır.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'product_id' => ['type' => 'integer', 'description' => 'Sepetten çıkarılacak ürünün ID numarası'],
                        ],
                        'required' => ['product_id'],
                    ],
                ],
            ],
        ];
    }

    public function execute(string $name, array $arguments, ?User $user = null): array
    {
        return match ($name) {
            'search_products' => $this->searchProducts($arguments, $user),
            'list_categories' => $this->listCategories($arguments),
            'get_product' => $this->getProduct($arguments, $user),
            'check_stock' => $this->checkStock($arguments),
            'get_cart' => $this->getCart($user),
            'add_to_cart' => $this->addToCart($arguments, $user),
            'remove_from_cart' => $this->removeFromCart($arguments, $user),
            default => ['error' => "Bilinmeyen tool: {$name}"],
        };
    }

    // Widget yolunda tarayıcıda (müşterinin oturumunda) çalışan araçlar; sunucu sepetine dokunmaz.
    public const BROWSER_TOOLS = ['get_cart', 'add_to_cart', 'remove_from_cart'];

    private const MAX_ACTION_QUANTITY = 10;

    // Tarayıcı aracını aksiyona çevirir: ['action' => array|null, 'reply' => string, 'card' => ?array].
    // Ürün ID'si modelin serbest metninden gelir; sadece bu sohbette gösterilen ($allowedIds) aktif ürünler kabul edilir.
    // 06: widget sepete kendisi eklemez — add_to_cart'ta ürünün kartı (onay kartı) döner, müşteri karttaki butona
    // basar (karar 6); remove_from_cart tarayıcıda çalıştırılmaz, widget sepet bağlantısı gösterir. Cevaplar
    // yapılmamış bir işi yapılmış gibi anlatmaz.
    public function browserAction(string $name, array $arguments, array $allowedIds): array
    {
        if ($name === 'get_cart') {
            return ['action' => ['type' => 'get_cart'], 'reply' => 'Sepetini kontrol ediyorum.'];
        }

        $productId = filter_var($arguments['product_id'] ?? null, FILTER_VALIDATE_INT);
        $product = $productId !== false && in_array($productId, array_map('intval', $allowedIds), true)
            ? $this->products()->where('is_active', true)->find($productId)
            : null;

        if (! $product) {
            return ['action' => null, 'reply' => 'Bu ürünü bu sohbette göstermedim.'];
        }

        if ($name === 'remove_from_cart') {
            return [
                'action' => ['type' => 'remove_from_cart', 'product_id' => $product->id],
                'reply' => 'Sepetten ürün çıkarmayı sepet sayfasından yapabilirsin.',
            ];
        }

        // 7c-2: fiyatı bayi girişine bağlı ürün sohbetten sepete eklenmez.
        if ($product->price_requires_login) {
            return ['action' => null, 'reply' => self::PRICE_REQUIRES_LOGIN_REPLY];
        }

        // G3: satışa kapalı ürün sepete eklenmez.
        if ($product->not_for_sale) {
            return ['action' => null, 'reply' => self::NOT_FOR_SALE_REPLY];
        }

        $quantity = filter_var($arguments['quantity'] ?? 1, FILTER_VALIDATE_INT);
        if ($quantity === false || $quantity < 1 || $quantity > self::MAX_ACTION_QUANTITY) {
            return ['action' => null, 'reply' => 'Sohbetten tek seferde 1 ile '.self::MAX_ACTION_QUANTITY.' adet arasında ekleyebilirim.'];
        }

        $product->load('category:id,name');

        // Tur 5b (karar K): seçimi ürün sayfasında yapılan ürünü kart eklemez, bağlantı verir; cevap da bunu söyler.
        $reply = $product->requires_product_page
            ? "{$product->name} için seçim ürün sayfasında yapılıyor; karttaki \"Ürün sayfasında seç\" bağlantısından sepetine ekleyebilirsin."
            : "{$product->name} aşağıda; seçimini yapıp \"Sepete ekle\"ye bastığında sepetine eklenir.";

        return [
            'action' => ['type' => 'add_to_cart', 'product_id' => $product->id, 'variant_id' => null, 'quantity' => $quantity],
            'reply' => $reply,
            'card' => $this->productCard($product),
        ];
    }

    private function searchProducts(array $args, ?User $user): array
    {
        $hasFilter = collect(['query', 'category_id', 'brand', 'color', 'min_price', 'max_price'])
            ->contains(fn (string $key) => isset($args[$key]) && $args[$key] !== '');

        if (! $hasFilter) {
            return [
                'error' => 'Hangi kategoride veya ne tür bir ürün aradığını belirtir misin?',
                'products' => [],
            ];
        }

        if (! empty($args['category_id'])) {
            $categoryExists = $this->categories()
                ->whereKey($args['category_id'])
                ->where('is_active', true)
                ->exists();

            if (! $categoryExists) {
                return ['error' => 'Geçersiz kategori seçildi.', 'products' => []];
            }
        }

        // G2 (2026-12-01): kararlı sıra — kelime aramasında ilgililik puanı yok, ürün id'si artan (aynı soru hep aynı sıra).
        $products = $this->buildProductQuery($args)
            ->with($this->cardRelations())
            ->orderBy('id')
            ->limit(10)
            ->get(self::CARD_COLUMNS)
            ->map(fn (Product $product) => $this->productCard($product));

        // Mimari revizyon 4: modelin serbest metin sorgusu ("query") kelimeyle hiçbir ürüne uymadıysa mağazanın vektörlerinde
        // hibrit arama; diğer argümanlar (kategori, marka, renk, fiyat) yine süzgeç.
        if ($products->isEmpty() && ! empty($args['query']) && is_string($args['query']) && $this->storeId !== null) {
            $products = collect($this->semanticFallback($args));
        }

        if ($user) {
            Event::create([
                'user_id' => $user->id,
                'event' => 'search',
                'metadata' => [
                    'query' => $args['query'] ?? null,
                    'category_id' => $args['category_id'] ?? null,
                    'source' => 'chat',
                ],
            ]);
        }

        return ['products' => $products->all()];
    }

    private function semanticFallback(array $args): array
    {
        $store = Store::find($this->storeId);

        if ($store === null || ! config('services.ai.embeddings.enabled', true)
            || ! \App\Models\ProductEmbedding::acrossStores()->where('store_id', $store->id)->exists()) {
            return [];
        }

        try {
            $ranked = app(\App\Search\SemanticProductSearch::class)->search($store, $args['query'], 30);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('search_products anlamsal yedeği yapılamadı: '.$e->getMessage());

            return [];
        }

        $floor = (float) config('services.ai.embeddings.min_similarity_keyword');
        $ids = array_column(array_filter($ranked, fn (array $row) => $row['similarity'] >= $floor), 'product_id');
        $allowed = $ids === [] ? [] : $this->buildProductQuery(array_diff_key($args, ['query' => true]))->whereIn('id', $ids)->pluck('id')->all();

        return array_slice($this->productCardsInOrder(array_values(array_intersect($ids, $allowed))), 0, 10);
    }

    // Kayıtlı ürün ID'lerinden, search_products ile aynı alanlarda ürün kartları: [id => kart].
    // Sadece aktif ürünler; fiyat ve stok bugünkü değer.
    public function productCardsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->products()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->with($this->cardRelations())
            ->get(self::CARD_COLUMNS)
            ->mapWithKeys(fn (Product $product) => [$product->id => $this->productCard($product)])
            ->all();
    }

    // store_id: stockQuantityKnown() ve sepet alanları için; external_id: tarayıcıdaki sepet isteği için;
    // image_url, page_url, requires_product_page: mağaza kartının fotoğrafı ve ürün sayfası (06 Tur 5b).
    private const CARD_COLUMNS = ['id', 'store_id', 'external_id', 'category_id', 'name', 'brand', 'color', 'price', 'stock',
        'image_url', 'page_url', 'requires_product_page', 'price_requires_login', 'discount_price', 'not_for_sale'];

    // Kartın ilişkileri; varyantlar kayıt sırasıyla (değerlerin gösterim sırasını widget belirler).
    private function cardRelations(): array
    {
        return ['category:id,name', 'variants' => fn ($query) => $query->orderBy('id')];
    }

    // Ürün kartı (sohbet cevabı, geçmiş, widget sistem prompt'u). stock_quantity_known false ise stok
    // sadece var/yok demektir; arayüz adet göstermez.
    private function productCard(Product $product): array
    {
        return [
            'id' => $product->id,
            'category_id' => $product->category_id,
            'category' => $product->category?->name,
            'name' => $product->name,
            'brand' => $product->brand,
            'color' => $product->color,
            'price' => self::cardPrice($product),
            'stock' => $product->stock,
            'stock_quantity_known' => $product->stockQuantityKnown(),
        ] + (($discount = self::discountFor(self::cardPrice($product), $product->discount_price)) !== null ? ['discount_price' => $discount] : [])
            + $this->cartFields($product);
    }

    // Gece işi 7c-2: mağaza ürününde fiyatı bayi girişine bağlıysa ya da 0 / boşsa kartta fiyat yok (null); "0,00 TL"
    // yazılmaz. Site kartı (store_id null) değişmez.
    public const PRICE_REQUIRES_LOGIN_REPLY = 'Bu ürünün fiyatı bayi girişiyle görünüyor; sohbetten sepete eklenemiyor.';

    // Gün işi G3: satışa kapalı ürün (kartta fiyat ve "Sepete ekle" yok).
    public const NOT_FOR_SALE_REPLY = 'Bu ürün şu an satışta değil; sepete eklenemiyor.';

    private static function cardPrice(Product $product): mixed
    {
        if ($product->store_id === null) {
            return $product->price;
        }

        return $product->price_requires_login || $product->not_for_sale || (float) $product->price <= 0 ? null : $product->price;
    }

    // G3: geçerli indirimli fiyat — liste fiyatından düşükse; fiyatı gösterilmeyen üründe yok.
    private static function discountFor(mixed $listPrice, mixed $discount): mixed
    {
        return $listPrice !== null && $discount !== null && (float) $discount > 0 && (float) $discount < (float) $listPrice - 0.005 ? $discount : null;
    }

    // G3: kartın geçerli fiyatı (indirimli varsa o) — fiyat süzgeci, "en ucuzu / en pahalısı", modele giden liste.
    public static function effectivePrice(array $card): mixed
    {
        return $card['discount_price'] ?? $card['price'] ?? null;
    }

    // 06: mağaza ürününde tarayıcıdaki sepete ekleme için platformdaki kimlikler ve varyantlar (id = platformun
    // varyant kimliği). Site kartı değişmez (/api/chat ve React sitesi). Varyantın kendi fiyatı yoksa ürünün fiyatı.
    // Tur 5b: fotoğraf, ürün sayfası (mağaza içindeki göreli yol) ve seçimin ürün sayfasında yapılması gerekip
    // gerekmediği; json mağazada fotoğraf ve sayfa yok (null). Modele giden ürün listesi bu alanları almaz.
    private function cartFields(Product $product): array
    {
        if ($product->store_id === null) {
            return [];
        }

        // Kart sorgusunda yüklenmediyse (get_product, sepet aksiyonu) aynı sırayla yüklenir.
        $product->loadMissing(['variants' => fn ($query) => $query->orderBy('id')]);

        return [
            'external_id' => $product->external_id,
            'variants' => $product->variants->map(function (ProductVariant $variant) use ($product) {
                $price = $product->price_requires_login || $product->not_for_sale ? null : ($variant->price ?? self::cardPrice($product));
                // G3: varyantın kendi indirimi; kendi fiyatı yoksa ürünün indirimi.
                $discount = self::discountFor($price, $variant->discount_price ?? ($variant->price === null ? $product->discount_price : null));

                return ['id' => $variant->external_id, 'options' => $variant->options, 'in_stock' => $variant->in_stock, 'price' => $price]
                    + ($discount !== null ? ['discount_price' => $discount] : []);
            })->values()->all(),
            'image_url' => $product->image_url,
            'url' => $product->page_url,
            'requires_product_page' => (bool) $product->requires_product_page,
        ] + ($product->price_requires_login ? ['price_requires_login' => true] : [])
            + ($product->not_for_sale ? ['not_for_sale' => true] : []);
    }

    // 06 karar 2: renk (sohbetin state'inden) stokta olan bir varyantın seçenek değerine eşleşirse kart o değerle
    // hazır seçili gelir: preselected = [seçenek adı => katalogdaki değer]. Seçenek adına bakılmaz (platformdan
    // bağımsız); değer büyük/küçük ve Türkçe harf duyarsız, tam eşitlikle karşılaştırılır. Eşleşme yoksa kart aynen döner.
    public function preselectColor(array $cards, ?string $color): array
    {
        if ($color === null || trim($color) === '') {
            return $cards;
        }

        $target = TurkishText::normalize(trim($color));

        return array_map(function (array $card) use ($target) {
            $preselected = [];

            foreach ($card['variants'] ?? [] as $variant) {
                if (($variant['in_stock'] ?? false) !== true) {
                    continue;
                }

                foreach ($variant['options'] ?? [] as $option) {
                    $name = (string) ($option['name'] ?? '');
                    $value = (string) ($option['value'] ?? '');

                    if (! isset($preselected[$name]) && TurkishText::normalize($value) === $target) {
                        $preselected[$name] = $value;
                    }
                }
            }

            // Kartta mesajdan gelen bir seçim varsa (Tur 7: "M alayım") o kalır; hafızadaki renk sadece eksik seçeneği doldurur.
            return $preselected === [] ? $card : [...$card, 'preselected' => [...$preselected, ...($card['preselected'] ?? [])]];
        }, $cards);
    }

    // --- 06 Tur 7: sohbetten sepete ekleme (karar F, karar 6) ---

    // Sepete ekleme niyeti: null (niyet yok) ya da ['explicit' => bool, 'quantity' => ?int]. explicit: "sepet" +
    // ekle/at/koy, "sipariş ver" ya da gösterici + "al" ailesi; tek başına "al" ailesi zayıftır (mesajda ürün
    // araması varsa arama sürer — controller). Olumsuz istek niyet değil. Adet sadece "tane"/"adet"ten önceki sayı.
    public function addToCartIntent(string $message): ?array
    {
        $words = $this->messageWords($message);

        if (array_intersect($words, AddToCartWords::NEGATIONS) !== [] || $this->adviceInWords($words)) {
            return null;
        }

        // Favori / alışveriş listesine ekleme sepete ekleme değil (widget kendisi yapar).
        if ($this->anyStartsWith($words, AddToCartWords::NOT_CART_TARGETS)) {
            return null;
        }

        $hasCart = $this->anyStartsWith($words, ['sepet']);
        // 2026-11-23 gece: "siyah renk small beden ekle" — "ekle" emri tek başına da açık istek (sesli komut); edilgen
        // ve geçmiş zaman ("en son eklenen ürünler", "ekledim ama") değil.
        $addVerb = array_filter($words, fn (string $word) => str_starts_with($word, 'ekle')
            && ! str_starts_with($word, 'eklen') && ! str_starts_with($word, 'ekledi') && ! str_starts_with($word, 'eklemis')) !== [];
        $putsInCart = $addVerb || ($hasCart && array_intersect($words, AddToCartWords::PUT_FORMS) !== []);
        // G7b: "sipariş ver" isteği; "vermeden", "verdim", "veremiyorum", "vermedim" gibi biçimler istek değil (CheckoutIntent'in
        // dışlamalarıyla aynı: -madan / -meden, geçmiş zaman, yapamama, olumsuz).
        $orders = in_array('siparis', $words, true) && array_filter($words, fn (string $word) => str_starts_with($word, 'ver')
            && preg_match('/^ver(?:meden|madan|d[iu]|m[iu]s|emiyor|amiyor|emed|amad|miyor|med[iu]|meyecek|mez)/u', $word) !== 1) !== [];
        $buys = array_intersect($words, AddToCartWords::BUY_FORMS) !== [];

        if (! $putsInCart && ! $orders && ! $buys) {
            return null;
        }

        return [
            'explicit' => $putsInCart || $orders || array_intersect($words, AddToCartWords::POINTERS) !== [],
            'quantity' => $this->spokenQuantity($words),
        ];
    }

    // Tavsiye sorusu ("sence ürün 1 i alayım mı"): sepete ekleme isteği değil; controller adı gösterilen bir karta
    // uyuyorsa o kartı kendisi gösterir (model ürün seçmez).
    public function isAdviceQuestion(string $message): bool
    {
        return $this->adviceInWords($this->messageWords($message));
    }

    // Tavsiye sorusu: "sence", "acaba"… ya da birinci şahıs alma/ekleme biçiminden hemen sonra soru eki ("alayım mı").
    private function adviceInWords(array $words): bool
    {
        if (array_intersect($words, AddToCartWords::ADVICE_WORDS) !== []) {
            return true;
        }

        foreach ($words as $index => $word) {
            if (in_array($word, AddToCartWords::FIRST_PERSON_FORMS, true)
                && in_array($words[$index + 1] ?? null, AddToCartWords::QUESTION_PARTICLES, true)) {
                return true;
            }
        }

        return false;
    }

    // "sepetten çıkar / sil / kaldır": widget sepet listesini açar, müşteri × ile çıkarır (Tur 8, karar E).
    public function matchCartRemoveIntent(string $message): bool
    {
        $words = $this->messageWords($message);

        return $this->anyStartsWith($words, ['sepet']) && $this->anyStartsWith($words, ['cikar', 'sil', 'kaldir']);
    }

    // Mesajda ürün araması var mı (kategori, cinsiyet, marka, renk, fiyat): zayıf niyette arama sürer.
    public function hasCatalogSignal(array $filters): bool
    {
        return ($filters['category_candidates'] ?? []) !== []
            || ($filters['gender'] ?? null) !== null
            || ($filters['brand'] ?? null) !== null
            || ($filters['color'] ?? null) !== null
            || ($filters['min_price'] ?? null) !== null
            || ($filters['max_price'] ?? null) !== null;
    }

    // Controller'ın sepete ekleme dalına girip girmediği (eval de bunu ölçer): güçlü niyet ya da arama içermeyen zayıf niyet.
    public function routesToAddToCart(?array $intent, array $filters): bool
    {
        return $intent !== null && ($intent['explicit'] || ! $this->hasCatalogSignal($filters));
    }

    // Sayfadaki platform ürün kimliği → bu mağazanın aktif ürünü (bizim kimlik); yoksa null.
    public function productIdByExternalId(string $externalId): ?int
    {
        $id = $this->products()->where('is_active', true)->where('external_id', $externalId)->value('id');

        return $id !== null ? (int) $id : null;
    }

    // Kayıt sırasıyla kartlar (productCardsByIds sırayı korumaz).
    public function productCardsInOrder(array $ids): array
    {
        $cards = $this->productCardsByIds($ids);

        return array_values(array_filter(array_map(fn ($id) => $cards[$id] ?? null, $ids)));
    }

    // Gösterilen kartları mesajdaki tür/renk/markayla süzer ("montu sepete ekle"). Sinyal yoksa kartlar aynen döner.
    public function filterCardsBySignals(array $cards, array $filters): array
    {
        $categoryIds = [];
        foreach ($filters['category_candidates'] ?? [] as $candidate) {
            $category = $this->categories()->find($candidate['id']);
            if ($category) {
                array_push($categoryIds, $category->id, ...$category->descendantIds());
            }
        }

        $color = ($filters['color'] ?? null) !== null ? TurkishText::normalize((string) $filters['color']) : null;
        $brand = ($filters['brand'] ?? null) !== null ? TurkishText::normalize((string) $filters['brand']) : null;

        return array_values(array_filter($cards, function (array $card) use ($categoryIds, $color, $brand) {
            if ($categoryIds !== [] && ! in_array($card['category_id'], $categoryIds, true)) {
                return false;
            }

            if ($brand !== null && TurkishText::normalize((string) $card['brand']) !== $brand) {
                return false;
            }

            if ($color !== null && ! $this->cardHasValue($card, $color)) {
                return false;
            }

            return true;
        }));
    }

    // Mimari revizyon 4: anlamsal arama sonuçlarına mesajın yapılandırılmış süzgeçleri — renk / marka (filterCardsBySignals),
    // cinsiyet (kategori ağacından: aynı cinsiyet, unisex ya da cinsiyetsiz) ve fiyat aralığı.
    public function filterCardsByStructuredFilters(array $cards, array $filters): array
    {
        $cards = $this->filterCardsBySignals($cards, ['color' => $filters['color'] ?? null, 'brand' => $filters['brand'] ?? null]);
        $gender = $filters['gender'] ?? null;
        $index = $this->categoryIndex();

        return array_values(array_filter($cards, function (array $card) use ($filters, $gender, $index) {
            if ($gender !== null && $index->hasGenderNodes() && $card['category_id'] !== null
                && $index->has((int) $card['category_id']) && ! $index->fitsGender((int) $card['category_id'], $gender)) {
                return false;
            }
            $priced = ($filters['min_price'] ?? null) !== null || ($filters['max_price'] ?? null) !== null;
            // 7c-2: fiyatı olmayan kart (bayi girişi, 0 / boş; G3: satışa kapalı) fiyat süzgecine girmez. G3: geçerli fiyat.
            $price = self::effectivePrice($card);
            if ($priced && $price === null) {
                return false;
            }
            if (($filters['min_price'] ?? null) !== null && (float) $price < (float) $filters['min_price']) {
                return false;
            }
            if (($filters['max_price'] ?? null) !== null && (float) $price > (float) $filters['max_price']) {
                return false;
            }

            return true;
        }));
    }

    // Hedef ürün için sepete ekleme önerisi: App\Chat\ProductTalk (2026-11-23 gece; seçenekler metinden, eksik seçenek
    // sorusu, stokta olmayan kombinasyonda öneri).

    private function cardHasValue(array $card, string $normalizedValue): bool
    {
        if (TurkishText::normalize((string) ($card['color'] ?? '')) === $normalizedValue) {
            return true;
        }

        foreach ($card['variants'] ?? [] as $variant) {
            foreach ($variant['options'] ?? [] as $option) {
                if (TurkishText::normalize((string) $option['value']) === $normalizedValue && ($variant['in_stock'] ?? false)) {
                    return true;
                }
            }
        }

        return false;
    }

    // Normalize kelimeler; rakamlar da (adet, "13") dahil.
    private function messageWords(string $message): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', TurkishText::normalize($message), -1, PREG_SPLIT_NO_EMPTY);
    }

    private function anyStartsWith(array $words, array $prefixes): bool
    {
        foreach ($words as $word) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($word, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    // "iki tane", "3 adet": sayıdan hemen sonra "tane"/"adet" gelmeli ("42 numara" adet değil).
    private function spokenQuantity(array $words): ?int
    {
        foreach ($words as $index => $word) {
            if (! in_array($words[$index + 1] ?? null, AddToCartWords::QUANTITY_UNITS, true)) {
                continue;
            }

            if (ctype_digit($word)) {
                return (int) $word;
            }

            if (isset(AddToCartWords::NUMBER_WORDS[$word])) {
                return AddToCartWords::NUMBER_WORDS[$word];
            }
        }

        return null;
    }

    private function getProduct(array $args, ?User $user): array
    {
        if (empty($args['product_id'])) {
            return ['error' => 'product_id gerekli.'];
        }

        $product = $this->products()->where('is_active', true)->find($args['product_id']);

        if (! $product) {
            return ['error' => 'Ürün bulunamadı.'];
        }

        if ($user) {
            Event::create([
                'user_id' => $user->id,
                'event' => 'product_view',
                'metadata' => ['product_id' => $product->id, 'source' => 'chat'],
            ]);
        }

        $data = $product->toArray();

        return [
            'product' => array_intersect_key(
                $data,
                array_flip(['id', 'name', 'description', 'brand', 'color', 'price', 'stock'])
            ) + ['stock_quantity_known' => $product->stockQuantityKnown()] + $this->cartFields($product),
        ];
    }

    private function checkStock(array $args): array
    {
        if (empty($args['product_id'])) {
            return ['error' => 'product_id gerekli.'];
        }

        $product = $this->products()->where('is_active', true)->find($args['product_id']);

        if (! $product) {
            return ['error' => 'Ürün bulunamadı.'];
        }

        return [
            'product_id' => $product->id,
            'stock' => $product->stock,
            'in_stock' => $product->stock > 0,
            // Ürün kartlarıyla aynı kaynak (Product::stockQuantityKnown()); false ise adet söylenmez.
            'stock_quantity_known' => $product->stockQuantityKnown(),
        ];
    }

    private function getCart(?User $user): array
    {
        if (! $user) {
            return ['error' => 'Kullanıcı doğrulanamadı.'];
        }

        $cart = Cart::with('items.product')->where('user_id', $user->id)->first();

        if (! $cart || $cart->items->isEmpty()) {
            return ['items' => [], 'total' => 0];
        }

        $items = $cart->items->map(function ($item) {
            return [
                'product_id' => $item->product_id,
                'name' => $item->product->name,
                'quantity' => $item->quantity,
                'unit_price' => $item->product->price,
                'subtotal' => $item->quantity * $item->product->price,
            ];
        });

        return [
            'items' => $items->toArray(),
            'total' => $items->sum('subtotal'),
        ];
    }

    private function addToCart(array $args, ?User $user): array
    {
        if (! $user) {
            return ['error' => 'Kullanıcı doğrulanamadı.'];
        }

        if (empty($args['product_id'])) {
            return ['error' => 'product_id gerekli.'];
        }

        $product = $this->products()->where('is_active', true)->find($args['product_id']);

        if (! $product) {
            return ['error' => 'Ürün bulunamadı.'];
        }

        $quantity = $args['quantity'] ?? 1;

        $result = DB::transaction(function () use ($user, $product, $quantity) {
            $cart = Cart::where('user_id', $user->id)->lockForUpdate()->first();

            if (! $cart) {
                $cart = Cart::create(['user_id' => $user->id]);
            }

            $item = $cart->items()->where('product_id', $product->id)->first();
            $currentQuantity = $item ? $item->quantity : 0;

            if ($currentQuantity + $quantity > $product->stock) {
                return ['error' => true];
            }

            if ($item) {
                $item->increment('quantity', $quantity);
            } else {
                $cart->items()->create([
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                ]);
            }

            return ['error' => false];
        });

        if ($result['error']) {
            return ['error' => "Stokta yeterli ürün yok. Mevcut stok: {$product->stock}"];
        }

        Event::create([
            'user_id' => $user->id,
            'event' => 'add_to_cart',
            'metadata' => ['product_id' => $product->id, 'quantity' => $quantity, 'source' => 'chat'],
        ]);

        return ['message' => "{$product->name} sepete eklendi.", 'quantity' => $quantity];
    }

    private function removeFromCart(array $args, ?User $user): array
    {
        if (! $user) {
            return ['error' => 'Kullanıcı doğrulanamadı.'];
        }

        if (empty($args['product_id'])) {
            return ['error' => 'product_id gerekli.'];
        }

        $cart = Cart::where('user_id', $user->id)->first();

        if (! $cart) {
            return ['error' => 'Sepet bulunamadı.'];
        }

        $deleted = $cart->items()->where('product_id', $args['product_id'])->delete();

        if (! $deleted) {
            return ['error' => 'Bu ürün sepetinde yok.'];
        }

        Event::create([
            'user_id' => $user->id,
            'event' => 'remove_from_cart',
            'metadata' => ['product_id' => (int) $args['product_id'], 'source' => 'chat'],
        ]);

        return ['message' => 'Ürün sepetten çıkarıldı.'];
    }

    private function listCategories(array $args): array
    {
        if (empty($args['parent'])) {
            $categories = $this->categories()->whereNull('parent_id')
                ->where('is_active', true)
                ->get(['id', 'name']);

            return ['categories' => $categories->toArray(), 'is_leaf' => false];
        }

        $parentText = $this->normalizeTurkish((string) $args['parent']);

        $parent = $this->categories()->where('is_active', true)
    ->whereRaw("translate(lower(name), 'ığüşöç', 'igusoc') = ?", [$parentText])
    ->first()
    ?? $this->categories()->where('is_active', true)
        ->whereRaw("translate(lower(name), 'ığüşöç', 'igusoc') ilike ?", ['%'.$parentText.'%'])
        ->orderByRaw('length(name) asc')
        ->first();

        if (! $parent) {
            return ['error' => 'Kategori bulunamadı.'];
        }

        $children = $parent->children()->where('is_active', true)->get(['id', 'name']);

        if ($children->isEmpty()) {
            return ['category' => $parent->only(['id', 'name']), 'categories' => [], 'is_leaf' => true];
        }

        return ['category' => $parent->only(['id', 'name']), 'categories' => $children->toArray(), 'is_leaf' => false];
    }

    private function buildProductQuery(array $args): Builder
    {
        $query = $this->products()
            ->where('is_active', true)
            ->where('stock', '>', 0);

        if (! empty($args['category_id'])) {
            $category = $this->categories()->find($args['category_id']);
            // Kapsam dışı (başka mağazanın) kategori: hiç ürün dönmez.
            $categoryIds = $category ? [$category->id, ...$category->descendantIds()] : [];
            $query->whereIn('category_id', $categoryIds);
        }

        if (! empty($args['query'])) {
            $queryText = is_array($args['query']) ? implode(' ', array_filter($args['query'], 'is_string')) : (string) $args['query'];
            $search = $this->normalizeTurkish($queryText);
            $query->where(function ($q) use ($search) {
                $q->whereRaw("translate(lower(name), 'ığüşöç', 'igusoc') ilike ?", ['%'.$search.'%'])
                    ->orWhereRaw("translate(lower(description), 'ığüşöç', 'igusoc') ilike ?", ['%'.$search.'%']);
            });
        }
        if (! empty($args['brand'])) {
            $brandText = is_array($args['brand']) ? (string) ($args['brand'][0] ?? '') : (string) $args['brand'];
            if ($brandText !== '') {
                $query->where('brand', 'ilike', $brandText);
            }
        }

        if (! empty($args['color'])) {
            $colorText = is_array($args['color']) ? (string) ($args['color'][0] ?? '') : (string) $args['color'];
            if ($colorText !== '') {
                $query->where('color', 'ilike', $colorText);
            }
        }

        // G3: süzgeç geçerli fiyata bakar (indirimli fiyat liste fiyatından düşükse o).
        $effective = 'CASE WHEN discount_price IS NOT NULL AND discount_price > 0 AND discount_price < price THEN discount_price ELSE price END';
        if (! empty($args['min_price'])) {
            $query->whereRaw("{$effective} >= ?", [$args['min_price']]);
        }

        if (! empty($args['max_price'])) {
            $query->whereRaw("{$effective} <= ?", [$args['max_price']]);
        }

        // 7c-2: fiyat süzgecinde fiyatı gizli (bayi girişi) ve fiyatı 0 / boş mağaza ürünleri yer almaz; G3: satışa kapalılar da.
        if ((! empty($args['min_price']) || ! empty($args['max_price'])) && $this->storeId !== null) {
            $query->where('price', '>', 0)->where('price_requires_login', false)->where('not_for_sale', false);
        }

        return $query;
    }


    public function matchBrandExact(string $message): ?string
{
    $normalizedMessage = $this->normalizeTurkish($message);
    $brands = $this->products()->whereNotNull('brand')->distinct()->pluck('brand');

    foreach ($brands as $brand) {
        if (str_contains($normalizedMessage, $this->normalizeTurkish($brand))) {
            return $brand;
        }
    }

    return null;
}

public function matchBrandFuzzy(string $message): ?string
{
    $normalizedMessage = $this->normalizeTurkish($message);
    $brands = $this->products()->whereNotNull('brand')->distinct()->pluck('brand');
    $colors = $this->products()->whereNotNull('color')->distinct()->pluck('color')
        ->map(fn ($c) => $this->normalizeTurkish($c))->all();

    $bestBrand = null;
    $bestDistance = null;
    $messageNoApostrophe = str_replace("'", '', $normalizedMessage);

    foreach ($brands as $brand) {
        $normalizedBrand = $this->normalizeTurkish(str_replace("'", '', $brand));

        foreach (explode(' ', $messageNoApostrophe) as $word) {
            if (mb_strlen($word) < 4 || in_array($word, $colors, true)) {
                continue;
            }

            $distance = levenshtein($word, $normalizedBrand);
            $threshold = max(1, (int) floor(mb_strlen($normalizedBrand) / 3));

            if ($distance <= $threshold && ($bestDistance === null || $distance < $bestDistance)) {
                $bestDistance = $distance;
                $bestBrand = $brand;
            }
        }
    }

    return $bestBrand;
}



// Mesajdaki en özel kategorinin adı (list_categories tek ad istiyor). Birden fazla aday varsa en uzun
// ifadeyle eşleşen, eşitlikte en küçük id — kayıt sırasına bağlı değil.
public function matchCategory(string $message): ?string
{
    $index = $this->categoryIndex();
    $match = $index->match(TurkishText::words($message));
    $candidates = $index->candidates($match['matches']);

    if ($candidates === []) {
        return null;
    }

    $lengths = [];
    foreach ($match['matches'] as [, $length, $id]) {
        if (in_array($id, $candidates, true)) {
            $lengths[$id] = max($lengths[$id] ?? 0, $length);
        }
    }

    uksort($lengths, fn (int $a, int $b) => [$lengths[$b], $a] <=> [$lengths[$a], $b]);

    return $index->name(array_key_first($lengths));
}

// G1 (2026-12-01; SONRA K1): renk kelime İÇİNDE aranmaz — kategoriyle aynı kural: tam kelime + Türkçe ek atma
// (TurkishText::stems: "siyahı" → siyah, "moru" → mor); çok kelimeli renk ardışık kelimeler. Tamlama denetimi: renk yalnız
// iyelik / belirtme ekiyle (-ı/-i/-u/-ü, -sı…) bulunduysa ve hemen önünde ekisiz bir içerik kelimesi varsa ("el kremi",
// "yüz kremi") kelime belirtisiz isim tamlamasının başıdır, renk değil; önünde ilgi eki ("montun siyahı"), dolgu / gösterici
// ("bunlardan siyahı", "bu kremi") ya da hiçbir şey ("siyahı var mı") varsa renktir. Sıra kararlı: uzun ad önce, sonra ad.
public function matchColor(string $message): ?string
{
    $words = TurkishText::words($message);
    $wordStems = array_map(fn (string $word) => array_flip(TurkishText::stems($word)), $words);
    $colors = $this->products()->whereNotNull('color')->distinct()->pluck('color')->all();
    usort($colors, fn (string $a, string $b) => [mb_strlen($b), $a] <=> [mb_strlen($a), $b]);

    foreach ($colors as $color) {
        $colorWords = TurkishText::words($color);
        $length = count($colorWords);
        if ($length === 0) {
            continue;
        }

        for ($start = 0; $start + $length <= count($words); $start++) {
            foreach ($colorWords as $offset => $colorWord) {
                if (! isset($wordStems[$start + $offset][$colorWord])) {
                    continue 2;
                }
            }

            $head = $words[$start + $length - 1];
            if (! $this->isCompoundHead($words, $start, $head, $colorWords[$length - 1], $colorWords)) {
                return $color;
            }
        }
    }

    return null;
}

// matchColor'ın tamlama denetimi: renk kelimesi iyelik / belirtme ekli ve önündeki kelime ekisiz bir içerik kelimesi mi.
private function isCompoundHead(array $words, int $start, string $head, string $colorWord, array $colorWords): bool
{
    if ($head === $colorWord || ! preg_match('/[iu]$/u', $head) || $start === 0) {
        return false;
    }

    $previous = $words[$start - 1];
    $colorVocabulary = collect($this->products()->whereNotNull('color')->distinct()->pluck('color'))
        ->flatMap(fn (string $name) => TurkishText::words($name))->all();

    return ! \App\Search\ProductNameQuery::isFillerWord($previous)
        && ! preg_match('/(?:in|un)$/u', $previous)
        && array_intersect(TurkishText::stems($previous), $colorVocabulary) === [];
}

public function matchCartIntent(string $message): bool
{
    $normalized = $this->normalizeTurkish($message);

    if (! str_contains($normalized, 'sepet')) {
        return false;
    }

    // "sepete at / koy" sepete ekleme isteği, sepet sorusu değil (2026-11-23 gece).
    if ($this->addToCartIntent($message) !== null) {
        return false;
    }

    foreach (['ekle', 'cikar', 'sil', 'kaldir'] as $negative) {
        if (str_contains($normalized, $negative)) {
            return false;
        }
    }

    return true;
}

// Kategori (tür/grup) adayları kelime düzeyinde (Dilim 2 alanlar planı): tam kelime, Türkçe ek atma, çok
// kelimeli adlar ifade olarak, en özel düğüm. Cinsiyet kelimesi aday değil ayrı alan ('gender'); daraltmayı
// hafıza yapar.
public function extractFilters(string $message): array
{
    $index = $this->categoryIndex();
    $words = TurkishText::words($message);
    $match = $index->match($words);
    $candidateIds = $index->candidates($match['matches']);
    $categoryIsFuzzy = false;

    // Madde 9: yazım toleransı eşleşmeyen her kelimeye uygulanır — başka bir kelime eşleşmiş olsa da
    // ("pantalon kadın"); düzeltilmiş kelimelerle eşleştirme tekrarlanır.
    $corrections = $this->correctCategoryTypos($words, $match['consumed']);

    if ($corrections !== []) {
        $match = $index->match(array_replace($words, $corrections));
        $correctedIds = $index->candidates($match['matches']);
        $categoryIsFuzzy = $correctedIds !== [] && $correctedIds !== $candidateIds;
        $candidateIds = $correctedIds;
    }

    $categoryCandidates = $this->candidateRows($candidateIds);

    $brand = $this->matchBrandExactWord($message);
    $brandIsFuzzy = false;

    if ($brand === null) {
        $brand = $this->matchBrandFuzzyOsa($message, $categoryCandidates);
        $brandIsFuzzy = $brand !== null;
    }

    $price = $this->matchPrice($message);

    return [
        'category_candidates' => $categoryCandidates,
        'category_is_fuzzy' => $categoryIsFuzzy,
        'gender' => $match['gender'],
        'brand' => $brand,
        'brand_is_fuzzy' => $brandIsFuzzy,
        'color' => $this->matchColor($message),
        'min_price' => $price['min'],
        'max_price' => $price['max'],
    ];
}

// Yazım düzeltmesi olmadan mesajdaki kategori adayları.
public function resolveCategoryCandidates(string $message): array
{
    $index = $this->categoryIndex();

    return $this->candidateRows($index->candidates($index->match(TurkishText::words($message))['matches']));
}

private function candidateRows(array $ids): array
{
    $index = $this->categoryIndex();

    return array_map(fn (int $id) => ['id' => $id, 'name' => $index->name($id)], $ids);
}

// --- Madde 9: kategori yazım toleransı (mentor kararı, 2026-09-28) ---
// Sözlük kategori listesinin kendisi: kelime "gerçek Türkçe mi" diye değil, "bir kategori
// kelimesine yeterince yakın mı" diye bakılır. Gerçek bir kelime yanlışlıkla bir kategoriye
// kayarsa buraya eklenir — SADECE test çalıştırmasında yakalanan gerçek hatalar (normalize).
private const CATEGORY_TYPO_STOP_WORDS = [
    'kazik', // → Kazak
    'durak', // → Dudak
    'kumar', // → Kumaş
    'yasak', // → Ev & Yaşam ("&" adlarının her tarafı ayrı ad, Dilim 2 K3)
];

// Eşleşmede kullanılmamış (kategori ifadesi ya da cinsiyet olmayan) her kelime; marka, renk, fiyat,
// beden ya da bilinen bir kategori kelimesi değilse ve eşik içinde TEK bir kategori kelimesine yakınsa o
// kelimeyle değiştirilir. Dönüş: [kelime konumu => düzeltilmiş kelime].
private function correctCategoryTypos(array $words, array $consumed): array
{
    $categoryWords = $this->categoryIndex()->vocabulary();

    $exactWords = collect($this->products()->whereNotNull('brand')->distinct()->pluck('brand'))
        ->merge($this->products()->whereNotNull('color')->distinct()->pluck('color'))
        ->flatMap(fn (string $name) => $this->letterWords($name))
        ->merge($categoryWords)
        ->flip()
        ->all();

    $corrections = [];

    foreach ($words as $position => $token) {
        if (in_array($position, $consumed, true)
            || mb_strlen($token) <= 3
            || in_array($token, self::CATEGORY_TYPO_STOP_WORDS, true)
            || $this->isPriceOrSizeWord($token)
            || array_intersect_key(array_flip(TurkishText::stems($token)), $exactWords) !== []
        ) {
            continue;
        }

        $nearWords = array_values(array_filter(
            $categoryWords,
            fn (string $word) => $this->isCategoryTypo($token, $word)
        ));

        // Kural 4: iki veya daha fazla FARKLI kategori kelimesine yakınsa tahmin edilmez.
        // Aynı kelime birden fazla kategoride geçiyorsa (Kadın/Erkek "Tişört")
        // sözlükte tek kez yer alır — bu belirsizlik sayılmaz.
        if (count($nearWords) === 1) {
            $corrections[$position] = $nearWords[0];
        }
    }

    return $corrections;
}

// Eşik iki kelimeden kısa olanın uzunluğuna göre: 3 harf ve altı hiç yok; 4 harfte
// sadece bitişik harf yer değiştirmesi (mentor kuralından tek sapma — donmuş
// "emek" → "Etek" testi, bkz. STATE.md) ya da bir harfin yan yana tekrarı ("montt", Dilim 2 K4);
// 5-6 harfte OSA ≤ 1; 7 ve üstünde OSA ≤ 2.
private function isCategoryTypo(string $token, string $word): bool
{
    $minLength = min(mb_strlen($token), mb_strlen($word));

    if ($minLength <= 3) {
        return false;
    }

    if ($minLength === 4) {
        return $this->isSingleAdjacentTransposition($token, $word) || $this->isDoubledLetter($token, $word);
    }

    $maxDistance = $minLength <= 6 ? 1 : 2;

    if (abs(mb_strlen($token) - mb_strlen($word)) > $maxDistance) {
        return false;
    }

    return $this->osaDistance($token, $word) <= $maxDistance;
}

private function isPriceOrSizeWord(string $word): bool
{
    return preg_match($this->maxCuePattern(), $word) === 1
        || preg_match($this->minCuePattern(), $word) === 1
        || preg_match('/^(?:tl|lira\w*|civar\w*|numara\w*|beden\w*)$/u', $word) === 1
        || SpokenNumbers::isNumberWord($word);
}

// Normalize edilmiş, sadece harflerden oluşan kelimeler ("Ev & Yaşam" → ["ev", "yasam"]).
private function letterWords(string $text): array
{
    return preg_split('/[^\p{L}\p{M}]+/u', $this->normalizeTurkish($text), -1, PREG_SPLIT_NO_EMPTY);
}

public function matchBrandExactWord(string $message): ?string
{
    $normalizedMessage = str_replace("'", '', $this->normalizeTurkish($message));
    $words = preg_split('/\s+/', trim($normalizedMessage), -1, PREG_SPLIT_NO_EMPTY);

    $brands = $this->products()->whereNotNull('brand')->distinct()->pluck('brand');

    foreach ($brands as $brand) {
        $normalizedBrand = str_replace("'", '', $this->normalizeTurkish($brand));
        $brandWords = preg_split('/\s+/', trim($normalizedBrand), -1, PREG_SPLIT_NO_EMPTY);

        if (count($brandWords) > 1) {
            if ($this->containsConsecutiveWords($words, $brandWords)) {
                return $brand;
            }

            continue;
        }

        $brandWord = $brandWords[0] ?? '';

        if ($brandWord === 'mavi') {
            foreach ($words as $i => $word) {
                if ($word === 'mavi' && in_array($words[$i + 1] ?? null, ['jeans', 'marka'], true)) {
                    return $brand;
                }
            }

            continue;
        }

        if (in_array($brandWord, $words, true)) {
            return $brand;
        }
    }

    return null;
}

public function matchBrandFuzzyOsa(string $message, array $categoryCandidates = []): ?string
{
    $normalizedMessage = str_replace("'", '', $this->normalizeTurkish($message));
    $words = preg_split('/\s+/', trim($normalizedMessage), -1, PREG_SPLIT_NO_EMPTY);

    $brands = $this->products()->whereNotNull('brand')->distinct()->pluck('brand');
    $colors = $this->products()->whereNotNull('color')->distinct()->pluck('color')
        ->map(fn ($c) => $this->normalizeTurkish($c))->all();

    $categoryWords = collect($categoryCandidates)
        ->pluck('name')
        ->flatMap(fn ($name) => preg_split('/\s+/', trim($this->normalizeTurkish($name)), -1, PREG_SPLIT_NO_EMPTY))
        ->all();

    // Karar 3c: saf edit-mesafesiyle "gerçek Türkçe kelime" ile "yazım hatası"
    // ayırt edilemiyor (bkz. STATE.md). Bilinen, sözlükte olan çakışmalar geçici olarak elleniyor.
    $knownConflicts = ['zarar', 'nikel'];

    $bestBrand = null;
    $bestDistance = null;

    foreach ($brands as $brand) {
        $normalizedBrand = str_replace("'", '', $this->normalizeTurkish($brand));

        if (str_contains($normalizedBrand, ' ')) {
            continue; // çok kelimeli markalar bulanık eşleşmeye hiç girmiyor
        }

        foreach ($words as $word) {
            $wordLen = mb_strlen($word);

            if ($wordLen < 4
                || $word === $normalizedBrand
                || in_array($word, $colors, true)
                || in_array($word, $categoryWords, true)
                || in_array($word, $knownConflicts, true)
            ) {
                continue;
            }

            if ($wordLen === 4) {
                if (! $this->isSingleAdjacentTransposition($word, $normalizedBrand)) {
                    continue;
                }

                $distance = 1;
            } else {
                $distance = $this->osaDistance($word, $normalizedBrand);

                if ($distance > 1) {
                    continue;
                }
            }

            if ($bestDistance === null || $distance < $bestDistance) {
                $bestDistance = $distance;
                $bestBrand = $brand;
            }
        }
    }

    return $bestBrand;
}

private function containsConsecutiveWords(array $haystack, array $needle): bool
{
    $needleCount = count($needle);

    for ($i = 0; $i <= count($haystack) - $needleCount; $i++) {
        if (array_slice($haystack, $i, $needleCount) === $needle) {
            return true;
        }
    }

    return false;
}

private function isSingleAdjacentTransposition(string $a, string $b): bool
{
    if ($a === $b || mb_strlen($a) !== mb_strlen($b)) {
        return false;
    }

    $aChars = mb_str_split($a);
    $bChars = mb_str_split($b);
    $diffPositions = [];

    foreach ($aChars as $i => $char) {
        if ($char !== $bChars[$i]) {
            $diffPositions[] = $i;
        }
    }

    if (count($diffPositions) !== 2) {
        return false;
    }

    [$i, $j] = $diffPositions;

    return $j === $i + 1
        && $aChars[$i] === $bChars[$j]
        && $aChars[$j] === $bChars[$i];
}

// $token, $word'ün bir harfi yan yana iki kez yazılmış hali mi ("montt", "moont" → "mont")?
private function isDoubledLetter(string $token, string $word): bool
{
    $chars = mb_str_split($token);

    if (count($chars) !== mb_strlen($word) + 1) {
        return false;
    }

    for ($i = 1; $i < count($chars); $i++) {
        if ($chars[$i] === $chars[$i - 1] && mb_substr($token, 0, $i).mb_substr($token, $i + 1) === $word) {
            return true;
        }
    }

    return false;
}

private function osaDistance(string $a, string $b): int
{
    $aChars = mb_str_split($a);
    $bChars = mb_str_split($b);
    $m = count($aChars);
    $n = count($bChars);

    $d = [];
    for ($i = 0; $i <= $m; $i++) {
        $d[$i][0] = $i;
    }
    for ($j = 0; $j <= $n; $j++) {
        $d[0][$j] = $j;
    }

    for ($i = 1; $i <= $m; $i++) {
        for ($j = 1; $j <= $n; $j++) {
            $cost = $aChars[$i - 1] === $bChars[$j - 1] ? 0 : 1;

            $d[$i][$j] = min(
                $d[$i - 1][$j] + 1,
                $d[$i][$j - 1] + 1,
                $d[$i - 1][$j - 1] + $cost
            );

            if ($i > 1 && $j > 1
                && $aChars[$i - 1] === $bChars[$j - 2]
                && $aChars[$i - 2] === $bChars[$j - 1]
            ) {
                $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
            }
        }
    }

    return $d[$m][$n];
}

public function matchPrice(string $message): array
{
    // Yazıyla sayılar ve "1k" rakama çevrilir ("bin lira altı" → "1000 lira altı"; sprint Bölüm 1, SpokenNumbers).
    $text = SpokenNumbers::toDigits(str_replace("'", '', $this->normalizeTurkish($message)));

    if ($range = $this->matchPriceRange($text)) {
        return $range;
    }

    $numbers = $this->extractPriceNumbers($text);

    if ($approx = $this->matchApproxPrice($text)) {
        return $approx;
    }

    $maxMatch = $this->nearestNumberForCues($this->cueOffsets($text, $this->maxCuePattern()), $numbers);
    $minMatch = $this->nearestNumberForCues($this->cueOffsets($text, $this->minCuePattern()), $numbers);

    if ($maxMatch !== null && $minMatch !== null && $maxMatch['start'] === $minMatch['start']) {
        if ($maxMatch['distance'] <= $minMatch['distance']) {
            $minMatch = null;
        } else {
            $maxMatch = null;
        }
    }

    $result = [
        'min' => $minMatch['value'] ?? null,
        'max' => $maxMatch['value'] ?? null,
    ];

    if ($result['min'] === null && $result['max'] === null) {
        $result['max'] = $this->nearestUnitNumber($text, $numbers);
    }

    return $result;
}

private function matchPriceRange(string $text): ?array
{
    $num1 = '(?<int1>\d{1,3}(?:\.\d{3})+|\d+)(?<comma1>,\d{1,3})?(?<binsuf1>\s*bin\w*)?';
    $num2 = '(?<int2>\d{1,3}(?:\.\d{3})+|\d+)(?<comma2>,\d{1,3})?(?<binsuf2>\s*bin\w*)?';

    if (preg_match('/'.$num1.'\s*-\s*'.$num2.'\s*(?<unit>tl\w*|lira\w*)?\s*(?<arasi>arasi\w*)?/u', $text, $m)) {
        if (($m['unit'] ?? '') !== '' || ($m['arasi'] ?? '') !== '') {
            $a = $this->parsePriceNumber($m['int1'].($m['comma1'] ?? ''), $m['binsuf1'] ?? '');
            $b = $this->parsePriceNumber($m['int2'].($m['comma2'] ?? ''), $m['binsuf2'] ?? '');

            return ['min' => min($a, $b), 'max' => max($a, $b)];
        }
    }

    if (preg_match('/'.$num1.'\s*(tl\w*|lira\w*)?\s*ile\s*'.$num2.'\s*(tl\w*|lira\w*)?\s*(?<arasi>arasi\w*)/u', $text, $m)) {
        $a = $this->parsePriceNumber($m['int1'].($m['comma1'] ?? ''), $m['binsuf1'] ?? '');
        $b = $this->parsePriceNumber($m['int2'].($m['comma2'] ?? ''), $m['binsuf2'] ?? '');

        return ['min' => min($a, $b), 'max' => max($a, $b)];
    }

    return null;
}

private function extractPriceNumbers(string $text): array
{
    preg_match_all('/(\d{1,3}(?:\.\d{3})+|\d+)(,\d{1,3})?(\s*bin\w*)?/u', $text, $matches, PREG_OFFSET_CAPTURE);

    $numbers = [];

    foreach ($matches[0] as $i => [$full, $start]) {
        $raw = $matches[1][$i][0].($matches[2][$i][0] ?? '');
        $binSuffix = $matches[3][$i][0] ?? '';
        $end = $start + strlen($full);

        if (preg_match('/^\s*numara/u', substr($text, $end))) {
            continue; // "42 numara" gibi beden/ayakkabı numaraları fiyat değildir
        }

        $numbers[] = [
            'value' => $this->parsePriceNumber($raw, $binSuffix),
            'start' => $start,
            'end' => $end,
        ];
    }

    return $numbers;
}

private function parsePriceNumber(string $raw, string $binSuffix): float
{
    if (preg_match('/^\d{1,3}(\.\d{3})+$/', $raw)) {
        $normalized = str_replace('.', '', $raw);
    } elseif (preg_match('/^(\d+),(\d{3})$/', $raw, $m)) {
        // virgülden sonra tam 3 hane: binlik ayraç ("1,500" = 1500)
        $normalized = $m[1].$m[2];
    } elseif (preg_match('/^(\d+),(\d{1,2})$/', $raw, $m)) {
        // virgülden sonra 1-2 hane: ondalık ("2,5" = 2.5)
        $normalized = $m[1].'.'.$m[2];
    } else {
        $normalized = $raw;
    }

    $value = (float) $normalized;

    return trim($binSuffix) !== '' ? $value * 1000 : $value;
}

private function matchApproxPrice(string $text): ?array
{
    // Yaklaşık ifade (civarı/civarında/bandında, ve bariz ekli hâlleri) sadece
    // bir SAYIDAN SONRA geliyorsa sayılır (araya en fazla TL/lira girebilir).
    // Sayıdan önce gelen "koşu bandı" / "saç bandı" gibi ürün adı kelimeleri
    // bu yüzden hiç eşleşmiyor — regex numarayı ÖNCE arıyor.
    $num = '(?<int>\d{1,3}(?:\.\d{3})+|\d+)(?<comma>,\d{1,3})?(?<binsuf>\s*bin\w*)?';

    if (! preg_match('/'.$num.'\s*(?:tl\w*|lira\w*)?\s*(?:civar\w*|band\w*)\b/u', $text, $m)) {
        return null;
    }

    $base = $this->parsePriceNumber($m['int'].($m['comma'] ?? ''), $m['binsuf'] ?? '');

    return ['min' => $base * 0.8, 'max' => $base * 1.2];
}

private function maxCuePattern(): string
{
    // kadar / altı / altında / "-den az" / "-den ucuz" / "en fazla" / "en çok" / max / maks / maksimum
    // (madde 12: TAM KELİME — "maksi etek" gibi önek kelimeler ipucu sayılmaz)
    return '/\bkadar\b|\balti\b|\baltinda\b|(?:dan|den)\s+(?:az|ucuz)\b|\ben\s+(?:fazla|cok)\b|\bmax\b|\bmaks\b|\bmaksimum\b/u';
}

private function minCuePattern(): string
{
    // üstü / üzeri / üzerinde / "-den fazla" / "-den pahalı" / "en az" / min / minimum
    // (madde 12: TAM KELİME — "mini etek" gibi önek kelimeler ipucu sayılmaz)
    return '/\bustu\b|\bustunde\b|\buzeri\b|\buzerinde\b|(?:dan|den)\s+(?:fazla|pahali)\b|\ben\s+az\b|\bmin\b|\bminimum\b/u';
}

private function cueOffsets(string $text, string $pattern): array
{
    if (! preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
        return [];
    }

    return array_column($matches[0], 1);
}

private function nearestNumberForCues(array $cueOffsets, array $numbers): ?array
{
    if ($cueOffsets === [] || $numbers === []) {
        return null;
    }

    $best = null;

    foreach ($cueOffsets as $cueOffset) {
        foreach ($numbers as $number) {
            $distance = min(abs($cueOffset - $number['start']), abs($cueOffset - $number['end']));

            if ($best === null || $distance < $best['distance']) {
                $best = ['value' => $number['value'], 'start' => $number['start'], 'distance' => $distance];
            }
        }
    }

    return $best;
}

private function nearestUnitNumber(string $text, array $numbers): ?float
{
    foreach ($numbers as $number) {
        if (preg_match('/^\s*(tl\w*|lira\w*)/u', substr($text, $number['end']))) {
            return $number['value'];
        }
    }

    return null;
}

private function normalizeTurkish(string $text): string
{
    return TurkishText::normalize($text);
}

// --- Aşama 2: konuşma durumu (context) — dilim 1 ---

private const RESET_PHRASES = ['bastan basla', 'sifirla', 'yeniden basla'];

// 'gender' sadece gerçek cinsiyet sorusunda (katalogda cinsiyet düğümü varsa); ağaçtan (ara grup / tür)
// sorular 'subtype'. Cinsiyetsiz bir katalogda (ör. market) 'gender' sorusu çıkmaz.
private const QUESTION_TYPE_GENDER = 'gender';
private const QUESTION_TYPE_SUBTYPE = 'subtype';

// Hafıza alanlarda (Dilim 2): type_nodes (tür/grup seçimi, cinsiyetten bağımsız), gender, brand, color,
// min/max_price. category_candidates türetilmiş: type_nodes'a cinsiyet uygulanmış hali (sadece cinsiyet
// söylendiyse o cinsiyetin en üst düğümleri). Bir alanın cevabı diğerlerini silmez.
public function emptyState(): array
{
    return [
        'category_candidates' => [],
        'type_nodes' => [],
        'gender' => null,
        'brand' => null,
        'brand_is_fuzzy' => false,
        'color' => null,
        'min_price' => null,
        'max_price' => null,
        'pending_question' => null,
        'asked_types' => [],
        // Madde 6: decideNextStep() soru etiketlerini üretirken (genderQuestion/treeQuestion)
        // hangi kelimelerin kullanıcı tarafından zaten söylendiğini bilmesi gerekiyor,
        // ama decideNextStep(state) testlerde SADECE state ile çağrılıyor — mesaj ayrı
        // bir parametre olarak geçmiyor. Bu yüzden son mesaj state'in kendisinde tutuluyor.
        'last_message' => '',
    ];
}

public function mergeState(array $state, array $newFilters, string $rawMessage): array
{
    // Eksik anahtarlı eski bir context gelirse de kod kırılmasın. Alanlardan önceki context'lerde tür/grup
    // seçimi sadece category_candidates'ta: oradan alınır (migration gerekmez).
    $hasTypeNodes = array_key_exists('type_nodes', $state);
    $state = array_merge($this->emptyState(), $state);

    if (! $hasTypeNodes) {
        $state['type_nodes'] = $state['category_candidates'];
    }

    $normalizedMessage = $this->normalizeTurkish($rawMessage);

    foreach (self::RESET_PHRASES as $phrase) {
        if (str_contains($normalizedMessage, $phrase)) {
            $state = $this->emptyState();
            break;
        }
    }

    // 1. Bekleyen soru bu mesajla tüketilir: türü soru sayacına eklenir (cevaplansın ya da cevaplanmasın —
    //    soru sınırı sorulan soruyu sayar). Cevap önce seçeneklerle eşleştirilir; "kadın" cevabı ayrı bir
    //    "Kadın" kategorisi sayılıp state'i sıfırlamaz.
    if ($state['pending_question'] !== null) {
        $question = $state['pending_question'];
        $state['pending_question'] = null;
        $state['asked_types'][] = $question['type'] ?? self::QUESTION_TYPE_SUBTYPE;
        $option = $this->matchPendingOption($question, $rawMessage);

        if ($option !== null) {
            $gender = $this->optionGender($question, $option);
            $chosen = $this->candidateRows(array_values(array_filter(
                array_map('intval', (array) ($option['value'] ?? [])),
                fn (int $id) => $this->categoryIndex()->has($id)
            )));

            if ($gender !== null) {
                $state['gender'] = $gender;
            } elseif ($chosen !== []) {
                $state['type_nodes'] = $chosen;
            }
        }
    }

    // 2. Yeni tür/grup: mevcut seçimle kesişiyorsa (biri ötekinin altında ya da aynısı) kesişime daralır,
    //    diğer alanlar korunur ("tişört" → "kadın tişört"; renk sorusuna "tişört" cevabı). Kesişmiyorsa tür
    //    değişmiştir (karar K1-A): cinsiyet korunur; renk, marka, fiyat ve soru sayacı sıfırlanır.
    $newNodes = $newFilters['category_candidates'] ?? [];

    if ($newNodes !== []) {
        $overlap = $this->overlappingNodes($state['type_nodes'], $newNodes);

        if ($state['type_nodes'] === []) {
            $state['type_nodes'] = $newNodes;
        } elseif ($overlap !== []) {
            $state['type_nodes'] = $overlap;
        } else {
            $gender = $state['gender'];
            $state = $this->emptyState();
            $state['gender'] = $gender;
            $state['type_nodes'] = $newNodes;
        }
    }

    // 3. Bu mesajda söylenen alanlar eskisinin yerine geçer; söylenmeyenler korunur.
    if (($newFilters['gender'] ?? null) !== null) {
        $state['gender'] = $newFilters['gender'];
    }

    if (($newFilters['brand'] ?? null) !== null) {
        $state['brand'] = $newFilters['brand'];
        $state['brand_is_fuzzy'] = $newFilters['brand_is_fuzzy'] ?? false;
    }

    foreach (['color', 'min_price', 'max_price'] as $key) {
        if (($newFilters[$key] ?? null) !== null) {
            $state[$key] = $newFilters[$key];
        }
    }

    // Madde 6 (karar 2026-09-25): hafızada tür/grup seçimi yoksa ve bu mesajda renk TAM
    // KELİME olarak geçiyorsa (K1: matchColor() substring eşleştiği için "el kremi" gibi
    // yanlış-pozitifleri önlemek için ayrı bir kontrol), state'teki marka ve fiyata da
    // uyan (aktif, stoklu) ürünlerin kategorileri tür/grup seçimi olur (cinsiyet aşağıda uygulanır).
    // Hafızada zaten bir seçim varsa bu adım atlanır — renk sadece filtre olarak kalır
    // (bkz. STATE.md → Renk v2).
    if ($state['type_nodes'] === []
        && $state['color'] !== null
        && $this->colorAppearsAsWholeWord($state['color'], $rawMessage)
    ) {
        $derived = $this->categoryCandidatesFromProducts([
            'brand' => $state['brand'],
            'color' => $state['color'],
            'min_price' => $state['min_price'],
            'max_price' => $state['max_price'],
        ]);

        if ($derived !== []) {
            $state['type_nodes'] = $derived;
        }
    }

    $state['category_candidates'] = $this->candidatesForState($state);

    // En sonda yazılıyor: yukarıdaki "tür değişti" dalı state'i $this->emptyState() ile
    // değiştirebiliyor (last_message dahil silinir) — bu yüzden en son burada atanıyor.
    $state['last_message'] = $rawMessage;

    return $state;
}

// Bekleyen sorunun hangi seçeneğiyle cevaplandı? Seçeneğin bütün kelimeleri ya da sadece o seçeneğe ait
// bir kelimesi mesajda geçerse (ekli biçimler dahil) eşleşir; tam olarak bir seçenek eşleşmeli.
public function matchPendingOption(array $question, string $message): ?array
{
    $options = array_values(array_filter($question['options'] ?? [], 'is_array'));
    $messageStems = $this->messageStems($message);

    $optionWords = array_map(fn (array $option) => array_values(array_unique(TurkishText::words((string) ($option['label'] ?? '')))), $options);
    $wordCounts = array_count_values(array_merge([], ...$optionWords));
    $matched = [];

    foreach ($options as $i => $option) {
        if ($optionWords[$i] === []) {
            continue;
        }

        $present = array_filter($optionWords[$i], fn (string $word) => $this->appearsIn($word, $messageStems));
        $ownWordPresent = array_filter($present, fn (string $word) => $wordCounts[$word] === 1) !== [];

        if (count($present) === count($optionWords[$i]) || $ownWordPresent) {
            $matched[] = $option;
        }
    }

    return count($matched) === 1 ? $matched[0] : null;
}

// Seçenek bir cinsiyet seçeneği mi? Yeni sorularda field = 'gender'; eski biçimdeki sorularda (field yok)
// soru tipi 'gender' ve etikette tek bir cinsiyet kelimesi ("Erkek", "Kadın Tişört").
private function optionGender(array $question, array $option): ?string
{
    if (array_key_exists('field', $option)) {
        return $option['field'] === 'gender' ? ($option['key'] ?? null) : null;
    }

    if (($question['type'] ?? null) !== self::QUESTION_TYPE_GENDER || ! $this->categoryIndex()->hasGenderNodes()) {
        return null;
    }

    $genders = [];
    foreach (TurkishText::words((string) ($option['label'] ?? '')) as $word) {
        foreach (TurkishText::stems($word) as $stem) {
            if (isset(CategoryIndex::GENDER_WORDS[$stem])) {
                $genders[CategoryIndex::GENDER_WORDS[$stem]] = true;
            }
        }
    }

    return count($genders) === 1 ? array_key_first($genders) : null;
}

// Mevcut seçimle yeni düğümlerin kesişimi: mevcut bir düğümün altındaki (ya da aynı) yeni düğümler +
// yeni bir düğümün altındaki mevcut düğümler. Boşsa tür değişmiştir.
private function overlappingNodes(array $current, array $new): array
{
    $index = $this->categoryIndex();
    $currentIds = array_map('intval', array_column($current, 'id'));
    $newIds = array_map('intval', array_column($new, 'id'));
    $overlap = [];

    foreach ($newIds as $id) {
        foreach ($currentIds as $currentId) {
            if ($index->isUnder($id, $currentId)) {
                $overlap[$id] = true;
            }
        }
    }

    foreach ($currentIds as $currentId) {
        foreach ($newIds as $id) {
            if ($index->isUnder($currentId, $id)) {
                $overlap[$currentId] = true;
            }
        }
    }

    $ids = array_values(array_filter(array_keys($overlap), fn (int $id) => $index->has($id)));
    sort($ids);

    return $this->candidateRows($ids);
}

// Alanlardan adaylar: tür/grup seçimine cinsiyet uygulanır (aynı cinsiyet, unisex ya da cinsiyetsiz kalır).
// Kesişim boşsa aday yok — yanlış cinsiyette ürün gösterilmez ("erkek etek"). Seçim yoksa ve sadece
// cinsiyet biliniyorsa o cinsiyetin en üst düğümleri.
private function candidatesForState(array $state): array
{
    $index = $this->categoryIndex();
    $gender = $index->hasGenderNodes() ? $state['gender'] : null;
    $typeIds = array_values(array_filter(
        array_map('intval', array_column($state['type_nodes'], 'id')),
        fn (int $id) => $index->has($id)
    ));

    if ($typeIds === []) {
        return $gender !== null ? $this->candidateRows($index->topGenderNodes($gender)) : [];
    }

    if ($gender === null) {
        return $this->candidateRows($typeIds);
    }

    return $this->candidateRows(array_values(array_filter($typeIds, fn (int $id) => $index->fitsGender($id, $gender))));
}

// Soru sınırı (GOAL.md → en fazla 3 ön soru): sorulan her soru sayılır (asked_types).
private const MAX_QUESTIONS = 3;

// Sıradaki adım (Dilim 2): adayların yaprakları çıkarılır, cinsiyet uygulanır. Tek yaprak → ürünler (tek
// seçenekli soru ASLA). Soru sınırı dolduysa kalan yapraklar gösterilir. Değilse kalan yaprakları en iyi
// ayıran eksik alan sorulur: önce cinsiyet (bilinmiyorsa, her yaprağın cinsiyeti varsa ve en az iki farklı
// değer varsa), değilse cinsiyet kelimeleri atılmış yolların ilk ayrıldığı seviye (ara grup ya da tür).
public function decideNextStep(array $state): array
{
    $state = array_merge($this->emptyState(), $state);
    $index = $this->categoryIndex();
    $candidateIds = array_map('intval', array_column($state['category_candidates'], 'id'));

    if ($candidateIds === []) {
        return ['action' => 'ask_question', 'question' => null];
    }

    $gender = $index->hasGenderNodes() ? $state['gender'] : null;
    $leaves = $this->leavesOf($candidateIds, $gender);

    if (count($leaves) === 1 || count($state['asked_types']) >= self::MAX_QUESTIONS) {
        return ['action' => 'show_products', 'filters' => $this->stateToFilters($state, $leaves)];
    }

    $rawMessage = $state['last_message'] ?? '';
    $question = $gender === null ? $this->genderQuestion($candidateIds, $leaves, $rawMessage) : null;
    $question ??= $this->treeQuestion($leaves, $rawMessage);

    // Yolları cinsiyet dışında hiç ayrışmıyorsa (ör. Erkek > Parfüm + Unisex > Parfüm) sorulacak bir şey yok.
    return $question === null
        ? ['action' => 'show_products', 'filters' => $this->stateToFilters($state, $leaves)]
        : ['action' => 'ask_question', 'question' => $question];
}

// Adayların altındaki yapraklar (id sırasıyla); cinsiyet biliniyorsa ona uyanlar (aynı, unisex ya da
// cinsiyetsiz). Kapsamda olmayan bir id (eski context) kendi başına yaprak sayılır.
private function leavesOf(array $candidateIds, ?string $gender): array
{
    $index = $this->categoryIndex();
    $leaves = [];

    foreach ($candidateIds as $id) {
        foreach ($index->has($id) ? $index->leavesUnder($id) : [$id] as $leaf) {
            $leaves[$leaf] = true;
        }
    }

    $leaves = array_keys($leaves);
    sort($leaves);

    if ($gender === null) {
        return $leaves;
    }

    $fitting = array_values(array_filter(
        $leaves,
        fn (int $leaf) => $index->genderMatches($index->has($leaf) ? $index->genderOf($leaf) : null, $gender)
    ));

    return $fitting !== [] ? $fitting : $leaves;
}

// Cinsiyet sorusu: her yaprağın cinsiyeti varsa ve en az iki farklı değer varsa. Etiket katalogdaki
// cinsiyet kelimesi + o cinsiyetteki adayların ortak adı ("Kadın Tişört"); ad mesajda zaten geçiyorsa
// çıkarılır ("tişört arıyorum" → "Kadın"). Değer: o cinsiyetin yaprakları.
private function genderQuestion(array $candidateIds, array $leaves, string $rawMessage): ?array
{
    $index = $this->categoryIndex();
    $leavesByGender = [];

    foreach ($leaves as $leaf) {
        $leafGender = $index->has($leaf) ? $index->genderOf($leaf) : null;

        if ($leafGender === null) {
            return null;
        }

        $leavesByGender[$leafGender][] = $leaf;
    }

    if (count($leavesByGender) < 2) {
        return null;
    }

    $options = [];

    foreach ($leavesByGender as $gender => $genderLeaves) {
        $names = [];
        foreach ($candidateIds as $id) {
            if ($index->has($id) && $index->genderOf($id) === $gender && $index->strippedName($id) !== '') {
                $names[$index->strippedName($id)] = true;
            }
        }

        $label = $index->genderDisplay($gender);

        if (count($names) === 1) {
            $name = array_key_first($names);
            $label = $this->prefixLabel($label, $name);

            if ($this->allWordsAppearInMessage($name, $rawMessage)) {
                $label = $this->stripMessageWords($label, $rawMessage);
            }
        }

        $options[] = ['label' => $label, 'value' => $genderLeaves, 'field' => 'gender', 'key' => $gender];
    }

    return $this->question(self::QUESTION_TYPE_GENDER, $options);
}

// Ağaç sorusu (ara grup ya da tür): cinsiyet kelimeleri atılmış yollar, ortak önekten sonra ilk ayrıldıkları
// seviyede gruplanır (kataloğa özgü derinlik varsayılmaz). Etiket grubun yapraklarının ortak en derin adı
// ("Kadın Ayakkabı" → "Ayakkabı"; tek yapraklı grup → yaprağın adı). Aynı etiket iki grupta çıkarsa
// ayrıştıkları düğüm öne eklenir, mesajda geçen kelimeler çıkarılır ("peynir" → "Süt Ürünleri / Kahvaltılık").
// Değer: grubun yaprakları. Yollar hiç ayrışmıyorsa null.
private function treeQuestion(array $leaves, string $rawMessage): ?array
{
    $index = $this->categoryIndex();
    $paths = [];

    foreach ($leaves as $leaf) {
        $path = $index->has($leaf) ? $index->strippedPath($leaf) : [];
        $paths[$leaf] = $path !== [] ? $path : [$index->has($leaf) ? $index->name($leaf) : (string) $leaf];
    }

    $keys = array_map(fn (array $path) => array_map(fn (string $name) => TurkishText::normalize($name), $path), $paths);

    $prefix = 0;
    while ($this->samePathNameAt($keys, $prefix)) {
        $prefix++;
    }

    $groups = [];
    foreach ($keys as $leaf => $key) {
        $groups[$key[$prefix] ?? ''][] = $leaf;
    }

    if (count($groups) < 2) {
        return null;
    }

    $options = [];

    foreach ($groups as $groupLeaves) {
        $depth = $prefix;
        while ($this->samePathNameAt(array_intersect_key($keys, array_flip($groupLeaves)), $depth + 1)) {
            $depth++;
        }

        $path = $paths[$groupLeaves[0]];
        $options[] = [
            'label' => $path[min($depth, count($path) - 1)],
            'node' => $path[min($prefix, count($path) - 1)],
            'value' => $groupLeaves,
            'field' => 'node',
        ];
    }

    $labelCounts = array_count_values(array_map(fn (array $option) => TurkishText::normalize($option['label']), $options));

    foreach ($options as &$option) {
        $name = $option['label'];

        if ($labelCounts[TurkishText::normalize($name)] > 1) {
            $option['label'] = $this->prefixLabel($option['node'], $name);

            if ($this->allWordsAppearInMessage($name, $rawMessage)) {
                $option['label'] = $this->stripMessageWords($option['label'], $rawMessage);
            }
        }

        unset($option['node']);
    }
    unset($option);

    return $this->question(self::QUESTION_TYPE_SUBTYPE, $options);
}

// Bütün yollar $level seviyesinde aynı ada sahip mi (yollardan biri o kadar uzun değilse hayır)?
private function samePathNameAt(array $keys, int $level): bool
{
    $value = null;

    foreach ($keys as $key) {
        if (! isset($key[$level]) || ($value !== null && $key[$level] !== $value)) {
            return false;
        }

        $value = $key[$level];
    }

    return $value !== null;
}

private function question(string $type, array $options): array
{
    return [
        'type' => $type,
        'text' => 'Hangisine bakıyorsun: '.implode(' / ', array_column($options, 'label')).'?',
        'options' => $options,
        'allow_skip' => true,
    ];
}

// Ayrışan düğümün adını, adayın kendi adında zaten geçen kelimeler çıkarılarak öne ekler
// ("Kadın Ayakkabı" + "Spor Ayakkabı" → "Kadın Spor Ayakkabı").
private function prefixLabel(string $divergingNode, string $ownName): string
{
    $ownWords = $this->splitToWords($ownName);
    $nodeWords = $this->wordsPreservingCase($divergingNode);

    $filtered = array_filter($nodeWords, fn (string $w) => ! in_array($this->normalizeTurkish($w), $ownWords, true));
    $prefix = implode(' ', $filtered);

    return $prefix === '' ? $ownName : trim($prefix.' '.$ownName);
}

// Adın bütün kelimeleri mesajda geçiyor mu (ekli biçimler dahil: "tişörtler" → tişört)?
private function allWordsAppearInMessage(string $name, string $rawMessage): bool
{
    $nameWords = TurkishText::words($name);

    if ($nameWords === []) {
        return false;
    }

    $messageStems = $this->messageStems($rawMessage);

    foreach ($nameWords as $word) {
        if (! $this->appearsIn($word, $messageStems)) {
            return false;
        }
    }

    return true;
}

// Kullanıcının mesajında zaten geçen kelimeler etiketten çıkarılır ("tişört arıyorum"
// → "Kadın Tişört" → "Kadın"); etiket boş kalırsa tam hali kullanılır (STATE.md → madde 3).
private function stripMessageWords(string $label, string $rawMessage): string
{
    $messageStems = $this->messageStems($rawMessage);
    $labelWords = $this->wordsPreservingCase($label);

    $remaining = array_filter($labelWords, fn (string $w) => ! $this->appearsIn($this->normalizeTurkish($w), $messageStems));
    $result = trim(implode(' ', $remaining));

    return $result === '' ? $label : $result;
}

private function messageStems(string $rawMessage): array
{
    $stems = [];

    foreach (TurkishText::words($rawMessage) as $word) {
        foreach (TurkishText::stems($word) as $stem) {
            $stems[$stem] = true;
        }
    }

    return $stems;
}

private function appearsIn(string $word, array $messageStems): bool
{
    return array_intersect_key(array_flip(TurkishText::stems($word)), $messageStems) !== [];
}

// splitToWords() gibi ama normalize/küçük harfe çevirmeden — etiket metninde orijinal
// büyük/küçük harf korunmalı ("Kadın", "Tişört").
private function wordsPreservingCase(string $text): array
{
    $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);

    return array_values(array_filter($words, fn (string $word) => preg_match('/\p{L}/u', $word) === 1));
}

private function colorAppearsAsWholeWord(string $color, string $rawMessage): bool
{
    $colorWords = $this->splitToWords($color);

    if ($colorWords === []) {
        return false;
    }

    $messageWords = $this->splitToWords($rawMessage);

    if (count($colorWords) > 1) {
        return $this->containsConsecutiveWords($messageWords, $colorWords);
    }

    return in_array($colorWords[0], $messageWords, true);
}

// Marka/renk/fiyata uyan (aktif, stoklu) ürünlerin kategorilerini döner. Genel adlandırıldı
// (sadece renk değil) — Dilim 4'teki marka kuralı da aynı fonksiyonu kullanabilecek; marka
// filtresinden aday türetme bu maddede EKLENMEDİ, sadece filtre olarak geçirilebiliyor.
public function categoryCandidatesFromProducts(array $filters): array
{
    $categoryIds = $this->buildProductQuery($filters)->distinct()->pluck('category_id');

    if ($categoryIds->isEmpty()) {
        return [];
    }

    return $this->categories()
        ->where('is_active', true)
        ->whereIn('id', $categoryIds)
        ->get(['id', 'name'])
        ->map(fn (Category $category) => ['id' => $category->id, 'name' => $category->name])
        ->all();
}

public function describeActiveFilters(array $state): string
{
    $parts = [];

    if ($state['category_candidates'] !== []) {
        $parts[] = implode(' / ', array_column($state['category_candidates'], 'name'));
    }
    // Tür değişince korunan cinsiyet görünür olsun (Dilim 2 K1-A).
    if (! empty($state['gender'])) {
        $parts[] = $this->categoryIndex()->genderDisplay($state['gender']);
    }
    if (! empty($state['brand'])) {
        $parts[] = $state['brand'];
    }
    if (! empty($state['color'])) {
        $parts[] = $state['color'];
    }

    if ($state['min_price'] !== null && $state['max_price'] !== null) {
        $parts[] = $state['min_price'].'-'.$state['max_price'].' TL';
    } elseif ($state['max_price'] !== null) {
        $parts[] = $state['max_price'].' TL altı';
    } elseif ($state['min_price'] !== null) {
        $parts[] = $state['min_price'].' TL üstü';
    }

    return $parts === [] ? '' : ' (Aktif filtreler: '.implode(', ', $parts).')';
}

private function stateToFilters(array $state, array $categoryIds): array
{
    return [
        'category_ids' => $categoryIds,
        'brand' => $state['brand'],
        'color' => $state['color'],
        'min_price' => $state['min_price'],
        'max_price' => $state['max_price'],
    ];
}

private function splitToWords(string $text): array
{
    $normalized = $this->normalizeTurkish($text);
    $words = preg_split('/\s+/', trim($normalized), -1, PREG_SPLIT_NO_EMPTY);

    return array_values(array_filter($words, fn (string $word) => preg_match('/\p{L}/u', $word) === 1));
}
}