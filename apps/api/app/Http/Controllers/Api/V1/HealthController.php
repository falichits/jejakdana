<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Throwable;

class HealthController extends Controller
{
    /**
     * Check readiness of PostgreSQL, PostGIS, Redis, Meilisearch, and MinIO.
     */
    public function __invoke(): JsonResponse
    {
        $services = [
            'postgres' => $this->probe(
                fn (): bool => DB::selectOne('SELECT 1') !== null
            ),
            'postgis' => $this->probe(
                fn (): bool => DB::selectOne('SELECT PostGIS_Version()') !== null
            ),
            'redis' => $this->probe(function (): bool {
                $pong = Redis::ping();

                return $pong === true || strtoupper((string) $pong) === 'PONG';
            }),
            'meilisearch' => $this->probe(
                fn (): bool => Http::timeout(2)
                    ->get(rtrim((string) config('jejakdana.meilisearch_host'), '/').'/health')
                    ->successful()
            ),
            'minio' => $this->probe(function (): bool {
                Storage::disk('minio_archives')->files();

                return true;
            }),
        ];

        $allHealthy = ! in_array(false, $services, true);

        return response()->json([
            'status' => $allHealthy ? 'ok' : 'degraded',
            'services' => $services,
        ], $allHealthy ? 200 : 503);
    }

    /**
     * Execute a dependency check and fail closed on any exception.
     */
    private function probe(callable $check): bool
    {
        try {
            return (bool) $check();
        } catch (Throwable) {
            return false;
        }
    }
}
