<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Gece işi 7a-1 (2026-12-01): widget sohbetinin karar akışı — 'intent' (IntentRouter, varsayılan) ya da 'legacy'
    // (eski handleMessage gövdesi). Site ucu her zaman eski yolda. Kaçış: CHAT_ROUTER=legacy + config:clear.
    'chat' => [
        'router' => env('CHAT_ROUTER', 'intent'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
     'ollama' => [
          'url' => env('OLLAMA_URL', 'http://host.docker.internal:11434'),
          'model' => env('OLLAMA_MODEL','qwen3:1.7b'),
    ],

    // Mimari revizyon 2 (2026-11-24): model katmanı (App\AI\ModelGateway). driver: sağlayıcı (bugün sadece ollama;
    // OpenAI eklenince "openai" — anahtar sadece ortam değişkeninde). Bütçeler token cinsinden (≈ 3 karakter / token).
    'ai' => [
        'driver' => env('AI_DRIVER', 'ollama'),
        'timeout_seconds' => (int) env('AI_TIMEOUT_SECONDS', 45),
        'retries' => (int) env('AI_RETRIES', 1),
        'retry_delay_ms' => (int) env('AI_RETRY_DELAY_MS', 300),
        // num_ctx 8192'nin cevaba ve tahmin hatasına pay bırakan kısmı.
        'max_prompt_tokens' => (int) env('AI_MAX_PROMPT_TOKENS', 6000),
        'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 512),
        // Mağaza başına günlük (istem + cevap) token sınırı; 0 = sınırsız. Ollama'da yerel, OpenAI'de maliyet sınırı.
        'daily_token_budget' => (int) env('AI_DAILY_TOKEN_BUDGET', 2000000),
        // Mimari revizyon 4: anlamsal arama (pgvector + Ollama bge-m3). batch_size küçük: Ollama demo ile paylaşılıyor.
        // min_similarity: kosinüs benzerliği eşiği — altındaysa anlamsal sonuç gösterilmez (modele düşer). Ölçüm: KARARLAR.
        'embeddings' => [
            'enabled' => (bool) env('AI_EMBEDDINGS', true),
            'model' => env('OLLAMA_EMBEDDING_MODEL', 'bge-m3'),
            'dimensions' => 1024,
            'batch_size' => (int) env('AI_EMBEDDING_BATCH_SIZE', 8),
            'timeout_seconds' => (int) env('AI_EMBEDDING_TIMEOUT_SECONDS', 60),
            'min_similarity' => (float) env('AI_SEMANTIC_MIN_SIMILARITY', 0.45),
            // Mesajın bir kelimesi mağazanın ürün adlarında geçiyorsa ("bere") daha düşük eşik yeter.
            'min_similarity_keyword' => (float) env('AI_SEMANTIC_MIN_SIMILARITY_KEYWORD', 0.38),
        ],
        // Mimari revizyon 5: mağaza bilgisi (RAG). En iyi parçanın benzerliği bunun altındaysa "bulamadım" (ölçüm: ilgili
        // sorular ≥ 0,57, ilgisizler ≤ 0,51 — KARARLAR).
        'rag' => [
            'min_similarity' => (float) env('AI_RAG_MIN_SIMILARITY', 0.55),
        ],
    ],

    // Mağaza widget'ı. public_url: izleme kodundaki adres (APP_URL'e bağlı değil, bkz. STATE.md);
    // script_path: build çıktısı, GET /api/widget/widget.js bu dosyayı sunar.
    'widget' => [
        'public_url' => env('WIDGET_PUBLIC_URL'),
        'script_path' => env('WIDGET_SCRIPT_PATH', storage_path('app/widget/widget.js')),
        // Tarayıcıdan gelen üye kimliği (MEMBER_INFO.ID) sohbet geçmişi, olay ve profil için kullanılsın mı? VARSAYILAN
        // KAPALI (bağımsız inceleme, 2026-11-22): kimlik doğrulanmıyor, uydurulabilir. T-Soft'tan sunucunun doğrulayabileceği
        // bir imza gelene kadar açılmaz; kapalıyken her şey sadece ziyaretçi kimliğiyle (KARARLAR.md).
        'trust_member_id' => (bool) env('WIDGET_TRUST_MEMBER_ID', false),
        // Sohbet içi son onay (2026-11-24): havale / EFT ve kapıda ödemede sipariş widget'ta onaylanabilsin mi? VARSAYILAN
        // KAPALI — canlıda açmak için mentor / hukuk onayı gerekir (KARARLAR.md). Kartla ödeme her zaman ödeme sayfasında.
        'in_chat_order' => (bool) env('WIDGET_IN_CHAT_ORDER', false),
        // Sprint Bölüm 5: saklama süreleri (gün) — widget:prune. Karar bekliyor (KARARLAR.md → açık soru).
        'retention' => [
            'events_days' => (int) env('WIDGET_EVENTS_RETENTION_DAYS', 90),
            'conversations_days' => (int) env('WIDGET_CONVERSATIONS_RETENTION_DAYS', 180),
        ],
    ],

    // Mimari revizyon 6: yerel MCP sunucusu (routes/ai.php). default_store: araçta "magaza" verilmezse (Claude Desktop
    // yapılandırmasında MCP_DEFAULT_STORE); min_group: serbest metin (arama sözü) en az bu kadar farklı sohbette / ziyaretçide
    // geçmeden dönmez.
    'mcp' => [
        'default_store' => env('MCP_DEFAULT_STORE'),
        'min_group' => (int) env('MCP_MIN_GROUP', 2),
    ],

    // T-Soft vitrin API'si (katalog senkronu, app/Catalog/Tsoft). Tüm mağazalar için ortak (05 karar 4/6).
    'tsoft' => [
        'storefront_version' => env('TSOFT_STOREFRONT_VERSION', '2026-01'),
        // Rengi veren varyant seçeneği adları (büyük/küçük harf duyarsız).
        'color_option_names' => ['Renk'],
    ],

];
