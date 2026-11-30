<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lista de defectos de door trim (tabla eol_door_catalogo). La leen las tablets y el
 * celular (GET eol-door/defectos) y la edita Calidad desde la pagina /defectos. Un
 * defecto nunca se borra: se quita (activo = 0), asi lo ya cargado conserva su id.
 */
class DoorCatalogoService
{
    public const RANGOS = ['A', 'B', 'C'];

    /** id => [nombre en pantalla, tipo_pieza, prefijo del codigo] */
    public const PIEZAS = [
        'PANEL'     => ['PANEL', 'PANEL', 'P'],
        'ARM_REST'  => ['ARM REST', 'ARM_REST', 'AR'],
        'GARNISH'   => ['GARNISH', 'GARNISH', 'G'],
        // tipo_pieza propio: las apps viejas lo ignoran (no se mezcla con el panel).
        'ORNAMENTO' => ['ORNAMENTO', 'ORNAMENTO', 'O'],
    ];

    public const GRUPOS = [
        'APARIENCIA'     => ['Apariencia', 'FACC15'],
        'FUNCIONAL'      => ['Funcional', 'EF4444'],
        'ENSAMBLE'       => ['Ensamble', '3B82F6'],
        'ESPECIFICACION' => ['Especificación', 'A855F7'],
    ];

    /** Puestos donde puede salir un defecto: clave => nombre. */
    public static function puestos(): array
    {
        $out = [];
        foreach ((array) config('door.puestos_defectos') as $k => $v) {
            $out[(string) $k] = $v;
        }
        return $out;
    }

    /** Todavia no se corrio la migracion: se usa el archivo de siempre. */
    public static function instalado(): bool
    {
        return Schema::hasTable('eol_door_catalogo');
    }

    /**
     * Lista para la app, con la misma forma de siempre. $puesto: solo los defectos de ese
     * puesto. Sin puesto (apps que todavia no lo mandan): los de las tablets.
     */
    public static function paraApp(?string $puesto): array
    {
        $validos = array_map('strval', array_keys(self::puestos()));
        $pedidos = in_array($puesto, $validos, true) ? [$puesto] : array_values(array_diff($validos, ['ESCANEO']));
        // Los criticos (A) arriba de todo en la lista.
        $filas = DB::table('eol_door_catalogo')->where('activo', 1)
            ->orderByRaw("CASE WHEN rango = 'A' THEN 0 ELSE 1 END")->orderBy('orden')->orderBy('id')->get();

        $piezas = [];
        foreach (self::PIEZAS as $id => [$nombre, $tipo]) {
            $piezas[$id] = ['id' => $id, 'tipo_pieza' => $tipo, 'nombre' => $nombre, 'defectos' => []];
        }
        foreach ($filas as $f) {
            if (!isset($piezas[$f->pieza]) || !array_intersect($pedidos, json_decode($f->puestos, true) ?: [])) {
                continue;
            }
            $piezas[$f->pieza]['defectos'][] = [
                'id' => $f->falla_id, 'codigo' => $f->codigo, 'nombre' => $f->nombre, 'rango' => $f->rango, 'grupo' => $f->grupo,
            ];
        }
        $data = [
            'fuente' => 'Pagina /defectos',
            'grupos' => array_map(fn ($k, $g) => ['id' => $k, 'nombre' => $g[0], 'color' => $g[1]], array_keys(self::GRUPOS), self::GRUPOS),
            'piezas' => array_values($piezas),
        ];
        // Cambia si cambia cualquier cosa de lo que ve ESTE puesto.
        return $data + ['version' => md5(json_encode($data))];
    }

    public static function paraEditar(): array
    {
        return [
            'defectos' => DB::table('eol_door_catalogo')->orderBy('orden')->orderBy('id')->get()->map(fn ($f) => self::fila($f))->values(),
            'piezas'   => array_map(fn ($k, $p) => ['id' => $k, 'nombre' => $p[0]], array_keys(self::PIEZAS), self::PIEZAS),
            'grupos'   => array_map(fn ($k, $g) => ['id' => $k, 'nombre' => $g[0]], array_keys(self::GRUPOS), self::GRUPOS),
            'puestos'  => array_map(fn ($k, $n) => ['id' => (string) $k, 'nombre' => $n], array_keys(self::puestos()), self::puestos()),
        ];
    }

