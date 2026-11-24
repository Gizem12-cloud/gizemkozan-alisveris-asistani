<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Mimari revizyon 5 (2026-11-24): mağaza bilgi sayfalarının parçaları (RAG). Satır = (mağaza, sayfa adresi, parça sırası,
// model). page_hash: sayfanın çıkarılmış metninin özeti — değişmeyen sayfa yeniden gömülmez.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
        DB::statement(<<<'SQL'
            CREATE TABLE store_documents (
                id bigserial PRIMARY KEY,
                store_id bigint NOT NULL REFERENCES stores(id) ON DELETE CASCADE,
                url varchar(500) NOT NULL,
                title varchar(200) NOT NULL,
                chunk_index smallint NOT NULL,
                text text NOT NULL,
                page_hash char(64) NOT NULL,
                embedding vector(1024) NOT NULL,
                model varchar(100) NOT NULL,
                created_at timestamp(0) NULL,
                updated_at timestamp(0) NULL,
                CONSTRAINT store_documents_unique UNIQUE (store_id, url, chunk_index, model)
            )
        SQL);
        DB::statement('CREATE INDEX store_documents_store_model_index ON store_documents (store_id, model)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS store_documents');
    }
};
