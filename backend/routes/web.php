<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

// Reportes de door trim: pagina unica que lee GET /api/eol-door/reporte.
// /reportes: las tablets. /reportes-armrest: el celular (armrest y ornamento).
foreach (['/reportes', '/reportes-armrest'] as $ruta) {
    Route::get($ruta, fn () => response()->file(resource_path('reportes/door.html'), [
        'Content-Type'  => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-cache',
    ]));
}

// Lista de defectos de door trim por pieza y puesto (usuario y contrasena).
Route::get('/defectos', function () {
    return response()->file(resource_path('reportes/defectos.html'), [
        'Content-Type'  => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-cache',
        'X-Frame-Options' => 'DENY',
    ]);
});