    public static function crear(array $d, object $user): array
    {
        return DB::transaction(function () use ($d, $user) {
            $delaPieza = DB::table('eol_door_catalogo')->where('pieza', $d['pieza'])->lockForUpdate()->get();
            self::exigirNombreLibre($delaPieza, $d['nombre'], null);
            $prefijo = self::PIEZAS[$d['pieza']][2];
            // Numero siguiente: el mayor usado en esa pieza (tambien en los quitados) + 1.
            $nro = 1 + (int) $delaPieza->max(fn ($f) => max((int) preg_replace('/\D/', '', $f->codigo), (int) preg_replace('/^.*-/', '', $f->falla_id)));
            $id = DB::table('eol_door_catalogo')->insertGetId([
                'pieza' => $d['pieza'], 'falla_id' => "{$d['pieza']}-{$nro}", 'codigo' => $prefijo . $nro, 'nombre' => $d['nombre'],
                'rango' => $d['rango'], 'grupo' => $d['grupo'], 'puestos' => json_encode($d['puestos']), 'activo' => 1,
                'orden' => 1 + (int) DB::table('eol_door_catalogo')->max('orden'), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $fila = self::fila(DB::table('eol_door_catalogo')->find($id));
            self::registrar($id, 'ALTA', null, $fila, $user);
            return $fila;
        });
    }

    public static function cambiar(int $id, array $d, object $user): array
    {
        return DB::transaction(function () use ($id, $d, $user) {
            $actual = DB::table('eol_door_catalogo')->where('id', $id)->lockForUpdate()->first();
            if (!$actual) {
                throw new \RuntimeException('Ese defecto no existe', 404);
            }
            $antes = self::fila($actual);
            if ($antes['version'] !== $d['version']) {
                throw new \RuntimeException('Otra persona cambió este defecto recién. Volvé a abrirlo para ver cómo quedó.', 409);
            }
            if ($d['activo']) {
                $delaPieza = DB::table('eol_door_catalogo')->where('pieza', $actual->pieza)->get();
                self::exigirNombreLibre($delaPieza, $d['nombre'], $id);
            }
            DB::table('eol_door_catalogo')->where('id', $id)->update([
                'nombre' => $d['nombre'], 'rango' => $d['rango'], 'grupo' => $d['grupo'],
                'puestos' => json_encode($d['puestos']), 'activo' => $d['activo'] ? 1 : 0, 'updated_at' => now(),
            ]);
            $fila = self::fila(DB::table('eol_door_catalogo')->find($id));
            $accion = $antes['activo'] === $fila['activo'] ? 'CAMBIO' : ($fila['activo'] ? 'REPONER' : 'QUITAR');
            self::registrar($id, $accion, $antes, $fila, $user);
            return $fila;
        });
    }

    public static function historial(): array
    {
        return DB::table('eol_door_catalogo_log as l')
            ->join('eol_door_catalogo as c', 'c.id', '=', 'l.catalogo_id')
            ->orderByDesc('l.id')->limit(100)
            ->get(['l.accion', 'l.antes', 'l.despues', 'l.usuario_nombre', 'l.created_at', 'c.pieza', 'c.codigo', 'c.nombre'])
            ->map(fn ($l) => [
                'fecha' => substr((string) $l->created_at, 0, 16), 'usuario' => $l->usuario_nombre, 'accion' => $l->accion,
                'pieza' => self::PIEZAS[$l->pieza][0] ?? $l->pieza, 'codigo' => $l->codigo, 'nombre' => $l->nombre,
                'antes' => json_decode((string) $l->antes, true), 'despues' => json_decode((string) $l->despues, true),
            ])->all();
    }

    private static function exigirNombreLibre($filas, string $nombre, ?int $salvo): void
    {
        $norm = fn ($t) => Str::upper(Str::ascii(trim((string) $t)));
        foreach ($filas as $f) {
            if ((int) $f->activo && (int) $f->id !== $salvo && $norm($f->nombre) === $norm($nombre)) {
                throw new \RuntimeException("Esa pieza ya tiene el defecto \"{$f->nombre}\" ({$f->codigo})", 422);
            }
        }
    }

    private static function registrar(int $id, string $accion, ?array $antes, array $despues, object $user): void
    {
        $json = fn ($x) => $x === null ? null : json_encode(array_diff_key($x, ['version' => 1]), JSON_UNESCAPED_UNICODE);
        DB::table('eol_door_catalogo_log')->insert([
            'catalogo_id' => $id, 'accion' => $accion, 'antes' => $json($antes), 'despues' => $json($despues),
            'usuario_id' => $user->id, 'usuario_nombre' => $user->nombre, 'created_at' => now(),
        ]);
    }

    private static function fila(object $f): array
    {
        $d = [
            'id' => (int) $f->id, 'pieza' => $f->pieza, 'codigo' => $f->codigo, 'nombre' => $f->nombre, 'rango' => $f->rango,
            'grupo' => $f->grupo, 'puestos' => json_decode($f->puestos, true) ?: [], 'activo' => (bool) (int) $f->activo,
        ];
        return $d + ['version' => md5(json_encode($d))];
    }
}
