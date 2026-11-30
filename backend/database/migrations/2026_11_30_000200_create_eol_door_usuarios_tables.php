<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usuarios de la pagina /defectos (usuario y contrasena propios, aparte de los codigos
 * de operario) y sus sesiones. El primer administrador se crea con:
 *   php artisan door:usuario <usuario> "<Nombre y apellido>"
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('eol_door_usuarios')) {
            Schema::create('eol_door_usuarios', function (Blueprint $table) {
                $table->id();
                $table->string('usuario', 40)->unique();
                $table->string('nombre', 120);
                $table->string('password', 255);              // hash
                $table->boolean('admin')->default(false);     // puede administrar usuarios
                $table->boolean('activo')->default(true);
                $table->boolean('debe_cambiar')->default(true); // contrasena provisoria
                $table->dateTime('ultimo_ingreso')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('eol_door_sesiones')) {
            Schema::create('eol_door_sesiones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usuario_id')->index();
                $table->string('token', 64)->unique();        // sha256: el token no se guarda
                $table->dateTime('vence_at');
                $table->dateTime('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('eol_door_sesiones');
        Schema::dropIfExists('eol_door_usuarios');
    }
};
