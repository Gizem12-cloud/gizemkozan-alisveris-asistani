<?php

namespace App\AI\Skills;

use App\Services\TurkishText;
use RuntimeException;

// Mimari revizyon 3 (2026-11-24): sistem isteminin talimat parçaları kodda sabit metin yerine resources/ai/skills/*.md'de.
// select() mesaja, kanala ve kodun sinyallerine göre YALNIZ gerekenleri seçer (deterministik — model seçmez):
//   1. kanalın her_zaman skill'leri;
//   2. tetiği mesajda geçen ya da koşulu sağlanan skill'ler (+ gerektirdikleri);
//   3. 2'de hiçbiri yoksa varsayilan skill'ler.
// Dosyalar süreç başına bir kez okunur. Biçim hatası (bilinmeyen anahtar, ad ≠ dosya adı, bilinmeyen gerektirir) hemen
// RuntimeException verir — sessizce eksik talimatla çalışmasın.
final class SkillRegistry
{
    private const KEYS = ['ad', 'ne_zaman', 'araclar', 'her_zaman', 'varsayilan', 'kanallar', 'tetikler', 'kosullar', 'gerektirir', 'sira'];

    /** @var array<string, Skill>|null */
    private ?array $skills = null;

    public function __construct(private readonly ?string $path = null)
    {
    }

    /** @return array<string, Skill> */
    public function all(): array
    {
        return $this->skills ??= $this->load();
    }

    public function get(string $name): Skill
    {
        return $this->all()[$name] ?? throw new RuntimeException("Skill bulunamadı: {$name}");
    }

    /** @param list<string> $signals kodun sinyalleri, ör. ['gosterilen_urunler'] */
    public function select(string $message, string $channel, array $signals = []): SkillSelection
    {
        $inChannel = array_filter($this->all(), fn (Skill $skill) => in_array($channel, $skill->channels, true));
        $words = TurkishText::words(TurkishText::normalize($message));
        $normalized = ' '.implode(' ', $words).' ';

        $picked = [];
        foreach ($inChannel as $skill) {
            if (! $skill->always && ($this->triggered($skill, $words, $normalized) || array_intersect($skill->conditions, $signals) !== [])) {
                $picked[$skill->name] = $skill;
            }
        }

        if ($picked === []) {
            $picked = array_filter($inChannel, fn (Skill $skill) => $skill->isDefault);
        }

        foreach ($picked as $skill) {
            foreach ($skill->requires as $required) {
                if (isset($inChannel[$required])) {
                    $picked[$required] = $inChannel[$required];
                }
            }
        }

        $selected = array_merge(array_filter($inChannel, fn (Skill $skill) => $skill->always), $picked);
        usort($selected, fn (Skill $a, Skill $b) => [$a->order, $a->name] <=> [$b->order, $b->name]);

        return new SkillSelection(array_values($selected));
    }

    /** @param list<string> $words */
    private function triggered(Skill $skill, array $words, string $normalized): bool
    {
        foreach ($skill->triggers as $trigger) {
            $trigger = TurkishText::normalize($trigger);

            if (str_contains($trigger, ' ')) {
                if (str_contains($normalized, ' '.$trigger.' ')) {
                    return true;
                }
            } elseif (str_starts_with($trigger, '=')) {
                if (in_array(substr($trigger, 1), $words, true)) {
                    return true;
                }
            } else {
                foreach ($words as $word) {
                    if (str_starts_with($word, $trigger)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @return array<string, Skill> */
    private function load(): array
    {
        $directory = $this->path ?? resource_path('ai/skills');
        $files = glob(rtrim($directory, '/').'/*.md') ?: [];

        if ($files === []) {
            throw new RuntimeException("Skill dosyası yok: {$directory}");
        }

        $skills = [];
        foreach ($files as $file) {
            $skill = $this->parse($file);
            $skills[$skill->name] = $skill;
        }

        foreach ($skills as $skill) {
            foreach ($skill->requires as $required) {
                if (! isset($skills[$required])) {
                    throw new RuntimeException("{$skill->name}: bilinmeyen gerektirir: {$required}");
                }
            }
        }

        return $skills;
    }

    private function parse(string $file): Skill
    {
        $text = str_replace("\r\n", "\n", (string) file_get_contents($file));

        if (! preg_match('/\A---\n(.*?)\n---\n(.*)\z/s', $text, $parts)) {
            throw new RuntimeException(basename($file).': ön bilgi (--- … ---) yok');
        }

        $meta = [];
        foreach (explode("\n", $parts[1]) as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if (! preg_match('/^([a-z_]+):\s*(.*)$/u', $line, $m) || ! in_array($m[1], self::KEYS, true)) {
                throw new RuntimeException(basename($file).": geçersiz satır: {$line}");
            }
            $meta[$m[1]] = $this->value(trim($m[2]));
        }

        $name = (string) ($meta['ad'] ?? '');
        if ($name !== basename($file, '.md')) {
            throw new RuntimeException(basename($file).": ad dosya adıyla aynı olmalı ({$name})");
        }

        $list = fn (string $key) => array_values(array_map('strval', (array) ($meta[$key] ?? [])));

        return new Skill(
            name: $name,
            when: (string) ($meta['ne_zaman'] ?? ''),
            tools: $list('araclar'),
            always: ($meta['her_zaman'] ?? false) === true,
            isDefault: ($meta['varsayilan'] ?? false) === true,
            channels: $list('kanallar') ?: ['widget'],
            triggers: $list('tetikler'),
            conditions: $list('kosullar'),
            requires: $list('gerektirir'),
            order: (int) ($meta['sira'] ?? 100),
            body: $this->body($parts[2]),
        );
    }

    // Gövde: paragraflar boş satırla ayrılır; paragraf içindeki satır sonları boşluk olur (dosyada okunaklı kırpma serbest).
    private function body(string $text): string
    {
        $paragraphs = preg_split('/\n\s*\n/', trim($text)) ?: [];

        return implode("\n\n", array_map(fn (string $p) => trim(preg_replace('/\s*\n\s*/', ' ', trim($p)) ?? ''), $paragraphs));
    }

    // Değer: [a, b] liste, true / false, sayı, düz metin.
    private function value(string $raw): mixed
    {
        if (str_starts_with($raw, '[') && str_ends_with($raw, ']')) {
            $inner = trim(substr($raw, 1, -1));

            return $inner === '' ? [] : array_map('trim', explode(',', $inner));
        }

        return match (true) {
            $raw === 'true' => true,
            $raw === 'false' => false,
            ctype_digit($raw) => (int) $raw,
            default => $raw,
        };
    }
}
