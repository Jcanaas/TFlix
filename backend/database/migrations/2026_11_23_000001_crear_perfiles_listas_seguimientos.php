<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Perfil social (foto, banner y estado), listas de títulos y seguimientos. Dos usuarios que se siguen mutuamente son amigos.
 * Autorizado por el usuario el 2026-11-23.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar')->nullable();
            $table->string('banner')->nullable();
            $table->string('estado', 140)->nullable();
        });

        Schema::create('listas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('nombre', 80);
            $table->string('descripcion', 500)->nullable();
            $table->boolean('principal')->default(false);   // «Mi lista»: una por usuario, no se borra
            $table->timestamps();
            $table->index(['user_id', 'principal']);
        });

        Schema::create('lista_elementos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lista_id')->constrained('listas')->cascadeOnDelete();
            $table->string('clave', 100);   // claveItem: catálogo-tipo-id
            $table->string('titulo');
            $table->string('poster')->nullable();
            $table->string('fecha_estreno', 10)->nullable();
            $table->timestamps();
            $table->unique(['lista_id', 'clave']);
        });

        Schema::create('seguimientos', function (Blueprint $table) {
            $table->foreignId('seguidor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('seguido_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['seguidor_id', 'seguido_id']);
            $table->index('seguido_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seguimientos');
        Schema::dropIfExists('lista_elementos');
        Schema::dropIfExists('listas');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['avatar', 'banner', 'estado']);
        });
    }
};
