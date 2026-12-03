<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Wilayah\Services\WilayahQueryService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WilayahIndexRequest extends FormRequest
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
            'parent' => ['nullable', 'string', 'max:10', 'regex:/^[0-9]{1,10}\z/'],
            'tahun' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'metric' => ['nullable', 'string', Rule::in(WilayahQueryService::VALID_METRICS)],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw ApiResponse::validationErrorException($validator->errors()->toArray());
    }

    public function parentKode(): string
    {
        return (string) ($this->validated('parent') ?? '00');
    }

    public function tahun(): int
    {
        return (int) ($this->validated('tahun') ?? (int) date('Y'));
    }

    public function metric(): string
    {
        return (string) ($this->validated('metric') ?? 'total_pagu');
    }
}
