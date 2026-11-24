<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visitas por título, títulos y episodios vistos, y el título (y póster) en cada reseña para poder enseñarla fuera de su ficha.
 * Autorizado por el usuario el 2026-11-24.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitas', function (Blueprint $table) {
            $table->string('clave', 100)->primary();   // claveItem: catálogo-tipo-id
            $table->unsignedBigInteger('total')->default(0);
            $table->timestamps();
        });

        Schema::create('vistos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('clave', 100);
            $table->string('marca', 20)->default('');   // '' = película o serie entera; «T1E3» = un episodio
            $table->timestamps();
            $table->unique(['user_id', 'clave', 'marca']);
        });

        Schema::table('resenas', function (Blueprint $table) {
            $table->string('pelicula_titulo')->nullable();
            $table->string('pelicula_poster')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('resenas', function (Blueprint $table) {
            $table->dropColumn(['pelicula_titulo', 'pelicula_poster']);
        });
        Schema::dropIfExists('vistos');
        Schema::dropIfExists('visitas');
    }
};
