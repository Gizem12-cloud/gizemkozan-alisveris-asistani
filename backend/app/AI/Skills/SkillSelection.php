<?php

namespace App\AI\Skills;

// Mimari revizyon 3: bir model çağrısı için seçilen skill'ler (sıralı). instructions() sistem metninin talimat kısmı;
// toolNames() modele açılacak araçlar. Veri kısımları (sayfa bağlamı, gösterilen ürünler, profil, geçmiş özeti) skill
// değildir, kod ekler.
final class SkillSelection
{
    /** @param list<Skill> $skills */
    public function __construct(public readonly array $skills)
    {
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(fn (Skill $skill) => $skill->name, $this->skills);
    }

    public function instructions(): string
    {
        return implode("\n\n", array_map(fn (Skill $skill) => $skill->body, $this->skills));
    }

    /** @return list<string> */
    public function toolNames(): array
    {
        return array_values(array_unique(array_merge([], ...array_map(fn (Skill $skill) => $skill->tools, $this->skills))));
    }

    // ChatTools::definitions()'tan sadece seçilen araçlar (sıra korunur).
    public function filterTools(array $definitions): array
    {
        $names = $this->toolNames();

        return array_values(array_filter($definitions, fn (array $definition) => in_array($definition['function']['name'] ?? null, $names, true)));
    }

    public function has(string $name): bool
    {
        return in_array($name, $this->names(), true);
    }
}
