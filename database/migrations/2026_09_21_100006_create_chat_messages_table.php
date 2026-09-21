<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Диалоги: вопрос/ответ с снимком использованных источников, расходом токенов,
 * стоимостью и флагами самоисправления (low_confidence — авто-флаг для триажа,
 * is_verified — ответ отдан из проверенных).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->uuid('session_id')->nullable()->index();
            $table->foreignId('collection_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('question');
            $table->mediumText('answer')->nullable();
            // Снимок: [{chunk_id, document_id, label, score}] — база разбора ошибок.
            $table->jsonb('sources')->nullable();
            $table->unsignedInteger('tokens_prompt')->default(0);
            $table->unsignedInteger('tokens_completion')->default(0);
            $table->unsignedInteger('tokens_total')->default(0);
            $table->decimal('cost', 10, 4)->default(0);
            $table->string('provider', 50)->nullable();
            $table->string('model', 100)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->text('error')->nullable();
            // Ответ из проверенных (Correction), минуя векторный поиск.
            $table->boolean('is_verified')->default(false);
            $table->foreignId('correction_id')->nullable()->constrained()->nullOnDelete();
            // Авто-флаг: лучший скор релевантности ниже порога — кандидат в триаж.
            $table->boolean('low_confidence')->default(false)->index();
            $table->timestamps();

            $table->index(['collection_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_messages');
    }
};
