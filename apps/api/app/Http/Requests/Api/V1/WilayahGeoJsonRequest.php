<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Wilayah\Services\WilayahQueryService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WilayahGeoJsonRequest extends FormRequest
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
            'zoom' => ['nullable', 'string', Rule::in(array_keys(WilayahQueryService::ZOOM_TOLERANCES))],
            'tahun' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw ApiResponse::validationErrorException($validator->errors()->toArray());
    }

    public function zoom(): string
    {
        return (string) ($this->validated('zoom') ?? 'provinsi');
    }

    public function tahun(): int
    {
        $tahun = $this->validated('tahun');

        return $tahun !== null ? (int) $tahun : (int) date('Y');
    }
}
