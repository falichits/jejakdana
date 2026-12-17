<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LanggananController extends Controller
{
    public function store(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'push_endpoint' => ['required_without_all:email,channel', 'nullable', 'url:https', 'max:1000'],
            'push_keys' => ['required_with:push_endpoint', 'nullable', 'array'],
            'push_keys.p256dh' => ['required_with:push_endpoint', 'string', 'max:255'],
            'push_keys.auth' => ['required_with:push_endpoint', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:200'],
            'channel' => ['nullable', 'string', 'in:web_push,email,browser'],
            'frekuensi' => ['nullable', 'string', 'in:harian,mingguan'],
            'filter' => ['nullable', 'array'],
            'filter.wilayah' => ['nullable', 'string', 'regex:/^[0-9]{2,10}$/'],
            'filter.paket_public_id' => ['nullable', 'uuid'],
        ]);

        $channel = (string) ($validated['channel'] ?? (isset($validated['push_endpoint']) ? 'web_push' : (isset($validated['email']) ? 'email' : 'browser')));
        $pepper = (string) (config('app.key') ?: 'jejakdana-push');

        if (! empty($validated['push_endpoint'])) {
            $endpoint = trim((string) $validated['push_endpoint']);
            $userHash = hash_hmac('sha256', $endpoint, $pepper);
            $encryptedKeys = Crypt::encryptString(json_encode($validated['push_keys'], JSON_THROW_ON_ERROR));
        } else {
            $identitySeed = ! empty($validated['email'])
                ? strtolower(trim((string) $validated['email']))
                : 'browser:' . Str::uuid()->toString();
            $userHash = hash_hmac('sha256', $identitySeed, $pepper);
            $endpoint = 'https://pantau.jejakdana.id/sub/' . substr($userHash, 0, 24);
            $encryptedKeys = Crypt::encryptString(json_encode([
                'channel' => $channel,
                'digest_hash' => substr($userHash, 0, 16),
            ], JSON_THROW_ON_ERROR));
        }

        $rawUnsubToken = Str::random(40);
        $unsubHash = hash('sha256', $rawUnsubToken);
        $frekuensi = (string) ($validated['frekuensi'] ?? 'mingguan');
        $filter = is_array($validated['filter'] ?? null) ? $validated['filter'] : [];
        $now = now('UTC');

        $id = DB::table('langganan')->insertGetId([
            'user_hash' => $userHash,
            'unsubscribe_token_hash' => $unsubHash,
            'push_endpoint' => $endpoint,
            'push_keys_encrypted' => $encryptedKeys,
            'filter' => json_encode($filter, JSON_THROW_ON_ERROR),
            'frekuensi' => $frekuensi,
            'status' => 'aktif',
            'notif_sent_this_week' => 0,
            'failed_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $auditLogger->record('warga', substr($userHash, 0, 16), 'subscribe_langganan', 'langganan', (string) $id, [
            'channel' => $channel,
            'frekuensi' => $frekuensi,
            'filter' => $filter,
        ]);

        return ApiResponse::success(
            [
                'id' => (int) $id,
                'channel' => $channel,
                'status' => 'aktif',
                'frekuensi' => $frekuensi,
                'filter' => $filter,
                'unsubscribe_token' => $rawUnsubToken,
            ],
            ['catatan_token' => 'Simpan unsubscribe_token untuk berhenti berlangganan sewaktu-waktu.'],
            ApiResponse::provenance(ProvenanceLabel::Warga),
            201,
        );
    }

    public function destroy(string $token, AuditLogger $auditLogger): JsonResponse
    {
        $clean = trim($token);
        if ($clean === '' || strlen($clean) < 16) {
            return ApiResponse::error('Langganan tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $tokenHash = hash('sha256', $clean);
        $row = DB::table('langganan')->where('unsubscribe_token_hash', $tokenHash)->first(['id', 'user_hash', 'status']);
        if ($row === null) {
            return ApiResponse::error('Langganan tidak ditemukan.', 404, 'NOT_FOUND');
        }

        DB::table('langganan')
            ->where('id', $row->id)
            ->update([
                'status' => 'berhenti',
                'updated_at' => now('UTC'),
            ]);

        $auditLogger->record('warga', substr((string) $row->user_hash, 0, 16), 'unsubscribe_langganan', 'langganan', (string) $row->id, []);

        return ApiResponse::success(
            [
                'id' => (int) $row->id,
                'status' => 'berhenti',
            ],
            [],
            ApiResponse::provenance(ProvenanceLabel::Warga),
        );
    }
}
