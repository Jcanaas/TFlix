<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Minuto de la película en el que suena una pista de una banda sonora, propuesto por una persona.
        Schema::create('bso_minutos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('obra', 100);   // clave de la obra: tmdb-pelicula-ID o tmdb-serie-ID
            $table->unsignedBigInteger('album_id');   // álbum de Apple Music (iTunes)
            $table->string('pista', 150);
            $table->unsignedInteger('segundos');
            $table->timestamps();
            $table->unique(['user_id', 'obra', 'album_id', 'pista']);   // una propuesta por persona y pista (se puede corregir)
            $table->index(['obra', 'album_id']);
        });

        // Confirmaciones (+1) o rechazos (-1) de otras personas.
        Schema::create('bso_minuto_votos', function (Blueprint $table) {
            $table->foreignId('minuto_id')->constrained('bso_minutos')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->tinyInteger('valor');
            $table->timestamps();
            $table->primary(['minuto_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bso_minuto_votos');
        Schema::dropIfExists('bso_minutos');
    }
};
