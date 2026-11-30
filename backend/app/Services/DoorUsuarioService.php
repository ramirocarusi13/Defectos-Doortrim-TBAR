<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** Usuarios y sesiones de la pagina /defectos. */
class DoorUsuarioService
{
    private const HORAS_SESION = 12;
    private const INTENTOS = 5;          // por usuario
    private const BLOQUEO_SEGUNDOS = 300;

    public static function normalizar(string $usuario): string
    {
        return Str::lower(trim($usuario));
    }

    /** @return array{token: string, usuario: object} */
    public static function entrar(string $usuario, string $clave): array
    {
        $usuario = self::normalizar($usuario);
        $llave = 'door-login:' . $usuario;
        if (RateLimiter::tooManyAttempts($llave, self::INTENTOS)) {
            throw new \RuntimeException('Demasiados intentos con ese usuario. Esperá 5 minutos.', 429);
        }
        $u = DB::table('eol_door_usuarios')->where('usuario', $usuario)->first();
        // Siempre se verifica un hash, asi el tiempo no delata si el usuario existe.
        $bien = Hash::check($clave, $u->password ?? '$2y$12$KIXQyq1rJz0nq0y3s1lE8uQ8o0n7pG1v3m9b5W2cR4dT6fH8jK0La');
        if (!$u || !$bien || !(int) $u->activo) {
            RateLimiter::hit($llave, self::BLOQUEO_SEGUNDOS);
            throw new \RuntimeException('Usuario o contraseña incorrectos', 401);
        }
        RateLimiter::clear($llave);
        $token = Str::random(64);
        DB::table('eol_door_sesiones')->where('vence_at', '<', now())->delete();
        DB::table('eol_door_sesiones')->insert([
            'usuario_id' => $u->id, 'token' => hash('sha256', $token),
            'vence_at' => now()->addHours(self::HORAS_SESION), 'created_at' => now(),
        ]);
        DB::table('eol_door_usuarios')->where('id', $u->id)->update(['ultimo_ingreso' => now()]);
        return ['token' => $token, 'usuario' => $u];
    }

    /** Usuario ACTIVO dueño del token, o null. Se consulta en cada pedido. */
    public static function delToken(?string $token): ?object
    {
        if (!$token) {
            return null;
        }
        return DB::table('eol_door_sesiones as s')
            ->join('eol_door_usuarios as u', 'u.id', '=', 's.usuario_id')
            ->where('s.token', hash('sha256', $token))
            ->where('s.vence_at', '>', now())
            ->where('u.activo', 1)
            ->first(['u.id', 'u.usuario', 'u.nombre', 'u.password', 'u.admin', 'u.debe_cambiar']);
    }

    public static function salir(?string $token): void
    {
        if ($token) {
            DB::table('eol_door_sesiones')->where('token', hash('sha256', $token))->delete();
        }
    }

    public static function cambiarClave(object $u, string $actual, string $nueva, string $token): void
    {
        if (!Hash::check($actual, $u->password)) {
            throw new \RuntimeException('La contraseña actual no es correcta', 422);
        }
        if ($actual === $nueva) {
            throw new \RuntimeException('La contraseña nueva tiene que ser distinta', 422);
        }
        DB::transaction(function () use ($u, $nueva, $token) {
            DB::table('eol_door_usuarios')->where('id', $u->id)->update(['password' => Hash::make($nueva), 'debe_cambiar' => 0, 'updated_at' => now()]);
            // Se cierran las demas sesiones de ese usuario.
            DB::table('eol_door_sesiones')->where('usuario_id', $u->id)->where('token', '<>', hash('sha256', $token))->delete();
        });
    }

    public static function listar(): array
    {
        return DB::table('eol_door_usuarios')->orderByDesc('activo')->orderBy('nombre')
            ->get(['id', 'usuario', 'nombre', 'admin', 'activo', 'debe_cambiar', 'ultimo_ingreso'])
            ->map(fn ($u) => [
                'id' => (int) $u->id, 'usuario' => $u->usuario, 'nombre' => $u->nombre, 'admin' => (bool) (int) $u->admin,
                'activo' => (bool) (int) $u->activo, 'debe_cambiar' => (bool) (int) $u->debe_cambiar,
                'ultimo_ingreso' => $u->ultimo_ingreso ? substr((string) $u->ultimo_ingreso, 0, 16) : null,
            ])->all();
    }

    public static function crear(string $usuario, string $nombre, string $clave, bool $admin, bool $debeCambiar = true): int
    {
        $usuario = self::normalizar($usuario);
        if (DB::table('eol_door_usuarios')->where('usuario', $usuario)->exists()) {
            throw new \RuntimeException("Ya existe el usuario \"{$usuario}\"", 422);
        }
        return DB::table('eol_door_usuarios')->insertGetId([
            'usuario' => $usuario, 'nombre' => trim($nombre), 'password' => Hash::make($clave), 'admin' => $admin ? 1 : 0,
            'activo' => 1, 'debe_cambiar' => $debeCambiar ? 1 : 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Cambia nombre, permiso, estado y, si viene, pone una contraseña provisoria. */
    public static function modificar(int $id, array $d, object $quien): void
    {
        DB::transaction(function () use ($id, $d, $quien) {
            // Se bloquean todos los admin: dos a la vez no pueden dejar el sistema sin ninguno.
            $admins = DB::table('eol_door_usuarios')->where('admin', 1)->where('activo', 1)->lockForUpdate()->pluck('id')->map(fn ($x) => (int) $x);
            $u = DB::table('eol_door_usuarios')->where('id', $id)->lockForUpdate()->first();
            if (!$u) {
                throw new \RuntimeException('Ese usuario no existe', 404);
            }
            $sigueAdmin = $d['admin'] && $d['activo'];
            if ((int) $quien->id === $id && !$sigueAdmin) {
                throw new \RuntimeException('No podés sacarte a vos mismo el permiso ni darte de baja', 422);
            }
            if (!$sigueAdmin && $admins->count() === 1 && $admins->contains($id)) {
                throw new \RuntimeException('Tiene que quedar al menos un administrador', 422);
            }
            $cambios = ['nombre' => trim($d['nombre']), 'admin' => $d['admin'] ? 1 : 0, 'activo' => $d['activo'] ? 1 : 0, 'updated_at' => now()];
            if (!empty($d['password'])) {
                $cambios += ['password' => Hash::make($d['password']), 'debe_cambiar' => 1];
            }
            DB::table('eol_door_usuarios')->where('id', $id)->update($cambios);
            if (!$d['activo'] || (!empty($d['password']) && (int) $quien->id !== $id)) {
                DB::table('eol_door_sesiones')->where('usuario_id', $id)->delete();
            }
        });
    }
}
