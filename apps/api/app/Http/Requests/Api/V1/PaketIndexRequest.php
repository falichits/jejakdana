<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Pengadaan\Services\PaketQueryService;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Shared\Support\ApiResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PaketIndexRequest extends FormRequest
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
            'wilayah_list' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]{2}(?:,[0-9]{2}){0,15}\z/'],
            'scope' => ['nullable', 'string', Rule::in(['direct', 'subtree', 'pusat'])],
            'tahun' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'dana' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]{1,40}\z/'],
            'jenis' => ['nullable', 'string', Rule::in(JenisPaket::values())],
            'status' => ['nullable', 'string', Rule::in(StatusPaket::values())],
            'tingkat_temuan' => ['nullable', 'string', Rule::in(TingkatTemuan::values())],
            'metode' => ['nullable', 'string', Rule::in(MetodePengadaan::values())],
            'kategori_pengadaan' => ['nullable', 'string', Rule::in(['tender', 'non_tender'])],
            'active_only' => ['nullable', 'boolean'],
            'has_rab' => ['nullable', 'boolean'],
            'min_pagu' => ['nullable', 'numeric', 'min:0', 'max:999999999999999'],
            'sort' => ['nullable', 'string', Rule::in(PaketQueryService::VALID_SORTS)],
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
     *     dana: ?string,
     *     jenis: ?string,
     *     status: ?string,
     *     tingkat_temuan: ?string,
     *     metode: ?string,
     *     min_pagu: ?string,
     * }
     */
    public function filters(): array
    {
        $validated = $this->validated();

        return [
            'wilayah' => isset($validated['wilayah']) ? (string) $validated['wilayah'] : null,
            'wilayah_list' => isset($validated['wilayah_list']) ? (string) $validated['wilayah_list'] : null,
            'scope' => isset($validated['scope']) ? (string) $validated['scope'] : null,
            'tahun' => isset($validated['tahun']) ? (int) $validated['tahun'] : null,
            'dana' => isset($validated['dana']) ? (string) $validated['dana'] : null,
            'jenis' => isset($validated['jenis']) ? (string) $validated['jenis'] : null,
            'status' => isset($validated['status']) ? (string) $validated['status'] : null,
            'tingkat_temuan' => isset($validated['tingkat_temuan']) ? (string) $validated['tingkat_temuan'] : null,
            'metode' => isset($validated['metode']) ? (string) $validated['metode'] : null,
            'kategori_pengadaan' => isset($validated['kategori_pengadaan']) ? (string) $validated['kategori_pengadaan'] : null,
            'active_only' => array_key_exists('active_only', $validated) ? (bool) $validated['active_only'] : null,
            'has_rab' => array_key_exists('has_rab', $validated) ? (bool) $validated['has_rab'] : null,
            'min_pagu' => isset($validated['min_pagu']) ? (string) $validated['min_pagu'] : null,
        ];
    }

    public function sort(): string
    {
        return (string) ($this->validated('sort') ?? 'pagu_desc');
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
        $applied = array_filter(
            $this->filters(),
            static fn (mixed $value): bool => $value !== null
        );
        $applied['sort'] = $this->sort();

        return $applied;
    }
}
