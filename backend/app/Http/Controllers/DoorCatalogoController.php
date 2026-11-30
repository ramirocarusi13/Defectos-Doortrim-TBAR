<?php

namespace App\Http\Controllers;

use App\Services\DoorCatalogoService as Catalogo;
use App\Services\DoorUsuarioService as Usuarios;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Pagina /defectos: lista de defectos de door trim, con usuario y contraseña propios. */
class DoorCatalogoController extends Controller
{
    private const CLAVE = ['required', 'string', 'min:8', 'max:72'];
    private const TEXTOS = [
        'nombre.required'    => 'Escribí el nombre',
        'nombre.min'         => 'El nombre es muy corto',
        'nombre.max'         => 'El nombre es muy largo',
        'puestos.required'   => 'Elegí al menos un puesto',
        'usuario.required'   => 'Escribí el usuario',
        'usuario.regex'      => 'El usuario va sin espacios: letras, números, punto o guion (3 a 40)',
        'password.required'  => 'Escribí la contraseña',
        'password.min'       => 'La contraseña tiene que tener 8 caracteres o más',
        'password.max'       => 'La contraseña es muy larga (hasta 72)',
        'current_password.required' => 'Escribí tu contraseña actual',
    ];

    // ------------------------------------------------------------------ sesion
    public function login(Request $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            $usuario = $request->input('usuario');
            $clave = $request->input('password');
            if (!is_string($usuario) || !is_string($clave) || trim($usuario) === '' || $clave === '' || strlen($usuario) > 40 || strlen($clave) > 200) {
                throw new \RuntimeException('Escribí tu usuario y tu contraseña', 422);
            }
            $r = Usuarios::entrar($usuario, $clave);
            return ['token' => $r['token']] + $this->perfil($r['usuario']);
        });
    }

    public function salir(Request $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            Usuarios::salir($this->token($request));
            return null;
        });
    }

    public function clave(Request $request): JsonResponse
    {
        return $this->conUsuario($request, function ($u) use ($request) {
            $d = $request->validate(['current_password' => ['required', 'string', 'max:200'], 'password' => self::CLAVE], self::TEXTOS);
            Usuarios::cambiarClave($u, $d['current_password'], $d['password'], (string) $this->token($request));
            return null;
        }, false, true);
    }

    // ------------------------------------------------------------------ lista
    public function index(Request $request): JsonResponse
    {
        return $this->conUsuario($request, fn ($u) => Catalogo::paraEditar() + ['yo' => $this->perfil($u)]);
    }

    public function historial(Request $request): JsonResponse
    {
        return $this->conUsuario($request, fn () => Catalogo::historial());
    }

    public function store(Request $request): JsonResponse
    {
        return $this->conUsuario($request, fn ($u) => Catalogo::crear($this->defecto($request, [
            'pieza' => ['required', 'string', Rule::in(array_keys(Catalogo::PIEZAS))],
        ]), $u));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->conUsuario($request, fn ($u) => Catalogo::cambiar($id, $this->defecto($request, [
            'activo'  => ['required', 'boolean'],
            'version' => ['required', 'string', 'size:32'],
        ]), $u));
    }

    // ------------------------------------------------------------------ usuarios
    public function usuarios(Request $request): JsonResponse
    {
        return $this->conUsuario($request, fn () => Usuarios::listar(), true);
    }

    public function crearUsuario(Request $request): JsonResponse
    {
        return $this->conUsuario($request, function () use ($request) {
            $d = $request->validate([
                'usuario'  => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{3,40}$/'],
                'nombre'   => ['required', 'string', 'min:2', 'max:120'],
                'password' => self::CLAVE,
                'admin'    => ['required', 'boolean'],
            ], self::TEXTOS);
            Usuarios::crear($d['usuario'], $d['nombre'], $d['password'], (bool) $d['admin']);
            return Usuarios::listar();
        }, true);
    }

    public function modificarUsuario(Request $request, int $id): JsonResponse
    {
        return $this->conUsuario($request, function ($u) use ($request, $id) {
            $d = $request->validate([
                'nombre'   => ['required', 'string', 'min:2', 'max:120'],
                'admin'    => ['required', 'boolean'],
                'activo'   => ['required', 'boolean'],
                'password' => ['nullable', 'string', 'min:8', 'max:72'],
            ], self::TEXTOS);
            Usuarios::modificar($id, $d, $u);
            return Usuarios::listar();
        }, true);
    }

    // ------------------------------------------------------------------ comunes
    /**
     * El token va en X-Door-Token y no en Authorization: Passport (que corre antes, en el
     * limite de pedidos) borra ese encabezado cuando el token no es suyo.
     */
    private function token(Request $request): ?string
    {
        $t = $request->header('X-Door-Token');
        return is_string($t) && strlen($t) === 64 ? $t : null;
    }

    private function perfil(object $u): array
    {
        return ['nombre' => $u->nombre, 'usuario' => $u->usuario, 'admin' => (bool) (int) $u->admin, 'debe_cambiar' => (bool) (int) $u->debe_cambiar];
    }

    private function defecto(Request $request, array $extra): array
    {
        $d = $request->validate($extra + [
            'nombre'    => ['required', 'string', 'min:2', 'max:80'],
            'rango'     => ['required', 'string', Rule::in(Catalogo::RANGOS)],
            'grupo'     => ['required', 'string', Rule::in(array_keys(Catalogo::GRUPOS))],
            'puestos'   => ['required', 'array', 'min:1'],
            'puestos.*' => ['string', 'distinct', Rule::in(array_map('strval', array_keys(Catalogo::puestos())))],
        ], self::TEXTOS);
        $d['nombre'] = trim(preg_replace('/\s+/u', ' ', $d['nombre']));
        $d['puestos'] = array_values($d['puestos']);
        return $d;
    }

    /**
     * Exige sesion vigente de un usuario activo en CADA pedido. Con contraseña provisoria
     * solo se puede cambiar la contraseña.
     */
    private function conUsuario(Request $request, callable $fn, bool $soloAdmin = false, bool $provisoriaOk = false): JsonResponse
    {
        return $this->responder(function () use ($request, $fn, $soloAdmin, $provisoriaOk) {
            $u = Usuarios::delToken($this->token($request));
            if (!$u) {
                throw new \RuntimeException('La sesión venció: entrá de nuevo', 401);
            }
            if ((int) $u->debe_cambiar && !$provisoriaOk) {
                throw new \RuntimeException('Primero cambiá tu contraseña provisoria', 403);
            }
            if ($soloAdmin && !(int) $u->admin) {
                throw new \RuntimeException('Solo un administrador puede manejar los usuarios', 403);
            }
            return $fn($u);
        });
    }

    private function responder(callable $fn): JsonResponse
    {
        try {
            if (!Catalogo::instalado() || !Schema::hasTable('eol_door_usuarios')) {
                throw new \RuntimeException('Faltan crear las tablas en el servidor (migraciones)', 503);
            }
            return response()->json(['error' => false, 'data' => $fn()]);
        } catch (ValidationException $e) {
            return $this->error(collect($e->errors())->flatten()->first() ?: 'Datos inválidos', 422);
        } catch (\Throwable $e) {
            // PDOException tambien es RuntimeException: solo se muestran los nuestros.
            if (get_class($e) === \RuntimeException::class && in_array($e->getCode(), [401, 403, 404, 409, 422, 429, 503], true)) {
                return $this->error($e->getMessage(), $e->getCode());
            }
            Log::error('DoorCatalogo: ' . $e->getMessage());
            return $this->error('No se pudo completar. Probá de nuevo.', 500);
        }
    }

    private function error(string $mensaje, int $codigo): JsonResponse
    {
        return response()->json(['error' => true, 'data' => null, 'message' => $mensaje], $codigo);
    }
}
