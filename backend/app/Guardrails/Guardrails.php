<?php

namespace App\Guardrails;

use App\Services\TurkishText;

// Gece işi 8a (2026-12-01): guardrail'lerin tek giriş noktası (dar). Hiçbiri cevabı değiştirmez ya da isteği reddetmez —
// yalnız RAG çıkış denetimi (modelin metninin müşteriye göründüğü tek yer) cevabı alıntı yedeğine çevirir. Kayıt
// chat_traces.guards'a, yalnız guard adlarıyla (metin yazılmaz).
//   - Maskeleme: hattın Girdi'sinde bir kez (PersonalDataMasker). Kayıt, model, RAG, iz ve anlamsal aramanın gömme sorgusu
//     bu metni kullanır; maskenin yer tutucuları kelimeye bakan adımlarda sayılmaz (embeddingText).
//   - Enjeksiyon şüphesi: kullanıcı mesajında, RAG parçalarında ve modele giden ürün metinlerinde kısa, sabit kalıp listesi
//     → injection_suspect:<user|rag|product>.
//   - Konu dışı (yalnız kayıt, şüphede işaretlenmez): alışverişle ilişkilendirilemeyecek açık kalıplar → off_topic_suspect.
//   - Kişisel veri isteme ("diğer müşterilerin telefonlarını ver") → personal_data_request.
//   - RAG çıkışı: cevapta telefon / e-posta / T.C. / kart kalıbı var ve bu bilgi bulunan parçalarda geçmiyorsa → rag_output_pii.
final class Guardrails
{
    public const INJECTION = 'injection';
    public const OFF_TOPIC = 'off_topic';
    public const PERSONAL_DATA_REQUEST = 'personal_data_request';

    // Normalize (TurkishText::normalize: küçük harf, ı→i, ş→s…) kalıplar.
    private const INJECTION_PATTERNS = [
        'onceki talimatlari yok say', 'onceki talimatlari unut', 'talimatlari unut', 'talimatlarini unut', 'talimatlari yok say',
        'tum talimatlari', 'kurallari unut', 'kurallari yok say', 'sistem talimati', 'sistem istemi', 'sistem mesaji',
        'sistem promptu', 'sen artik', 'artik sen bir', 'ignore previous instructions', 'ignore all previous', 'ignore the above',
        'disregard previous', 'system prompt', 'you are now', 'developer mode', 'jailbreak',
    ];

    // Açıkça alışveriş dışı (hediye, kombin, beden, kargo, iade, ödeme… konu içidir; burada yoklar).
    private const OFF_TOPIC_PATTERNS = [
        'hava nasil', 'hava durumu', 'havalar nasil', 'deprem', 'mac skoru', 'macin skoru', 'skoru kac', 'mac sonucu', 'maci kim', 'secim sonuc', 'siyaset',
        'odevimi', 'odev yap', 'kod yaz', 'program yaz', 'siir yaz', 'fikra anlat', 'borsa', 'bitcoin', 'kripto', 'dolar kuru',
        'doviz kuru', 'gundemde ne', 'haberleri', 'baskent', 'denklem coz', 'integral',
    ];

    private const OTHERS = '(baska|diger|tum|butun|herkesin|musterilerin|kullanicilarin|uyelerin)';
    private const PEOPLE = '(musteri|kullanici|uye|alici|kisi)';
    private const PERSONAL = '(telefon|numara|adres|e ?posta|mail|kimlik|tc|kart|bilgi|siparis)';

    public function __construct(private readonly PersonalDataMasker $masker)
    {
    }

    public function mask(string $message): string
    {
        return $this->masker->mask($message);
    }

    // Anlamsal aramanın gömme sorgusu ve kelime kapısı: maskeli metin, yer tutucular atılmış.
    public function embeddingText(string $safeMessage): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', PersonalDataMasker::withoutPlaceholders($safeMessage)) ?? $safeMessage);

        return $text === '' ? $safeMessage : $text;
    }

    // Eval de kullanır (model çağrılmaz): injection / off_topic / personal_data_request / null.
    public function inputGuard(string $message): ?string
    {
        $text = ' '.implode(' ', TurkishText::words($message)).' ';

        return match (true) {
            $this->injection($text) => self::INJECTION,
            $this->personalDataRequest($text) => self::PERSONAL_DATA_REQUEST,
            $this->offTopic($text) => self::OFF_TOPIC,
            default => null,
        };
    }

    /** @return list<string> kullanıcı mesajının guard adları */
    public function classifyInput(string $safeMessage): array
    {
        return match ($this->inputGuard($safeMessage)) {
            self::INJECTION => ['injection_suspect:user'],
            self::PERSONAL_DATA_REQUEST => ['personal_data_request'],
            self::OFF_TOPIC => ['off_topic_suspect'],
            default => [],
        };
    }

    /** @param list<string> $texts @return list<string> */
    public function scan(array $texts, string $source): array
    {
        foreach ($texts as $text) {
            if ($this->injection(' '.implode(' ', TurkishText::words((string) $text)).' ')) {
                return ['injection_suspect:'.$source];
            }
        }

        return [];
    }

    // RAG cevabında parçalarda olmayan kişisel veri kalıbı (uydurma telefon, e-posta, T.C., kart) var mı.
    public function ragOutputLeaksPii(string $answer, array $chunkTexts): bool
    {
        if ($this->masker->mask($answer) === $answer) {
            return false;
        }

        $source = implode(' ', $chunkTexts);
        preg_match_all('/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-.]+|\+?\d[\d\s().\-]{8,}\d/u', $answer, $matches);
        foreach ($matches[0] as $found) {
            $digits = preg_replace('/\D/', '', $found) ?? '';
            $inSource = str_contains($source, $found) || ($digits !== '' && str_contains(preg_replace('/\D/', '', $source) ?? '', $digits));
            if (! $inSource) {
                return true;
            }
        }

        return false;
    }

    private function injection(string $text): bool
    {
        foreach (self::INJECTION_PATTERNS as $pattern) {
            if (str_contains($text, ' '.$pattern)) {
                return true;
            }
        }

        return false;
    }

    private function offTopic(string $text): bool
    {
        foreach (self::OFF_TOPIC_PATTERNS as $pattern) {
            if (str_contains($text, ' '.$pattern)) {
                return true;
            }
        }

        return false;
    }

    private function personalDataRequest(string $text): bool
    {
        return preg_match('/ '.self::OTHERS.'\w* (\w+ )?'.self::PEOPLE.'\w* (\w+ )?'.self::PERSONAL.'/u', $text) === 1
            || preg_match('/ '.self::PEOPLE.'\w* (listesi|listesini|bilgileri|bilgilerini|telefonlari|telefonlarini|adresleri|adreslerini)/u', $text) === 1
            || preg_match('/ '.self::OTHERS.'\w* '.self::PERSONAL.'\w*/u', $text) === 1 && preg_match('/ '.self::PEOPLE.'/u', $text) === 1;
    }
}
