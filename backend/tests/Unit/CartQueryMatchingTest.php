<?php

namespace Tests\Unit;

use App\Services\ChatTools;
use Tests\TestCase;

class CartQueryMatchingTest extends TestCase
{
    public function test_matches_common_cart_query_phrasings_and_bare_sepetim(): void
    {
        $tools = new ChatTools();

        $this->assertTrue($tools->matchCartIntent('sepetimde ne var'));
        $this->assertTrue($tools->matchCartIntent('sepetimi göster'));
        $this->assertTrue($tools->matchCartIntent('sepette neler var'));
        $this->assertTrue($tools->matchCartIntent('sepetim içinde ne var'));
        $this->assertTrue($tools->matchCartIntent('sepetim'));
    }

    public function test_does_not_match_add_or_remove_from_cart_phrasings(): void
    {
        $tools = new ChatTools();

        $this->assertFalse($tools->matchCartIntent('sepete ekle'));
        $this->assertFalse($tools->matchCartIntent('sepetten çıkar'));
        $this->assertFalse($tools->matchCartIntent('sepetten sil'));
    }

    public function test_does_not_match_messages_without_the_cart_root_word(): void
    {
        $tools = new ChatTools();

        $this->assertFalse($tools->matchCartIntent('kulaklık arıyorum'));
        $this->assertFalse($tools->matchCartIntent('bugün deprem oldu'));
    }
}