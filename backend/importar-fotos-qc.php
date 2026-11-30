<?php
/**
 * Carga a /config las fotos de QC que vienen en el repo (deploy-iis), ya preparadas:
 *   nuevopuestodoor -> modelos "NP <SD> <POS> <MANO>"   (celular en modo escaneo)
 *   fotos-tablets   -> modelos "REAL <SD> <POS> <MANO>" (tablets: DoorQrService las usa
 *                      antes que las demas)
 * Archivos: "<SD> <POS> <MANO> - <VISTA>.jpg" (ej. "A3L FR LH - CARA A.jpg").
 *
 *   php importar-fotos-qc.php
 *
 * Son modelos aparte: no tocan los que ya estan y importar-fotos-doortrim.php no los
 * pisa. Deja copia de la config en storage/app antes de guardar.
 */
require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\FactoryConfig;

$juegos = [
    ['carpeta' => 'nuevopuestodoor', 'prefijo' => 'NP', 'id' => 'model-np-', 'orden' => ['CARA SUPER A' => 1, 'CARA A' => 2, 'CARA B' => 3]],
    ['carpeta' => 'fotos-tablets', 'prefijo' => 'REAL', 'id' => 'model-dr-', 'orden' => ['CARA A' => 1, 'CARA SUPER A' => 2]],
];
foreach ($juegos as &$j) {
    $j['grupos'] = [];
    foreach (glob(__DIR__ . "/../deploy-iis/{$j['carpeta']}/*.jpg") as $f) {
        if (preg_match('/^([A-Z][A-Z0-9]{1,4}) (FR|RR) (LH|RH) - (.+)$/', strtoupper(pathinfo($f, PATHINFO_FILENAME)), $m)) {
            $j['grupos']["$m[1] $m[2] $m[3]"][] = ['archivo' => $f, 'vista' => $m[4], 'orden' => $j['orden'][$m[4]] ?? 9];
        }
    }
    if (!$j['grupos']) {
        fwrite(STDERR, "No hay fotos en deploy-iis/{$j['carpeta']}\n");
        exit(1);
    }
    ksort($j['grupos']);
}
unset($j);
$row = FactoryConfig::query()->where('key', 'active')->first();
if (!$row) {
    fwrite(STDERR, "No hay factory-config activa.\n");
    exit(1);
}
$cfg = $row->data;
$backup = storage_path('app/factory-config-' . date('Ymd-His') . '.json');
file_put_contents($backup, json_encode($cfg, JSON_UNESCAPED_UNICODE));

$esNuestro = fn ($id) => (bool) preg_match('/^model-(np|dr)-/', (string) $id);
$models = array_values(array_filter($cfg['models'] ?? [], fn ($m) => !$esNuestro($m['id'] ?? '')));
$images = array_values(array_filter($cfg['modelImages'] ?? [], fn ($i) => !$esNuestro($i['modelId'] ?? '')));
$version = date('YmdHis');
foreach ($juegos as $j) foreach ($j['grupos'] as $nombre => $fotos) {
    usort($fotos, fn ($a, $b) => $a['orden'] <=> $b['orden']);
    $carpeta = $j['prefijo'] . '_' . str_replace(' ', '_', $nombre);
    $destino = public_path("uploads/modelos/{$carpeta}");
    @mkdir($destino, 0777, true);
    $id = $j['id'] . strtolower(str_replace(' ', '-', $nombre));
    $models[] = ['lineIds' => [], 'subLineIds' => [], 'active' => true, 'id' => $id, 'code' => "{$j['prefijo']} {$nombre}", 'name' => "{$j['prefijo']} {$nombre}"];
    foreach ($fotos as $i => $v) {
        $archivo = str_replace(' ', '_', $v['vista']) . '.jpg';
        if (!copy($v['archivo'], "{$destino}/{$archivo}")) {
            fwrite(STDERR, "No se pudo copiar {$v['archivo']}: no se guardo nada.\n");
            exit(1);
        }
        $images[] = [
            'defectIds' => [], 'active' => true, 'imageDataUrl' => null,
            'remotePath' => "modelos/{$carpeta}/{$archivo}?v={$version}",
            'viewCode' => '-' . str_replace(' ', '_', $v['vista']),
            'viewName' => $v['vista'], 'name' => $v['vista'],
            'sequence' => $i + 1, 'id' => "img-{$id}-" . ($i + 1), 'modelId' => $id,
        ];
    }
    echo str_pad("{$j['prefijo']} {$nombre}", 18) . count($fotos) . " fotos\n";
}
$cfg['models'] = $models;
$cfg['modelImages'] = $images;
$cfg['updatedAt'] = now()->toIso8601String();
$row->data = $cfg;
$row->save();
$row->touch();
echo "\nGuardado. Copia de la config anterior: {$backup}\n";
