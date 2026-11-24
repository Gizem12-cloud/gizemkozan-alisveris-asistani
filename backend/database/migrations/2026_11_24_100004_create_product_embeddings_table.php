<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Mimari revizyon 4 (2026-11-24): pgvector + ürün vektörleri. Postgres imajında pgvector olmalı (docker/pgsql/Dockerfile);
// yoksa açık bir mesajla durur (yarım şema bırakmaz). Satır = (mağaza, ürün, model) başına bir vektör; metin ve özeti
// (hash) de saklanır: catalog:embed sadece metni değişenleri yeniden gömer.
return new class extends Migration
{
    public function up(): void
    {
        $available = DB::selectOne("SELECT 1 AS ok FROM pg_available_extensions WHERE name = 'vector'");

        if ($available === null) {
            throw new RuntimeException('pgvector bu Postgres\'te kurulu değil. Önce Sail\'in pgsql imajını backend/docker/pgsql/Dockerfile ile değiştirin (KARARLAR.md → "Mimari revizyon" → 4).');
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS vector');

        DB::statement(<<<'SQL'
            CREATE TABLE product_embeddings (
                id bigserial PRIMARY KEY,
                store_id bigint NOT NULL REFERENCES stores(id) ON DELETE CASCADE,
                product_id bigint NOT NULL REFERENCES products(id) ON DELETE CASCADE,
                text text NOT NULL,
                hash char(64) NOT NULL,
                embedding vector(1024) NOT NULL,
                model varchar(100) NOT NULL,
                created_at timestamp(0) NULL,
                updated_at timestamp(0) NULL,
                CONSTRAINT product_embeddings_product_model_unique UNIQUE (product_id, model)
            )
        SQL);
        DB::statement('CREATE INDEX product_embeddings_store_model_index ON product_embeddings (store_id, model)');
        // Kosinüs benzerliği için HNSW (büyük kataloglarda); küçük katalogda planlayıcı tam taramayı seçebilir.
        DB::statement('CREATE INDEX product_embeddings_embedding_hnsw ON product_embeddings USING hnsw (embedding vector_cosine_ops)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS product_embeddings');
        // Eklenti bırakılır: başka tablolar (store_documents) da kullanıyor olabilir.
    }
};
