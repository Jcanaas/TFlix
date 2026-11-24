<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comentarios (hasta 500 caracteres) y «me gusta» únicos en las reseñas. Autorizado por el usuario el 2026-11-24.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comentarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resena_id')->constrained('resenas')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('texto', 500);
            $table->timestamps();
            $table->index(['resena_id', 'id']);
        });

        Schema::create('me_gusta', function (Blueprint $table) {
            $table->foreignId('resena_id')->constrained('resenas')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['resena_id', 'user_id']);   // un «me gusta» por persona y reseña
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('me_gusta');
        Schema::dropIfExists('comentarios');
    }
};
