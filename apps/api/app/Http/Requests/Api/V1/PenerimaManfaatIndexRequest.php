<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Anggaran\Services\AnggaranQueryService;
use App\Domain\Shared\Support\ApiResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PenerimaManfaatIndexRequest extends FormRequest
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
            'jenis_penerima' => ['nullable', 'string', Rule::in(AnggaranQueryService::JENIS_PENERIMA)],
            'periode' => ['nullable', 'string', 'max:30', 'regex:/^[^\x00-\x1F\x7F]{1,30}\z/u'],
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
     *     jenis_penerima: ?string,
     *     periode: ?string,
     * }
     */
    public function filters(): array
    {
        $validated = $this->validated();

        return [
            'wilayah' => isset($validated['wilayah']) ? (string) $validated['wilayah'] : null,
            'scope' => isset($validated['scope']) ? (string) $validated['scope'] : null,
            'tahun' => isset($validated['tahun']) ? (int) $validated['tahun'] : null,
            'jenis_penerima' => isset($validated['jenis_penerima']) ? (string) $validated['jenis_penerima'] : null,
            'periode' => isset($validated['periode']) ? (string) $validated['periode'] : null,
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
