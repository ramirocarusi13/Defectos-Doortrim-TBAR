<?php

namespace App\Console\Commands;

use App\Services\DoorUsuarioService as Usuarios;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Crea un usuario de la pagina /defectos, o le cambia la contraseña si ya existe. Queda
 * administrador (maneja usuarios) salvo con --editor (solo edita defectos).
 */
class DoorUsuario extends Command
{
    protected $signature = 'door:usuario {usuario} {nombre?} {--editor : solo edita defectos, no maneja usuarios}';
    protected $description = 'Crea (o le cambia la clave a) un usuario de la pagina /defectos';

    public function handle(): int
    {
        $usuario = Usuarios::normalizar((string) $this->argument('usuario'));
        if (!preg_match('/^[a-z0-9._-]{3,40}$/', $usuario)) {
            $this->error('El usuario va sin espacios: letras, numeros, punto o guion (3 a 40).');
            return 1;
        }
        $clave = (string) $this->secret('Contrasena (no se ve al escribir)');
        if ($clave === '' || strlen($clave) > 72) {
            $this->error('La contrasena no puede estar vacia ni pasar de 72. No se cambio nada.');
            return 1;
        }
        if (!hash_equals($clave, (string) $this->secret('Repetila'))) {
            $this->error('No coinciden. No se cambio nada.');
            return 1;
        }
        $admin = !$this->option('editor');
        $queda = $admin ? 'administrador' : 'editor';
        $u = DB::table('eol_door_usuarios')->where('usuario', $usuario)->first();
        if ($u) {
            DB::table('eol_door_usuarios')->where('id', $u->id)->update(['password' => Hash::make($clave), 'admin' => $admin ? 1 : 0, 'activo' => 1, 'debe_cambiar' => 0, 'updated_at' => now()]);
            DB::table('eol_door_sesiones')->where('usuario_id', $u->id)->delete();
            $this->info("Listo: '{$usuario}' ya existia, quedo como {$queda} con la contrasena nueva.");
        } else {
            Usuarios::crear($usuario, (string) ($this->argument('nombre') ?: $usuario), $clave, $admin, false);
            $this->info("Listo: {$queda} '{$usuario}' creado.");
        }
        return 0;
    }
}
