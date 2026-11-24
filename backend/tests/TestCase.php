<?php

namespace Tests;

use App\AI\Embeddings\EmbeddingModel;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Fakes\FakeEmbeddingModel;

abstract class TestCase extends BaseTestCase
{
    // Mimari revizyon 4: hiçbir test gerçek gömme modeline (Ollama bge-m3) gitmez — her testte sahte model (CLAUDE.md:
    // testler gerçek Ollama'ya gitmez). Test kendi örneğine erişmek isterse: app(EmbeddingModel::class).
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->singleton(EmbeddingModel::class, fn () => new FakeEmbeddingModel);
    }
}
