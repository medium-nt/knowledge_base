<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Фидбек на ответ (порт smt_ai_chat_feedback из 05kbm): один отзыв на ответ
 * (unique), голос 1/-1, комментарий, статус триажа.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chat_message_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->smallInteger('vote'); // 1 = полезно, -1 = неточно
            $table->text('comment')->nullable();
            // Триаж куратором: new → dismissed (шум) | resolved (документ поправлен / создан проверенный ответ).
            $table->string('triage_status', 20)->default('new')->index();
            $table->foreignId('triaged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('triaged_at')->nullable();
            $table->timestamps();

            $table->index(['triage_status', 'vote']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback');
    }
};
