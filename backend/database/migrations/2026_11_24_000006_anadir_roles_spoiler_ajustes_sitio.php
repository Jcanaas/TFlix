<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Roles (usuario | admin; el superadmin se reconoce por TFLIX_SUPERADMIN_EMAIL), reseñas marcadas como spoiler y ajustes del sitio
 * (por ahora la película destacada del inicio). Autorizado por el usuario el 2026-11-24.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('rol', 12)->default('usuario');
        });
        Schema::table('resenas', function (Blueprint $table) {
            $table->boolean('spoiler')->default(false);
        });
        Schema::create('ajustes_sitio', function (Blueprint $table) {
            $table->string('clave', 50)->primary();
            $table->text('valor');   // JSON
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ajustes_sitio');
        Schema::table('resenas', function (Blueprint $table) {
            $table->dropColumn('spoiler');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('rol');
        });
    }
};
