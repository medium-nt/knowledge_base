<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Проверенные ответы (слой самоисправления): канонический вопрос + переформулировки +
 * проверенный ответ куратора. Матчатся семантически ДО векторного поиска.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dimension = (int) config('rag.embedding_dimension', 1024);

        Schema::create('corrections', function (Blueprint $table) use ($dimension) {
            $table->id();
            $table->foreignId('collection_id')->constrained()->cascadeOnDelete();
            $table->text('question');
            // Переформулировки того же вопроса (участвуют в матче вместе с question).
            $table->jsonb('aliases')->nullable();
            $table->mediumText('answer_html');
            // Фрагменты-обоснования: список chunk_id.
            $table->jsonb('chunk_ids')->nullable();
            if (DB::connection()->getDriverName() === 'pgsql') {
                $table->vector('question_embedding', $dimension)->nullable();
            } else {
                $table->text('question_embedding')->nullable();
            }
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX corrections_embedding_hnsw ON corrections USING hnsw (question_embedding vector_cosine_ops)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('corrections');
    }
};
