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
        Schema::create('page_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_page_id')->unique()->constrained('document_pages')->cascadeOnDelete();
            $table->text('question');
            $table->text('summary');
            $table->text('body')->nullable();
            $table->jsonb('intents')->default('[]');
            $table->string('status', 16)->default('ready');
            $table->boolean('include')->default(true);
            $table->string('review_status', 16)->default('approved');
            $table->timestamps();

            $table->index(['status', 'include']);
        });

        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('This demo requires PostgreSQL with the pgvector extension.');
        }

        // A generated column keeps the text index in sync with the card without a
        // trigger or an application-side hook. "simple" is deliberate: the corpus
        // mixes languages, so stemming is left to the embedding channels.
        DB::statement(<<<'SQL'
            ALTER TABLE page_cards
            ADD COLUMN search_vector tsvector
            GENERATED ALWAYS AS (
                to_tsvector('simple', coalesce(question, '') || ' ' || coalesce(summary, '') || ' ' || coalesce(body, ''))
            ) STORED
        SQL);

        DB::statement('CREATE INDEX page_cards_search_vector_idx ON page_cards USING gin (search_vector)');
    }

    public function down(): void
    {
        Schema::dropIfExists('page_cards');
    }
};
