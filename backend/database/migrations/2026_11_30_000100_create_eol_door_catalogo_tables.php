<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lista de defectos de door trim editable desde la pagina /defectos (antes salia del
 * archivo resources/data/defectos-doortrim.json, que se toma como carga inicial).
 *   eol_door_catalogo      un defecto por pieza, con rango, categoria y en que puestos sale
 *   eol_door_catalogo_log  quien cambio que y cuando
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('eol_door_catalogo_log')) {
            Schema::create('eol_door_catalogo_log', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('catalogo_id')->index();
                $table->string('accion', 20);                 // ALTA / CAMBIO / QUITAR / REPONER
                $table->text('antes')->nullable();
                $table->text('despues')->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->string('usuario_nombre', 120)->nullable();
                $table->dateTime('created_at');
            });
        }
        if (Schema::hasTable('eol_door_catalogo')) {
            return;
        }
        Schema::create('eol_door_catalogo', function (Blueprint $table) {
            $table->id();
            $table->string('pieza', 20)->index();             // PANEL / ARM_REST / GARNISH / ORNAMENTO
            $table->string('falla_id', 60)->unique();         // id que guarda el defecto (PANEL-2)
            $table->string('codigo', 10);                     // lo que se dibuja en la foto (P2)
            $table->string('nombre', 80);
            $table->string('rango', 1);                       // A (critico) / B / C
            $table->string('grupo', 20);                      // APARIENCIA / FUNCIONAL / ENSAMBLE / ESPECIFICACION
            $table->string('puestos', 200);                   // json: ["1","2","ESCANEO"]
            $table->boolean('activo')->default(true);
            $table->unsignedInteger('orden')->default(0);
            $table->timestamps();
        });

        $json = json_decode((string) @file_get_contents(resource_path('data/defectos-doortrim.json')), true);
        $todos = array_map('strval', array_keys((array) config('door.puestos_defectos')));
        $ahora = now();
        $filas = [];
        // Carga inicial: el arm rest va en UNA lista (antes con / sin cover, que la app
        // ya juntaba) y el ornamento arranca con una copia de la del panel.
        $agregar = function (string $pieza, array $d, string $fallaId, string $codigo) use (&$filas, $todos, $ahora) {
            $clave = $pieza . '|' . Str::upper(Str::ascii($d['nombre']));
            if (isset($filas[$clave])) {
                return;
            }
            $puestos = match ($pieza) {
                'ORNAMENTO' => ['ESCANEO'],
                'ARM_REST'  => $todos,
                default     => array_values(array_diff($todos, ['ESCANEO'])),
            };
            $filas[$clave] = [
                'pieza' => $pieza, 'falla_id' => $fallaId, 'codigo' => $codigo, 'nombre' => $d['nombre'],
                'rango' => $d['rango'], 'grupo' => $d['grupo'], 'puestos' => json_encode($puestos),
                'activo' => true, 'orden' => count($filas) + 1, 'created_at' => $ahora, 'updated_at' => $ahora,
            ];
        };
        foreach ($json['piezas'] ?? [] as $p) {
            $pieza = str_starts_with($p['id'], 'ARM_REST') ? 'ARM_REST' : $p['id'];
            foreach ($p['defectos'] as $d) {
                $agregar($pieza, $d, $d['id'], $d['codigo']);
            }
        }
        foreach ($json['piezas'] ?? [] as $p) {
            if ($p['id'] === 'PANEL') {
                foreach ($p['defectos'] as $i => $d) {
                    $agregar('ORNAMENTO', $d, 'ORNAMENTO-' . ($i + 1), 'O' . ($i + 1));
                }
            }
        }
        foreach (array_chunk(array_values($filas), 50) as $lote) {
            DB::table('eol_door_catalogo')->insert($lote);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('eol_door_catalogo');
        Schema::dropIfExists('eol_door_catalogo_log');
    }
};
