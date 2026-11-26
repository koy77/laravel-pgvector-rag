<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $dimensions = (int) config('kb.embeddings.dimensions', 1024);

        DB::statement('CREATE EXTENSION IF NOT EXISTS vector');

        Schema::create('page_card_vectors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('page_card_id')->constrained('page_cards')->cascadeOnDelete();
            $table->string('kind', 16);          // question | summary | intent
            $table->string('ref_key', 120);      // intent:identify:unknown, question, summary
            $table->string('model', 80);         // embedding model the vector belongs to
            $table->timestamps();

            $table->unique(['page_card_id', 'ref_key', 'model']);
            $table->index(['kind', 'model']);
        });

        // The column is created in raw SQL: its width is part of the embedding
        // contract, and it must be the same width the provider returns.
        DB::statement("ALTER TABLE page_card_vectors ADD COLUMN embedding vector({$dimensions}) NOT NULL");

        DB::statement('CREATE INDEX page_card_vectors_embedding_idx ON page_card_vectors USING hnsw (embedding vector_cosine_ops)');
    }

    public function down(): void
    {
        Schema::dropIfExists('page_card_vectors');
    }
};
