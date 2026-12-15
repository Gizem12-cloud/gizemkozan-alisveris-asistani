<?php

namespace Tests\Unit;

use Tests\Concerns\UsesTestStore;
use App\Services\ChatTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCatalogTrees;
use Tests\TestCase;

class ConversationFieldsTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestStore;
    use CreatesCatalogTrees;

    // --- Bir alanın cevabı diğerlerini silmez (sığ/derin ikiz) ---

    public function test_gender_answer_keeps_price_and_type_in_shallow_tree(): void
    {
        $this->assertGenderAnswerKeepsPriceAndType($this->createClothingTree());
    }

    public function test_gender_answer_keeps_price_and_type_in_deep_tree(): void
    {
        $this->assertGenderAnswerKeepsPriceAndType($this->createClothingTree(deep: true));
    }

    // --- Soru döngüsü (STATE.md → Açık riskler → "Soru döngüsü", ekran görüntüsü B) ---

    public function test_ust_giyim_question_loop_resolves_in_shallow_tree(): void
    {
        $this->assertUstGiyimLoopResolves($this->createClothingTree());
    }

    public function test_ust_giyim_question_loop_resolves_in_deep_tree(): void
    {
        $this->assertUstGiyimLoopResolves($this->createClothingTree(deep: true));
    }

    public function test_group_answer_after_gender_only_message_keeps_gender(): void
    {
        $tree = $this->createClothingTree(deep: true);
        $tools = $this->storeTools();

        $state = $this->say($tools, $tools->emptyState(), 'kadın');
        [$state] = $this->ask($tools, $state);
        $state = $this->say($tools, $state, 'alt giyim');
        [, $question] = $this->ask($tools, $state);

        // Kusur 2: "alt giyim" iki dalda da var; sıfırlanmaz, sadece kadın dalı kalır.
        $byLabel = collect($question['options'])->keyBy('label');
        $this->assertEqualsCanonicalizing(['Pantolon', 'Etek'], $byLabel->keys()->all());
        $this->assertSame([$tree['kadinPantolon']->id], $byLabel['Pantolon']['value']);
    }

    public function test_gender_change_keeps_type_and_price(): void
    {
        $tree = $this->createClothingTree();
        $tools = $this->storeTools();

        $state = $this->say($tools, $tools->emptyState(), 'kadın tişört 1000 tl altı');
        $state = $this->say($tools, $state, 'erkek olsun');

        $this->assertSame('erkek', $state['gender']);
        $this->assertSame([$tree['erkekTisort']->id], $this->candidateIds($state));
        $this->assertSame(1000.0, $state['max_price']);
    }

    // Karar K1-A: tür değişince sadece cinsiyet korunur; renk, marka, fiyat ve soru sayacı sıfırlanır.
    public function test_type_change_keeps_only_gender(): void
    {
        $tree = $this->createClothingTree();
        $this->createColoredProduct($tree['erkekMont'], 'Kuzey Erkek Mont', 'Siyah', 1500, 'Kuzey');
        $tools = $this->storeTools();

        $state = $this->say($tools, $tools->emptyState(), 'siyah kuzey erkek mont 2000 tl altı');
        $state = $this->say($tools, $state, 'pantolon');

        $this->assertSame('erkek', $state['gender']);
        $this->assertSame([$tree['erkekPantolon']->id], $this->candidateIds($state));
        $this->assertNull($state['color']);
        $this->assertNull($state['brand']);
        $this->assertNull($state['max_price']);
        $this->assertSame([], $state['asked_types']);
    }

    // --- Soru sınırı: cevaplanmayan soru da sayılır ---

    public function test_unanswered_questions_count_toward_three_question_cap(): void
    {
        $tree = $this->createClothingTree();
        $tools = $this->storeTools();

        $state = $this->say($tools, $tools->emptyState(), 'tişört');

        foreach ([1, 2, 3] as $asked) {
            [$state] = $this->ask($tools, $state);
            $state = $this->say($tools, $state, 'bilmiyorum');
            $this->assertCount($asked, $state['asked_types']);
            $this->assertNull($state['pending_question']);
        }

        $decision = $tools->decideNextStep($state);

        $this->assertSame('show_products', $decision['action']);
        $this->assertEqualsCanonicalizing(
            [$tree['kadinTisort']->id, $tree['erkekTisort']->id],
            $decision['filters']['category_ids']
        );
    }

    // --- Renkten türeyen sorunun cevabı rengi silmez (Dilim 2 canlı gözlem b) ---

    public function test_gender_answer_to_color_question_keeps_color(): void
    {
        $tree = $this->createClothingTree();
        $this->createColoredProduct($tree['kadinTisort'], 'Sarı Kadın Tişört', 'Sarı');
        $this->createColoredProduct($tree['erkekTisort'], 'Sarı Erkek Tişört', 'Sarı');
        $tools = $this->storeTools();

        $state = $this->say($tools, $tools->emptyState(), 'sarı ürün var mı');
        [$state, $question] = $this->ask($tools, $state);
        $this->assertEqualsCanonicalizing(['Kadın Tişört', 'Erkek Tişört'], array_column($question['options'], 'label'));

        $state = $this->say($tools, $state, 'erkek');

        $this->assertSame([$tree['erkekTisort']->id], $this->candidateIds($state));
        $this->assertSame('Sarı', $state['color']);
    }

    public function test_type_answer_to_color_question_keeps_color(): void
    {
        $tree = $this->createClothingTree();
        $this->createColoredProduct($tree['kadinTisort'], 'Sarı Kadın Tişört', 'Sarı');
        $this->createColoredProduct($tree['canta'], 'Sarı Çanta', 'Sarı');
        $this->createColoredProduct($tree['erkekTisort'], 'Siyah Erkek Tişört', 'Siyah');
        $tools = $this->storeTools();

        $state = $this->say($tools, $tools->emptyState(), 'sarı ürün var mı');
        [$state, $question] = $this->ask($tools, $state);
        $this->assertEqualsCanonicalizing(['Tişört', 'Çanta'], array_column($question['options'], 'label'));

        // "tişört" iki dalda var ama seçenek sadece kadın tişörtü; sıfırlanmaz, renk kalır.
        $state = $this->say($tools, $state, 'tişört');

        $this->assertSame([$tree['kadinTisort']->id], $this->candidateIds($state));
        $this->assertSame('Sarı', $state['color']);
    }

    private function assertGenderAnswerKeepsPriceAndType(array $tree): void
    {
        $tools = $this->storeTools();

        $state = $this->say($tools, $tools->emptyState(), '1000 TL altı tişört');
        [$state, $question] = $this->ask($tools, $state);
        $this->assertSame('gender', $question['type']);

        $state = $this->say($tools, $state, 'kadın');

        $this->assertSame('kadin', $state['gender']);
        $this->assertSame([$tree['kadinTisort']->id], $this->candidateIds($state));
        $this->assertSame(1000.0, $state['max_price']);
        $this->assertNull($state['pending_question']);
        $this->assertSame(['gender'], $state['asked_types']);

        $decision = $tools->decideNextStep($state);

        $this->assertSame('show_products', $decision['action']);
        $this->assertSame([$tree['kadinTisort']->id], $decision['filters']['category_ids']);
        $this->assertSame(1000.0, $decision['filters']['max_price']);
    }

    private function assertUstGiyimLoopResolves(array $tree): void
    {
        $tools = $this->storeTools();

        $state = $this->say($tools, $tools->emptyState(), 'üst giyim');
        [$state, $question] = $this->ask($tools, $state);
        $this->assertSame('gender', $question['type']);

        $state = $this->say($tools, $state, 'kadın');
        [$state, $question] = $this->ask($tools, $state);

        // Kadın/Erkek tekrar sorulmaz; kadın üst giyimin türleri sorulur.
        $this->assertSame('subtype', $question['type']);
        $byLabel = collect($question['options'])->keyBy('label');
        $this->assertEqualsCanonicalizing(['Tişört', 'Gömlek'], $byLabel->keys()->all());
        $this->assertSame([$tree['kadinTisort']->id], $byLabel['Tişört']['value']);

        $state = $this->say($tools, $state, 'tişört');
        $decision = $tools->decideNextStep($state);

        $this->assertSame('show_products', $decision['action']);
        $this->assertSame([$tree['kadinTisort']->id], $decision['filters']['category_ids']);
        $this->assertSame(['gender', 'subtype'], $state['asked_types']);
    }

    // Controller'ın yaptığı gibi: soru sorulunca pending_question'a yazılır.
    private function ask(ChatTools $tools, array $state): array
    {
        $decision = $tools->decideNextStep($state);
        $this->assertSame('ask_question', $decision['action']);
        $this->assertNotNull($decision['question']);
        $state['pending_question'] = $decision['question'];

        return [$state, $decision['question']];
    }

    private function say(ChatTools $tools, array $state, string $message): array
    {
        return $tools->mergeState($state, $tools->extractFilters($message), $message);
    }

    private function candidateIds(array $state): array
    {
        return array_column($state['category_candidates'], 'id');
    }
}