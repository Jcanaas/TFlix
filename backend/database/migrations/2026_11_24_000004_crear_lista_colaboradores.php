<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Listas con colaboradores: la persona invitada acepta antes de poder añadir o quitar títulos. Autorizado por el usuario el 2026-11-24.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lista_colaboradores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lista_id')->constrained('listas')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();   // la persona invitada
            $table->string('estado', 10)->default('pendiente');   // pendiente | aceptada
            $table->timestamps();
            $table->unique(['lista_id', 'user_id']);
            $table->index(['user_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lista_colaboradores');
    }
};
