<?php

namespace App\Services;

// Kapsamdaki (site ya da mağaza) aktif kategori ağacı, kelime düzeyinde eşleştirme için bellekte; ChatTools
// istek başına bir kez kurar (tek sorgu). Kataloğa özgü varsayım yok: derinlik, isim kalıbı ya da kayıt
// sırası kullanılmaz.
//
// Cinsiyet düğümü: adında sabit cinsiyet kelimelerinden biri geçen düğüm, ağacın HERHANGİ bir seviyesinde.
// Kelime adından atılır: "Kadın" → tür adı yok (sadece cinsiyet); "Kadın Ayakkabı" → tür adı "Ayakkabı",
// cinsiyet kadın. "A & B" adlarında her taraf ayrı ad ("Kazak & Triko" → "kazak" ya da "triko").
class CategoryIndex
{
    // Genel Türkçe kullanım (STATE.md → Dilim 2 alanlar planı → K2). Değerler: kadin / erkek / unisex.
    public const GENDER_WORDS = [
        'kadin' => 'kadin', 'bayan' => 'kadin',
        'erkek' => 'erkek', 'bay' => 'erkek',
        'unisex' => 'unisex', 'uniseks' => 'unisex',
    ];

    // Unisex düğümü istenen her cinsiyetle birlikte kalır.
    public const UNISEX = 'unisex';

    // id => ['name', 'parent_id', 'own_gender', 'gender_display', 'stripped_name', 'phrases' => [[[kök...], ...], ...]]
    private array $nodes = [];

    // id => [çocuk id, ...] (sadece aktifler)
    private array $children = [];

    // id => kadin|erkek|unisex|null — düğümün kendisinden ya da en yakın atasından
    private array $gender = [];

    // Kategori adlarındaki normalize kelimeler (yazım düzeltmesinin sözlüğü)
    private array $vocabulary = [];

    private bool $hasGenderNodes = false;

    private array $leafCache = [];

    // $categories: id, name, parent_id alanları olan aktif kategoriler (ebeveyni kapsam dışında ya da
    // pasif olan düğüm kök sayılır).
    public function __construct(iterable $categories)
    {
        foreach ($categories as $category) {
            $this->nodes[(int) $category->id] = $this->describe((int) $category->id, (string) $category->name, $category->parent_id);
        }

        ksort($this->nodes);

        foreach ($this->nodes as $id => &$node) {
            if ($node['parent_id'] !== null && ! isset($this->nodes[$node['parent_id']])) {
                $node['parent_id'] = null;
            }
        }
        unset($node);

        foreach ($this->nodes as $id => $node) {
            $this->children[$id] ??= [];

            if ($node['parent_id'] !== null) {
                $this->children[$node['parent_id']][] = $id;
            }

            foreach (TurkishText::words($node['name']) as $word) {
                $this->vocabulary[$word] = true;
            }
        }

        foreach (array_keys($this->nodes) as $id) {
            $this->gender[$id] = $this->inheritedGender($id);
            $this->hasGenderNodes = $this->hasGenderNodes || $this->nodes[$id]['own_gender'] !== null;
        }
    }

    public function has(int $id): bool
    {
        return isset($this->nodes[$id]);
    }

    public function name(int $id): string
    {
        return $this->nodes[$id]['name'];
    }

    // Adından cinsiyet kelimesi atılmış hali ("Kadın Ayakkabı" → "Ayakkabı", "Kadın" → "").
    public function strippedName(int $id): string
    {
        return $this->nodes[$id]['stripped_name'];
    }

    public function parentId(int $id): ?int
    {
        return $this->nodes[$id]['parent_id'];
    }

    public function genderOf(int $id): ?string
    {
        return $this->gender[$id] ?? null;
    }

    // Katalogda cinsiyet düğümü yoksa cinsiyet alanı oluşmaz (mesajdaki "kadın" yok sayılır).
    public function hasGenderNodes(): bool
    {
        return $this->hasGenderNodes;
    }

    // Düğüm (ya da cinsiyetsizse altındaki yapraklardan biri) istenen cinsiyete uyuyor mu? Uyan: aynı
    // cinsiyet, unisex ya da cinsiyetsiz.
    public function fitsGender(int $id, string $gender): bool
    {
        $own = $this->gender[$id] ?? null;

        if ($own !== null) {
            return $this->genderMatches($own, $gender);
        }

        foreach ($this->leavesUnder($id) as $leaf) {
            if ($this->genderMatches($this->gender[$leaf] ?? null, $gender)) {
                return true;
            }
        }

        return false;
    }

