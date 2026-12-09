<?php

use App\Http\Controllers\Api\V1\AnggaranController;
use App\Http\Controllers\Api\V1\ArsipController;
use App\Http\Controllers\Api\V1\CoverageController;
use App\Http\Controllers\Api\V1\EksporController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\LanggananController;
use App\Http\Controllers\Api\V1\LaporanWargaController;
use App\Http\Controllers\Api\V1\PaketController;
use App\Http\Controllers\Api\V1\PenerimaManfaatController;
use App\Http\Controllers\Api\V1\PenyediaController;
use App\Http\Controllers\Api\V1\PerubahanController;
use App\Http\Controllers\Api\V1\PpidController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\TanggapanResmiController;
use App\Http\Controllers\Api\V1\TransparansiController;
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
        Route::get('/paket/{public_id}/perubahan', [PerubahanController::class, 'forPaket']);
        Route::get('/paket/{public_id}/laporan', [LaporanWargaController::class, 'index']);

        Route::get('/perubahan', [PerubahanController::class, 'index']);
        Route::get('/arsip/{snapshot_id}', [ArsipController::class, 'show']);

        Route::get('/anggaran', [AnggaranController::class, 'index']);
        Route::get('/cakupan-data', [CoverageController::class, 'index']);
        Route::get('/wilayah/{kode_bps}/cakupan-data', [CoverageController::class, 'forWilayah']);
        Route::get('/penerima-manfaat', [PenerimaManfaatController::class, 'index']);

        Route::get('/penyedia/{public_id}', [PenyediaController::class, 'show']);
        Route::get('/cari', SearchController::class);

        Route::get('/ppid/{token}', [PpidController::class, 'show']);
        Route::get('/ppid/{token}/pdf', [PpidController::class, 'pdf']);
        Route::get('/ppid/{token}/keberatan-pdf', [PpidController::class, 'keberatanPdf']);

        Route::get('/transparansi/batasan-data', [TransparansiController::class, 'batasanData']);
        Route::get('/transparansi/papan-keterbukaan', [TransparansiController::class, 'papanKeterbukaan']);
        Route::get('/ekspor/{kode_bps}/{tahun}.{format}', [EksporController::class, 'export'])
            ->where('format', 'csv|json');
    });

Route::prefix('v1')
    ->middleware('throttle:30,1')
    ->group(function (): void {
        Route::post('/paket/{public_id}/laporan', [LaporanWargaController::class, 'store']);
        Route::post('/ppid', [PpidController::class, 'store']);
        Route::patch('/ppid/{token}/kirim', [PpidController::class, 'markSent']);
        Route::post('/ppid/{token}/jawaban', [PpidController::class, 'recordAnswer']);
        Route::post('/tanggapan-resmi/request-verify', [TanggapanResmiController::class, 'requestVerify']);
        Route::post('/tanggapan-resmi', [TanggapanResmiController::class, 'store']);
        Route::post('/langganan', [LanggananController::class, 'store']);
        Route::delete('/langganan/{token}', [LanggananController::class, 'destroy']);
    });

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
