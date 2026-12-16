<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Anggaran\Services\AnggaranQueryService;
use App\Domain\Shared\Support\ApiResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AnggaranIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'wilayah' => ['nullable', 'string', 'max:10', 'regex:/^[0-9]{1,10}\z/'],
            'scope' => ['nullable', 'string', Rule::in(['direct', 'subtree'])],
            'tahun' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'jenis' => ['nullable', 'string', Rule::in(AnggaranQueryService::ANGGARAN_JENIS)],
            'instansi_id' => ['nullable', 'integer', 'min:1', 'max:999999999999'],
            'dana' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]{1,40}\z/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw ApiResponse::validationErrorException($validator->errors()->toArray());
    }

    /**
     * @return array{
     *     wilayah: ?string,
     *     tahun: ?int,
     *     jenis: ?string,
     *     instansi_id: ?int,
     *     dana: ?string,
     * }
     */
    public function filters(): array
    {
        $validated = $this->validated();

        return [
            'wilayah' => isset($validated['wilayah']) ? (string) $validated['wilayah'] : null,
            'scope' => isset($validated['scope']) ? (string) $validated['scope'] : null,
            'tahun' => isset($validated['tahun']) ? (int) $validated['tahun'] : null,
            'jenis' => isset($validated['jenis']) ? (string) $validated['jenis'] : null,
            'instansi_id' => isset($validated['instansi_id']) ? (int) $validated['instansi_id'] : null,
            'dana' => isset($validated['dana']) ? (string) $validated['dana'] : null,
        ];
    }

    public function page(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? 20);
    }

    /**
     * @return array<string, mixed>
     */
    public function filtersApplied(): array
    {
        return array_filter(
            $this->filters(),
            static fn (mixed $value): bool => $value !== null
        );
    }
}
