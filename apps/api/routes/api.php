<?php

use App\Http\Controllers\Api\V1\AnggaranController;
use App\Http\Controllers\Api\V1\CoverageController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\PaketController;
use App\Http\Controllers\Api\V1\PenerimaManfaatController;
use App\Http\Controllers\Api\V1\PenyediaController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\WilayahController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/v1/health', HealthController::class);

Route::prefix('v1')
    ->middleware('throttle:api-read')
    ->group(function (): void {
        Route::get('/wilayah', [WilayahController::class, 'index']);
        Route::get('/wilayah/pins', [WilayahController::class, 'pins']);
        Route::get('/wilayah/{kode_bps}', [WilayahController::class, 'show']);
        Route::get('/wilayah/{kode_bps}/geojson', [WilayahController::class, 'geojson']);
        Route::get('/wilayah/{kode_bps}/lapis-dana', [WilayahController::class, 'lapisDana']);

        Route::get('/paket', [PaketController::class, 'index']);
        Route::get('/paket/{public_id}', [PaketController::class, 'show']);
        Route::get('/paket/{public_id}/dokumen', [PaketController::class, 'dokumen']);
        Route::get('/paket/{public_id}/anggaran', [PaketController::class, 'anggaran']);

        Route::get('/anggaran', [AnggaranController::class, 'index']);
        Route::get('/cakupan-data', [CoverageController::class, 'index']);
        Route::get('/wilayah/{kode_bps}/cakupan-data', [CoverageController::class, 'forWilayah']);
        Route::get('/penerima-manfaat', [PenerimaManfaatController::class, 'index']);

        Route::get('/penyedia/{public_id}', [PenyediaController::class, 'show']);
        Route::get('/cari', SearchController::class);
    });

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
