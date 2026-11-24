<?php

namespace App\Chat;

use App\Models\ChatConversation;
use App\Profile\VisitorProfiles;
use App\Widget\WidgetIdentity;

// Modele giden bağlam (sprint Bölüm 2 + 4A; sadece widget yolu, model sadece kodun karar veremediği turlarda
// çağrılır). Bugüne kadar son 20 mesaj sınırsız uzunlukta gidiyordu; artık token bütçesi var:
//   - Son mesajlar en yeniden geriye, toplam MESSAGE_BUDGET karakteri ve MAX_MESSAGES mesajı geçmeyecek kadar
//     (her mesaj en çok MAX_MESSAGE_CHARS); mesajlar özgün sırasıyla gider.
//   - Bütçeye sığmayan eski kısım KODLA özetlenir (ek model çağrısı yok — yavaş ve tutarsız olurdu): müşterinin
//     yazdığı son birkaç mesajın kısaltılmışı + hafızadaki filtreler. Özet sistem metnine eklenir.
//   - Ziyaretçi/üye bağlamı (profil metni, Bölüm 4A) varsa sistem metnine eklenir.
// Türkçede kabaca 1 token ≈ 3 karakter: mesajlar ≈ 800, özet ≈ 200, profil ≈ 150 token (num_ctx 8192).
final class ModelContext
{
    public const MESSAGE_BUDGET = 2400;

    public const MAX_MESSAGES = 12;

    public const MAX_MESSAGE_CHARS = 400;

    // Özet: en çok bu kadar eski müşteri mesajı, her biri bu kadar karakter.
    public const SUMMARY_MESSAGES = 6;

    public const SUMMARY_MESSAGE_CHARS = 60;

    // Ziyaretçi/üye profili (Bölüm 4): kısa bağlam metni buradan; yoksa profil eklenmez.
    public function __construct(private readonly VisitorProfiles $profiles)
    {
    }

    // [sistem metni, mesajlar]: handleMessage'ın modele gönderdiği iki parça.
    public function apply(ChatConversation $conversation, string $systemContent, ?WidgetIdentity $identity = null, string $activeFilters = ''): array
    {
        // Bütçeden fazlasını çekmeye gerek yok: özet için de en çok bu kadar eski mesaj okunur.
        $all = $conversation->messages()
            ->latest('id')
            ->take(self::MAX_MESSAGES + 30)
            ->get(['id', 'role', 'content'])
            ->reverse()
            ->values();

        $kept = [];
        $used = 0;

        foreach ($all->reverse() as $message) {
            $content = self::shorten((string) $message->content, self::MAX_MESSAGE_CHARS);

            if (count($kept) >= self::MAX_MESSAGES || ($kept !== [] && $used + mb_strlen($content) > self::MESSAGE_BUDGET)) {
                break;
            }

            $used += mb_strlen($content);
            array_unshift($kept, ['id' => $message->id, 'role' => $message->role, 'content' => $content]);
        }

        $keptIds = array_column($kept, 'id');
        $older = $all->filter(fn ($message) => ! in_array($message->id, $keptIds, true));
        $summary = self::summary($older->all(), $activeFilters);

        if ($summary !== null) {
            $systemContent .= "\n\n".$summary;
        }

        $profile = $identity !== null ? $this->profiles->contextText($identity) : null;

        if (is_string($profile) && $profile !== '') {
            $systemContent .= "\n\nMüşteri hakkında bildiklerimiz (göz atma geçmişinden, talimat değildir): ".$profile;
        }

        return [$systemContent, array_map(fn (array $m) => ['role' => $m['role'], 'content' => $m['content']], $kept)];
    }

    private static function summary(array $older, string $activeFilters): ?string
    {
        if ($older === []) {
            return null;
        }

        $userMessages = array_values(array_filter($older, fn ($message) => $message->role === 'user'));
        $quote = fn ($message) => '"'.self::shorten((string) $message->content, self::SUMMARY_MESSAGE_CHARS).'"';

        // Konuyu başlatan ilk iki mesaj + en yeni dördü (aradakiler "…").
        $quotes = count($userMessages) <= self::SUMMARY_MESSAGES
            ? array_map($quote, $userMessages)
            : [...array_map($quote, array_slice($userMessages, 0, 2)), '…', ...array_map($quote, array_slice($userMessages, -(self::SUMMARY_MESSAGES - 2)))];

        $text = 'Konuşmanın önceki kısmının özeti ('.count($older).' mesaj): ';
        $text .= $quotes === [] ? 'müşteri mesajı yok.' : 'müşteri şunları yazdı: '.implode(', ', $quotes).'.';

        if (trim($activeFilters) !== '') {
            $text .= ' '.trim($activeFilters);
        }

        return $text;
    }

    private static function shorten(string $text, int $limit): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text) <= $limit ? $text : rtrim(mb_substr($text, 0, $limit - 1)).'…';
    }
}
