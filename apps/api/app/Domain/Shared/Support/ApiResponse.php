<?php

declare(strict_types=1);

namespace App\Domain\Shared\Support;

use App\Domain\Shared\Enums\ProvenanceLabel;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Throwable;

final class ApiResponse
{
    /**
     * Build a standard v1 JSON envelope containing data, meta, and provenance.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $provenance
     * @param  array<string, string>  $headers
     */
    public static function success(
        mixed $data,
        array $meta = [],
        array $provenance = [],
        int $status = 200,
        array $headers = [],
        int $encodingOptions = 0,
    ): JsonResponse {
        return response()->json([
            'data' => $data,
            'meta' => $meta === [] ? (object) [] : $meta,
            'provenance' => self::normalizeProvenance($provenance),
        ], $status, $headers, $encodingOptions);
    }

    /**
     * Build a standardized JSON error response.
     *
     * @param  array<string, mixed>  $errors
     * @param  array<string, string>  $headers
     */
    public static function error(
        string $message,
        int $status = 400,
        string $code = 'ERROR',
        array $errors = [],
        array $headers = [],
    ): JsonResponse {
        $payload = [
            'message' => $message,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];

        if ($errors !== []) {
            $payload['errors'] = $errors;
        }

        return response()->json($payload, $status, $headers);
    }

    /**
     * Build an HttpResponseException with a consistent 422 JSON validation error payload.
     *
     * @param  array<string, mixed>  $errors
     */
    public static function validationErrorException(
        array $errors,
        string $message = 'Parameter query tidak valid.',
    ): HttpResponseException {
        return new HttpResponseException(
            self::error($message, 422, 'VALIDATION_ERROR', $errors)
        );
    }

    /**
     * Construct a normalized provenance block for API payloads.
     *
     * @return array{label: string, sumber_url: ?string, diambil_pada: string, metodologi_url: ?string}
     */
    public static function provenance(
        ProvenanceLabel|string $label = ProvenanceLabel::Sistem,
        ?string $sumberUrl = null,
        DateTimeInterface|string|null $diambilPada = null,
        ?string $metodologiUrl = null,
    ): array {
        $resolvedLabel = $label instanceof ProvenanceLabel ? $label->value : $label;

        return [
            'label' => $resolvedLabel,
            'sumber_url' => $sumberUrl !== '' ? $sumberUrl : null,
            'diambil_pada' => self::formatIsoTimestamp($diambilPada),
            'metodologi_url' => $metodologiUrl !== '' ? $metodologiUrl : null,
        ];
    }

    private static function formatIsoTimestamp(DateTimeInterface|string|null $diambilPada): string
    {
        if ($diambilPada instanceof DateTimeInterface) {
            return $diambilPada->format(DateTimeInterface::ATOM);
        }

        if (is_string($diambilPada) && trim($diambilPada) !== '') {
            try {
                return CarbonImmutable::parse($diambilPada)->toIso8601String();
            } catch (Throwable) {
                return now()->toIso8601String();
            }
        }

        return now()->toIso8601String();
    }

    /**
     * @param  array<string, mixed>  $provenance
     * @return array<string, mixed>
     */
    private static function normalizeProvenance(array $provenance): array
    {
        $base = self::provenance(
            $provenance['label'] ?? ProvenanceLabel::Sistem,
            isset($provenance['sumber_url']) ? (string) $provenance['sumber_url'] : null,
            $provenance['diambil_pada'] ?? null,
            isset($provenance['metodologi_url']) ? (string) $provenance['metodologi_url'] : null,
        );

        return array_merge($provenance, $base);
    }
}
