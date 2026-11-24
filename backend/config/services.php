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

    // T-Soft vitrin API'si (katalog senkronu, app/Catalog/Tsoft). Tüm mağazalar için ortak (05 karar 4/6).
    'tsoft' => [
        'storefront_version' => env('TSOFT_STOREFRONT_VERSION', '2026-01'),
        // Rengi veren varyant seçeneği adları (büyük/küçük harf duyarsız).
        'color_option_names' => ['Renk'],
    ],

];