    public function genderMatches(?string $nodeGender, string $wanted): bool
    {
        return $nodeGender === null || $nodeGender === $wanted || $nodeGender === self::UNISEX;
    }

    // Katalogdaki yazılışıyla cinsiyet kelimesi ("Kadın", "Bayan"); en küçük id'li cinsiyet düğümünden.
    public function genderDisplay(string $gender): string
    {
        foreach ($this->nodes as $node) {
            if ($node['own_gender'] === $gender) {
                return $node['gender_display'];
            }
        }

        return mb_convert_case($gender, MB_CASE_TITLE, 'UTF-8');
    }

    // Bir cinsiyetin en üstteki düğümleri (ataları cinsiyetsiz): sadece cinsiyet söylendiğinde adaylar.
    public function topGenderNodes(string $gender): array
    {
        $ids = [];

        foreach ($this->nodes as $id => $node) {
            $parent = $node['parent_id'];

            if ($node['own_gender'] === $gender && ($parent === null || $this->gender[$parent] === null)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function vocabulary(): array
    {
        return array_keys($this->vocabulary);
    }

    // $id, $ancestorId'nin kendisi ya da altında mı?
    public function isUnder(int $id, int $ancestorId): bool
    {
        $seen = [];

        for ($current = $id; $current !== null && ! isset($seen[$current]); $current = $this->nodes[$current]['parent_id'] ?? null) {
            if ($current === $ancestorId) {
                return true;
            }

            $seen[$current] = true;
        }

        return false;
    }

    // Düğümün altındaki aktif yapraklar (kendisi yapraksa kendisi), id sırasıyla.
    public function leavesUnder(int $id, array $visiting = []): array
    {
        if (isset($this->leafCache[$id])) {
            return $this->leafCache[$id];
        }

        $children = array_filter($this->children[$id] ?? [], fn (int $child) => ! isset($visiting[$child])); // bozuk veride döngüye karşı

        if ($children === []) {
            return $this->leafCache[$id] = [$id];
        }

        $leaves = [];
        foreach ($children as $child) {
            array_push($leaves, ...$this->leavesUnder($child, $visiting + [$id => true]));
        }

        sort($leaves);

        return $this->leafCache[$id] = $leaves;
    }

    // Kökten düğüme (kendisi dahil) cinsiyet kelimesi atılmış adlar; adı tamamen cinsiyet olan düğüm
    // atlanır: "Giyim > Kadın > Üst Giyim > Tişört" → [Giyim, Üst Giyim, Tişört].
    public function strippedPath(int $id): array
    {
        $names = [];
        $seen = [];

        for ($current = $id; $current !== null && ! isset($seen[$current]); $current = $this->nodes[$current]['parent_id']) {
            $seen[$current] = true;

            if ($this->nodes[$current]['stripped_name'] !== '') {
                array_unshift($names, $this->nodes[$current]['stripped_name']);
            }
        }

        return $names;
    }

    // Mesaj kelimelerinde kategori adı ifadelerini ve cinsiyet kelimelerini bulur.
    // matches: [[başlangıç, uzunluk, düğüm id], ...] — bir kelimeyi daha uzun bir ifade kapsıyorsa kısa
    // eşleşme atılır ("spor ayakkabı" varken "ayakkabı" tek başına sayılmaz).
    // consumed: eşleşmede ya da cinsiyet olarak kullanılan kelime konumları.
    // gender: mesajdaki tek cinsiyet değeri (katalogda cinsiyet düğümü yoksa ya da iki farklı değer varsa null).
    public function match(array $words): array
    {
        $wordStems = array_map(fn (string $word) => array_flip(TurkishText::stems($word)), $words);
        $found = [];

        foreach ($this->nodes as $id => $node) {
            foreach ($node['phrases'] as $phrase) {
                $length = count($phrase);

                for ($start = 0; $start + $length <= count($words); $start++) {
                    for ($offset = 0; $offset < $length; $offset++) {
                        if (! $this->sharesStem($wordStems[$start + $offset], $phrase[$offset])) {
                            continue 2;
                        }
                    }

                    $found[] = [$start, $length, $id];
                }
            }
        }

        usort($found, fn (array $a, array $b) => [$b[1], $a[0], $a[2]] <=> [$a[1], $b[0], $b[2]]);

        $coverage = [];
        $matches = [];

        foreach ($found as [$start, $length, $id]) {
            for ($position = $start; $position < $start + $length; $position++) {
                if (($coverage[$position] ?? 0) > $length) {
                    continue 2;
                }
            }

            $matches[] = [$start, $length, $id];

            for ($position = $start; $position < $start + $length; $position++) {
                $coverage[$position] = max($coverage[$position] ?? 0, $length);
            }
        }

        $consumed = array_keys($coverage);
        $genders = [];

        if ($this->hasGenderNodes()) {
            foreach ($wordStems as $position => $stems) {
                if (isset($coverage[$position])) {
                    continue;
                }

                foreach (array_keys($stems) as $stem) {
                    if (isset(self::GENDER_WORDS[$stem])) {
                        $genders[self::GENDER_WORDS[$stem]] = true;
                        $consumed[] = $position;
                    }
                }
            }
        }

        return [
            'matches' => $matches,
            'consumed' => array_values(array_unique($consumed)),
            'gender' => count($genders) === 1 ? array_key_first($genders) : null,
        ];
    }

    // Eşleşmelerden adaylar: eşleşen düğümlerden en özel olanlar (eşleşen bir torunu olmayanlar). Aday
    // olmayan eşleşmeler (üst düğümler, ör. "spor giyim") adayları kendi altındakilere daraltır — hepsini
    // elemiyorsa. Sonuç id sırasıyla; seçim kayıt sırasına bağlı değil.
    public function candidates(array $matches): array
    {
        $matched = array_values(array_unique(array_column($matches, 2)));

        $candidates = array_values(array_filter($matched, function (int $id) use ($matched): bool {
            foreach ($matched as $other) {
                if ($other !== $id && $this->isUnder($other, $id)) {
                    return false;
                }
            }

            return true;
        }));

        $spans = [];
        foreach ($matches as [$start, $length, $id]) {
            $spans["{$start}:{$length}"][] = $id;
        }

        foreach ($spans as $ancestors) {
            if (array_intersect($ancestors, $candidates) !== []) {
                continue;
            }

            $narrowed = array_values(array_filter($candidates, function (int $candidate) use ($ancestors): bool {
                foreach ($ancestors as $ancestor) {
                    if ($this->isUnder($candidate, $ancestor)) {
                        return true;
                    }
                }

                return false;
            }));

            if ($narrowed !== []) {
                $candidates = $narrowed;
            }
        }

        sort($candidates);

        return $candidates;
    }

    private function describe(int $id, string $name, mixed $parentId): array
    {
        $genders = [];
        $display = null;
        $phrases = [];
        $strippedParts = [];

        foreach (explode('&', $name) as $part) {
            $original = preg_split('/[^\p{L}\p{M}]+/u', $part, -1, PREG_SPLIT_NO_EMPTY);
            $kept = [];
            $phrase = [];

            foreach ($original as $word) {
                $normalized = TurkishText::normalize($word);

                if (isset(self::GENDER_WORDS[$normalized])) {
                    $genders[self::GENDER_WORDS[$normalized]] = true;
                    $display ??= $word;

                    continue;
                }

                $kept[] = $word;
                $phrase[] = array_flip(TurkishText::stems($normalized));
            }

            if ($phrase !== []) {
                $phrases[] = $phrase;
                $strippedParts[] = implode(' ', $kept);
            }
        }

        // Adında iki farklı cinsiyet geçen düğüm ("Kadın & Erkek") cinsiyetsiz sayılır.
        $ownGender = count($genders) === 1 ? array_key_first($genders) : null;

        return [
            'name' => $name,
            'parent_id' => $parentId !== null ? (int) $parentId : null,
            'own_gender' => $ownGender,
            'gender_display' => $ownGender !== null ? $display : null,
            'stripped_name' => implode(' & ', $strippedParts),
            'phrases' => $phrases,
        ];
    }

    private function inheritedGender(int $id): ?string
    {
        $seen = [];

        for ($current = $id; $current !== null && ! isset($seen[$current]); $current = $this->nodes[$current]['parent_id']) {
            $seen[$current] = true;

            if ($this->nodes[$current]['own_gender'] !== null) {
                return $this->nodes[$current]['own_gender'];
            }
        }

        return null;
    }

    private function sharesStem(array $wordStems, array $phraseStems): bool
    {
        foreach ($phraseStems as $stem => $_) {
            if (isset($wordStems[$stem])) {
                return true;
            }
        }

        return false;
    }
}
