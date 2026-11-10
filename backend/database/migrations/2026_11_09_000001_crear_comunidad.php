<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resenas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('pelicula_id', 100);
            $table->string('titulo');
            $table->unsignedTinyInteger('puntuacion');
            $table->text('texto');
            $table->timestamps();
            $table->unique(['user_id', 'pelicula_id']);
            $table->index('pelicula_id');
        });

        Schema::create('favoritos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('pelicula_id', 100);
            $table->string('titulo');
            $table->timestamps();
            $table->unique(['user_id', 'pelicula_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('favoritos');
        Schema::dropIfExists('resenas');
    }
};
