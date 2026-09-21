<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Фрагменты документов с эмбеддингами. На pgsql — колонка vector(N) и HNSW-индекс
 * (косинусное расстояние); на sqlite (юнит-тесты) — текстовая заглушка, векторная
 * логика в тестах не участвует.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dimension = (int) config('rag.embedding_dimension', 1024);

        Schema::create('chunks', function (Blueprint $table) use ($dimension) {
            $table->id();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->text('text');
            // Страница/раздел/заголовок для ссылки на источник в ответе.
            $table->jsonb('meta')->nullable();
            if (DB::connection()->getDriverName() === 'pgsql') {
                $table->vector('embedding', $dimension)->nullable();
            } else {
                $table->text('embedding')->nullable();
            }
            $table->timestamps();

            $table->unique(['document_id', 'position']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            // Порог отсечения: pgvector <=> — расстояние (меньше = лучше).
            DB::statement('CREATE INDEX chunks_embedding_hnsw ON chunks USING hnsw (embedding vector_cosine_ops)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chunks');
    }
};
