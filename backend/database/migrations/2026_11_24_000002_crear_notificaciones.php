<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos dentro de la app: «X te ha empezado a seguir» y «tu amigo ha reseñado…». Solo los ve su destinatario.
 * Autorizado por el usuario el 2026-11-24.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notificaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();   // quien recibe el aviso
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();   // quien lo provoca
            $table->string('tipo', 20);   // seguidor | resena
            $table->string('clave', 100)->default('');   // título reseñado (vacío en seguidor)
            $table->string('titulo', 255)->nullable();
            $table->timestamp('leida_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'actor_id', 'tipo', 'clave']);   // seguir y dejar de seguir, o editar una reseña, no repite el aviso
            $table->index(['user_id', 'leida_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificaciones');
    }
};
