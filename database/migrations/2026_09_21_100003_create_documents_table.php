<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Документы в базе знаний. Жизненный цикл индексации — статус; замена файла —
через новую version (пайплайн этапа 2 пересоздаёт чанки и атомарно переключает).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_id')->constrained()->cascadeOnDelete();
            $table->string('original_name');
            $table->string('mime', 100);
            // Путь на диске (storage/documents/...) — файл переживает переиндексацию.
            $table->string('path');
            $table->string('checksum', 64);
            $table->string('status', 20)->default('queued')->index();
            $table->unsignedInteger('version')->default(1);
            $table->text('error')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Дубликат внутри базы отсекаем по содержимому; один файл допустим в разных базах.
            $table->unique(['collection_id', 'checksum']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
