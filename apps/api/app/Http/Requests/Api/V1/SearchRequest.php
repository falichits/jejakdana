<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Shared\Support\ApiResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class SearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $raw = $this->query('q', $this->input('q'));
        if (is_string($raw)) {
            $this->merge([
                'q' => preg_replace('/^[\p{Zs}]+|[\p{Zs}]+\z/u', '', $raw) ?? $raw,
            ]);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'q' => [
                'required',
                'string',
                'min:2',
                'max:100',
                'regex:/^[^\x00-\x1F\x7F]{2,100}\z/u',
            ],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw ApiResponse::validationErrorException($validator->errors()->toArray());
    }

    public function searchQuery(): string
    {
        return trim((string) $this->validated('q'));
    }
}
